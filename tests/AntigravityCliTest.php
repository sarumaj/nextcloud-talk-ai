<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Engine\AntigravityCli;
use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\Hub;
use OCA\TalkAi\Ai\Loop;
use OCA\TalkAi\Ai\Request;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The Antigravity CLI with a fake binary (tests/fixtures/fake-agy) that speaks its stream-json
 * and starts the real MCP bridge from the workspace's configuration.
 */
class AntigravityCliTest extends TestCase {
	private string $home;
	private array $ran = [];

	protected function setUp(): void {
		$this->home = sys_get_temp_dir() . '/talkai-test-' . bin2hex(random_bytes(4));
		mkdir($this->home . '/' . dirname(AntigravityCli::SIGN_IN), 0700, true);
		touch($this->home . '/' . AntigravityCli::SIGN_IN);
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->home));
	}

	private function engine(array $script, array $settings = []): AntigravityCli {
		file_put_contents($this->home . '/script.json', json_encode($script));
		return new AntigravityCli($settings + ['binary' => dirname(__DIR__) . '/tests/fixtures/fake-agy', 'home' => $this->home, 'timeout' => 20]);
	}

	/** @return list<array> what the fake logged */
	private function log(): array {
		return array_map(fn ($l) => json_decode($l, true), file($this->home . '/log.jsonl', FILE_IGNORE_NEW_LINES) ?: []);
	}

	private function tools(): array {
		return ['add' => ['description' => 'Adds.', 'input' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer']]],
			'run' => function (string $uid, array $args) {
				$this->ran[] = [$uid, $args];
				return (string)($args['a'] + $args['b']);
			}]];
	}

	private static function ask(string $text): Request {
		return new Request('You add.', [Request::message('user', [Request::text($text)])], ['add' => ['description' => 'Adds.', 'input' => ['type' => 'object']]]);
	}

	public function testAPlainAnswerStreamsWithItsOwnActionsDenied(): void {
		$engine = $this->engine([[['text' => 'Hello there.']]], ['model' => 'gemini-4-carbon', 'effort' => 'low']);
		$status = $engine->status();
		$this->assertTrue($status->ready);
		$this->assertSame(['google', 'gemini-4-carbon', false, 'antigravity-cli'], [$status->provider, $status->model, $status->images, $status->engine]);
		$deltas = [];
		$request = new Request('Be kind.', [Request::message('user', [Request::text('Hi'), Request::image('image/png', 'UE5H')])], onDelta: function (string $d) use (&$deltas) {
			$deltas[] = $d;
		});
		$turn = $engine->turn($request);
		$this->assertSame('', $turn->error);
		$this->assertSame('Hello there.', $turn->text);
		$this->assertSame('Hello there.', implode('', $deltas));
		$this->assertSame([150, 7, 50], [$turn->usage->in, $turn->usage->out, $turn->usage->cachedIn]);
		$log = $this->log();
		$start = array_values(array_filter($log, fn ($e) => isset($e['argv'])))[0];
		$argv = $start['argv'];
		$settings = json_decode($argv[array_search('--settings', $argv, true) + 1], true);
		$this->assertSame('always-proceed', $settings['toolPermission']);
		foreach (['command(*)', 'unsandboxed(*)', 'read_file(*)', 'write_file(*)', 'read_url(*)'] as $denied) {
			$this->assertContains($denied, $settings['permissions']['deny']);
		}
		$this->assertSame(['gemini-4-carbon', 'low'], [$argv[array_search('--model', $argv, true) + 1], $argv[array_search('--effort', $argv, true) + 1]]);
		$this->assertEqualsCanonicalizing(['HOME', 'PATH', 'LANG', 'AGY_CLI_DISABLE_AUTO_UPDATE'], $start['env']);
		$user = array_values(array_filter($log, fn ($e) => isset($e['user'])))[0];
		$this->assertSame('user', $user['event']);
		// The instructions ahead of the question, and the image it cannot see named.
		$this->assertStringStartsWith("Your instructions for this conversation:\nBe kind.", $user['user']);
		$this->assertStringContainsString("Hi\n\n[1 attachment(s)", $user['user']);
	}

	public function testToolCallsGoThroughTheBridgeAndTheConversationIsDeletedAfter(): void {
		$engine = $this->engine([[['call' => ['name' => 'add', 'args' => ['a' => 2, 'b' => 3]]], ['call' => ['name' => 'add', 'args' => ['a' => 4, 'b' => 5]]], ['text' => 'Five and nine.']]]);
		$result = (new Loop($engine))->run('ewa', self::ask('2+3 and 4+5?'), $this->tools());
		$this->assertSame(['done', 'Five and nine.'], [$result['state'], $result['text']]);
		$this->assertSame([['ewa', ['a' => 2, 'b' => 3]], ['ewa', ['a' => 4, 'b' => 5]]], $this->ran);
		$log = $this->log();
		$this->assertSame(['add'], array_values(array_filter(array_column($log, 'mcp')))[0], 'every tool eager');
		$results = array_values(array_filter($log, fn ($e) => isset($e['result'])));
		$this->assertSame(['5', '9'], [$results[0]['result']['content'][0]['text'], $results[1]['result']['content'][0]['text']]);
		$this->assertCount(1, array_filter($log, fn ($e) => isset($e['argv'])), 'one process for the whole run');
		unset($result);
		gc_collect_cycles();
		$cleaned = array_values(array_filter($this->log(), fn ($e) => isset($e['clean'])));
		$this->assertCount(1, $cleaned);
		$this->assertSame('--yes', $cleaned[0]['clean'][0]);
		$this->assertStringStartsWith('c0ffee00-', $cleaned[0]['clean'][1]);
	}

	public function testANextQuestionGoesToTheSameProcessWithTokensPerTurn(): void {
		$engine = $this->engine([[['text' => 'One.']], [['text' => 'Two.']]]);
		$engines = new Engines($this->createStub(IAppConfig::class));
		$engines->fix($engine);
		$hub = new Hub($engines);
		$hub->registerScenario('job', ['system' => 's']);
		$first = $hub->ask('ewa', 'job', [['role' => 'user', 'text' => 'first']]);
		$second = $hub->ask('ewa', 'job', [...$first['messages'], ['role' => 'user', 'text' => 'go on']], ['session' => $first['session']]);
		$this->assertSame('Two.', $second['text']);
		$log = $this->log();
		$this->assertCount(1, array_filter($log, fn ($e) => isset($e['argv'])));
		$this->assertSame('go on', end($log)['user'], 'only the new message, not the history again');
	}

	public function testTheTextProtocolWhenMcpIsOff(): void {
		$engine = $this->engine([[['text' => "Adding.\n```json\n{\"tool_calls\": [{\"name\": \"add\", \"args\": {\"a\": 2, \"b\": 3}}]}\n```"]], [['text' => 'Five.']]], ['flags' => ['mcp' => false]]);
		$result = (new Loop($engine))->run('ewa', self::ask('2+3?'), $this->tools());
		$this->assertSame('Five.', $result['text']);
		$this->assertSame([['ewa', ['a' => 2, 'b' => 3]]], $this->ran);
		$log = $this->log();
		$this->assertSame([], array_values(array_filter(array_column($log, 'mcp'))));
		$users = array_values(array_filter(array_column($log, 'user')));
		$this->assertStringContainsString('"tool_calls"', $users[0]);
		$this->assertStringContainsString('Earlier in this conversation', $users[1]);
		$this->assertStringContainsString('"tool_results"', $users[1]);
	}

	public function testErrorsReadinessAndModels(): void {
		$this->assertSame(Errors::BUSY, $this->engine([[['error' => 'HTTP 503: No capacity available for model gemini-3.1-flash-image']]])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::RATE_LIMITED, $this->engine([[['error' => 'RESOURCE_EXHAUSTED: quota']]])->turn(self::ask('x'))->error);
		$this->assertSame(['default', 'gemini-4-carbon', 'gemini-4-carbon-low'], $this->engine([])->models());

		$this->assertSame(Errors::NO_CLI, (new AntigravityCli(['binary' => '/nonexistent/agy', 'home' => $this->home]))->status()->reason);
		unlink($this->home . '/' . AntigravityCli::SIGN_IN);
		$this->assertSame(Errors::NO_KEY, $this->engine([])->status()->reason, 'not signed in');
	}
}
