<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Engine\CodexCli;
use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\Loop;
use OCA\TalkAi\Ai\Request;
use PHPUnit\Framework\TestCase;

/**
 * OpenAI Codex CLI (`codex`) with a fake binary (`tests/fixtures/fake-codex`) that speaks its
 * headless `codex exec --json` JSONL events.
 */
class CodexCliTest extends TestCase {
	private string $home;
	private array $ran = [];

	protected function setUp(): void {
		$this->home = sys_get_temp_dir() . '/talkai-codex-' . bin2hex(random_bytes(4));
		mkdir($this->home . '/.codex', 0700, true);
		file_put_contents($this->home . '/' . CodexCli::SIGN_IN, '{"tokens":{}}');
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->home));
	}

	private function engine(array $script, array $settings = []): CodexCli {
		file_put_contents($this->home . '/script.json', json_encode($script));
		return new CodexCli($settings + ['binary' => dirname(__DIR__) . '/tests/fixtures/fake-codex', 'home' => $this->home, 'timeout' => 20]);
	}

	/** @return list<array> what the fake logged */
	private function log(): array {
		return array_map(fn ($l) => json_decode($l, true), file($this->home . '/log.jsonl', FILE_IGNORE_NEW_LINES) ?: []);
	}

	private function tools(): array {
		return ['add' => [
			'description' => 'Adds.',
			'input' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']]],
			'run' => function (string $uid, array $args) {
				$this->ran[] = [$uid, $args];
				return (string)($args['a'] + $args['b']);
			},
		]];
	}

	private static function ask(string $text): Request {
		return new Request('You add.', [Request::message('user', [Request::text($text)])], ['add' => ['description' => 'Adds.', 'input' => ['type' => 'object']]]);
	}

	public function testAPlainAnswerStreamsWithToolsDisabled(): void {
		$engine = $this->engine([['text' => 'Hello from Codex.']], ['model' => 'gpt-5.4', 'effort' => 'low', 'flags' => ['search' => false, 'streaming' => true]]);
		$status = $engine->status();
		$this->assertTrue($status->ready);
		$this->assertFalse($engine->mcpOn());
		$this->assertFalse($status->search);
		$this->assertSame([], $engine->missingFlags());
		$this->assertSame(['openai', 'gpt-5.4', false, 'codex-cli'], [$status->provider, $status->model, $status->images, $status->engine]);

		$deltas = [];
		$request = new Request('Be concise.', [Request::message('user', [Request::text('Hi'), Request::image('image/png', 'UE5H')])], onDelta: function (string $d) use (&$deltas) {
			$deltas[] = $d;
		});
		$turn = $engine->turn($request);
		$this->assertSame('', $turn->error);
		$this->assertSame('Hello from Codex.', $turn->text);
		$this->assertSame(['Hello from Codex.'], $deltas);
		$this->assertSame([110, 17, 30, null, true], [$turn->usage->in, $turn->usage->out, $turn->usage->cachedIn, $turn->usage->cost, $turn->usage->reported]);

		$entry = $this->log()[0];
		$argv = $entry['argv'];
		$this->assertSame('exec', $argv[0]);
		$this->assertSame('gpt-5.4', $argv[array_search('--model', $argv, true) + 1]);
		$this->assertSame('read-only', $argv[array_search('--sandbox', $argv, true) + 1]);
		$this->assertContains('--ephemeral', $argv);
		$this->assertContains('--skip-git-repo-check', $argv);
		$this->assertContains('shell_tool', $argv);
		$this->assertContains('web_search="disabled"', $argv);
		$this->assertContains('model_reasoning_effort="low"', $argv);
		$this->assertSame('-', end($argv));
		$this->assertEqualsCanonicalizing(['HOME', 'PATH', 'LANG'], $entry['env']);
		$this->assertStringStartsWith("Your instructions for this conversation:\nBe concise.", $entry['prompt']);
		$this->assertStringContainsString("Hi\n\n[1 attachment(s)", $entry['prompt']);
	}

	public function testToolCallsGoByTextProtocolAcrossTurns(): void {
		$engine = $this->engine([
			['text' => "Adding.\n```json\n{\"tool_calls\": [{\"name\": \"add\", \"args\": {\"a\": 2, \"b\": 3}}]}\n```"],
			['text' => 'Five.'],
		]);
		$result = (new Loop($engine))->run('ewa', self::ask('2+3?'), $this->tools());
		$this->assertSame(['done', 'Five.'], [$result['state'], $result['text']]);
		$this->assertSame([['ewa', ['a' => 2, 'b' => 3]]], $this->ran);

		$log = $this->log();
		$this->assertCount(2, $log);
		$this->assertStringContainsString('"tool_calls"', $log[0]['prompt']);
		$this->assertStringContainsString('Earlier in this conversation', $log[1]['prompt']);
		$this->assertStringContainsString('"tool_results"', $log[1]['prompt']);
	}

	public function testErrorsReadinessAndModels(): void {
		$this->assertSame(Errors::NO_KEY, $this->engine([['error' => 'Your authentication session could not be refreshed automatically. Please log out and sign in again.']])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::RATE_LIMITED, $this->engine([['error' => 'HTTP 429: usage_limit exceeded']])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::BUSY, $this->engine([['error' => 'HTTP 503: service unavailable']])->turn(self::ask('x'))->error);

		$this->assertSame(['default', 'gpt-5.4', 'gpt-5.4-mini'], $this->engine([])->models());
		file_put_contents($this->home . '/.codex/models_cache.json', json_encode([
			'models' => [
				['slug' => 'gpt-5.4'],
				['slug' => 'gpt-5.4-mini'],
				['slug' => 'gpt-6-codex'],
			],
		]));
		$this->assertSame(['default', 'gpt-5.4', 'gpt-5.4-mini', 'gpt-6-codex'], $this->engine([])->models());

		$this->assertSame(Errors::NO_CLI, (new CodexCli(['binary' => '/nonexistent/codex', 'home' => $this->home]))->status()->reason);
		unlink($this->home . '/' . CodexCli::SIGN_IN);
		$this->assertSame(Errors::NO_KEY, $this->engine([])->status()->reason, 'not signed in');
	}
}
