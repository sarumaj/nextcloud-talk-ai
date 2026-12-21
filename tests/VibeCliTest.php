<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Engine\VibeCli;
use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\Loop;
use OCA\TalkAi\Ai\Request;
use PHPUnit\Framework\TestCase;

/**
 * Mistral Vibe CLI (`vibe`) with a fake binary (`tests/fixtures/fake-vibe`) that speaks its
 * headless `--output streaming` JSONL and writes `export.json` into `--output-dir`.
 */
class VibeCliTest extends TestCase {
	private string $home;
	private array $ran = [];

	protected function setUp(): void {
		$this->home = sys_get_temp_dir() . '/talkai-vibe-' . bin2hex(random_bytes(4));
		mkdir($this->home . '/.vibe', 0700, true);
		file_put_contents($this->home . '/' . VibeCli::SIGN_IN, '{}');
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->home));
	}

	private function engine(array $script, array $settings = []): VibeCli {
		file_put_contents($this->home . '/script.json', json_encode($script));
		return new VibeCli($settings + ['binary' => dirname(__DIR__) . '/tests/fixtures/fake-vibe', 'home' => $this->home, 'timeout' => 20]);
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

	public function testAPlainAnswerStreamsWithToolsDeniedAndSessionDeleted(): void {
		$engine = $this->engine([['text' => 'Bonjour.']], ['model' => 'mistral-5-flash', 'effort' => 'medium', 'maxBudgetUsd' => 0.25]);
		$status = $engine->status();
		$this->assertTrue($status->ready);
		$this->assertFalse($engine->mcpOn());
		$this->assertSame([], $engine->missingFlags());
		$this->assertSame(['mistral', 'mistral-5-flash', false, 'vibe-cli'], [$status->provider, $status->model, $status->images, $status->engine]);

		$deltas = [];
		$request = new Request('Be concise.', [Request::message('user', [Request::text('Hi'), Request::image('image/png', 'UE5H')])], onDelta: function (string $d) use (&$deltas) {
			$deltas[] = $d;
		});
		$turn = $engine->turn($request);
		$this->assertSame('', $turn->error);
		$this->assertSame('Bonjour.', $turn->text);
		$this->assertSame(['Bonjour.'], $deltas);
		$this->assertSame([120, 14, 40, 0.0012, true], [$turn->usage->in, $turn->usage->out, $turn->usage->cachedIn, $turn->usage->cost, $turn->usage->reported]);

		$entry = $this->log()[0];
		$argv = $entry['argv'];
		$this->assertSame('mistral-5-flash', $argv[array_search('--model', $argv, true) + 1]);
		$this->assertSame('medium', $argv[array_search('--thinking', $argv, true) + 1]);
		$this->assertSame('0.25', $argv[array_search('--max-price', $argv, true) + 1]);
		$this->assertSame('ask', $argv[array_search('--approval-policy', $argv, true) + 1]);
		$this->assertSame('*', $argv[array_search('--disabled-tools', $argv, true) + 1]);
		$this->assertSame('1', $argv[array_search('--max-turns', $argv, true) + 1]);
		$this->assertContains('--trust', $argv);
		$this->assertEqualsCanonicalizing(['HOME', 'PATH', 'LANG', 'VIBE_ENABLE_UPDATE_CHECKS', 'VIBE_ENABLE_TELEMETRY'], $entry['env']);
		$this->assertStringContainsString('[tools.bash]', $entry['config']);
		$this->assertStringContainsString('[tools.read_file]', $entry['config']);
		$this->assertStringContainsString('permission = "never"', $entry['config']);
		$this->assertStringStartsWith('Be concise.', $entry['system']);
		$this->assertStringContainsString("Hi\n\n[1 attachment(s)", $entry['prompt']);

		// The session journal and per-turn workspace under HOME were deleted once the turn ended.
		$left = glob($this->home . '/.vibe/logs/session/unified/*') ?: [];
		$this->assertSame([], $left);
		$workDirs = glob($this->home . '/.vibe/talkai-*') ?: [];
		$this->assertSame([], $workDirs);
		$this->assertStringStartsWith($this->home . '/.vibe/talkai-', $argv[array_search('--workdir', $argv, true) + 1]);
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
		$this->assertStringContainsString('"tool_calls"', $log[0]['system']);
		$this->assertStringContainsString('Earlier in this conversation', $log[1]['prompt']);
		$this->assertStringContainsString('"tool_results"', $log[1]['prompt']);
	}

	public function testErrorsReadinessAndModels(): void {
		$this->assertSame(Errors::NO_KEY, $this->engine([['error' => 'sign_in_expired: token revoked', 'outcome' => 'config_error']])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::RATE_LIMITED, $this->engine([['error' => 'HTTP 429: rate limit exceeded']])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::BUSY, $this->engine([['error' => 'HTTP 503: service unavailable']])->turn(self::ask('x'))->error);
		@unlink($this->home . '/turns');
		$this->assertSame(Errors::TIMEOUT, $this->engine([['error' => 'limit reached', 'outcome' => 'terminated']])->turn(self::ask('x'))->error);

		// Default model before any cached catalog exists.
		$this->assertSame(['default', 'mistral-large-4-0'], $this->engine([])->models());

		// Cached catalog under HOME/.vibe/model_catalog_cache.json.
		file_put_contents($this->home . '/.vibe/model_catalog_cache.json', json_encode([
			'acct1' => [
				'stored_at_timestamp' => 2000,
				'payload' => ['models' => [
					['id' => 'mistral-5-large', 'label' => 'Mistral 5 Large', 'aliases' => ['large']],
					['id' => 'mistral-5-flash', 'label' => 'Mistral 5 Flash', 'aliases' => []],
				]],
			],
		]));
		$this->assertSame(['default', 'mistral-5-large', 'large', 'mistral-5-flash'], $this->engine([])->models());

		// Readiness: missing binary, missing sign-in, .env fallback, sealed token fallback.
		$this->assertSame(Errors::NO_CLI, (new VibeCli(['binary' => '/nonexistent/vibe', 'home' => $this->home]))->status()->reason);
		unlink($this->home . '/' . VibeCli::SIGN_IN);
		$this->assertSame(Errors::NO_KEY, $this->engine([])->status()->reason, 'not signed in');

		file_put_contents($this->home . '/' . VibeCli::SIGN_IN_ENV, "MISTRAL_API_KEY=test-key\n");
		$this->assertTrue($this->engine([])->status()->ready, '.env key fallback');
		unlink($this->home . '/' . VibeCli::SIGN_IN_ENV);

		file_put_contents($this->home . '/' . VibeCli::SIGN_IN_SEALED, '{}');
		$this->assertTrue($this->engine([])->status()->ready, 'sealed OIDC token');
	}
}
