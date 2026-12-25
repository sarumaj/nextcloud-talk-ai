<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai\Engine;

use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\Request;
use OCA\TalkAi\Ai\Status;
use OCA\TalkAi\Ai\TextProtocol;
use OCA\TalkAi\Ai\Turn;
use OCA\TalkAi\Ai\Usage;
use OCA\TalkAi\Ai\Waiting;

/**
 * Mistral Vibe (`vibe`) on the server, for a Mistral subscription instead of an API key, as
 * Claude Code is for claude-cli and Antigravity CLI is for antigravity-cli. It runs the
 * unmodified CLI headless (`vibe --prompt-file … --output streaming --output-dir …`), HOME set
 * to the directory with its sign-in (`.vibe/oidc_tokens.json`, `.vibe/oidc_tokens.sealed.json`,
 * or `.vibe/.env`), and nothing else of the server's environment. Its updater and telemetry are
 * off. The subscription is one person's: whom the bot answers with it is the administrator's to
 * keep to that person.
 *
 * Its tools: every built-in action of Vibe's own is denied in the temporary working directory's
 * project config (`.vibe/config.toml`, trusted for the run via `--trust`, never saved), together
 * with `--approval-policy ask --disabled-tools '*' --max-turns 1`. Because Vibe's headless mode
 * runs one prompt per process, each turn is a process of its own and the bot's tools and
 * structured answers go by TextProtocol.
 *
 * Vibe takes text alone in headless mode: images and documents are left out (the status says so,
 * and the prompt names them). The session journal Vibe writes under its home is deleted once the
 * process ends.
 *
 * Settings: binary (default vibe), home (the sign-in's directory, its .vibe; required), model
 * ('' for the CLI's default), effort (low … max, mapped to --thinking; '' for the model's),
 * timeout (seconds of waiting per turn, 600), path (PATH for the CLI), maxBudgetUsd (mapped to
 * --max-price), expires (date for monitoring), flags {streaming} (default on).
 */
final class VibeCli implements CliEngine {
	private const REQUIRED = [
		'--prompt-file', '--system-prompt-file', '--output', '--output-dir',
		'--disabled-tools', '--approval-policy', '--max-turns', '--trust',
	];
	/** Built-in tools denied for every headless run via the temporary workspace config. */
	private const DENIED_TOOLS = [
		'ask_user_question', 'bash', 'bash_log_file', 'bash_output', 'bash_sessions', 'bash_stdin',
		'edit', 'git_bash', 'git_bash_log_file', 'git_bash_output', 'git_bash_sessions', 'git_bash_stdin',
		'grep', 'powershell', 'powershell_log_file', 'powershell_output', 'powershell_sessions', 'powershell_stdin',
		'read_file', 'skill', 'task', 'todo', 'web_fetch', 'web_search', 'write_file',
	];
	/** Primary subscription sign-in file in HOME (Linux file token store). */
	public const SIGN_IN = '.vibe/oidc_tokens.json';
	/** Encrypted Linux sign-in file, when sealed storage is used. */
	public const SIGN_IN_SEALED = '.vibe/oidc_tokens.sealed.json';
	/** Optional API-key fallback file in HOME (`MISTRAL_API_KEY=...`). */
	public const SIGN_IN_ENV = '.vibe/.env';

	private ?string $help = null;
	/** @var list<string>|null */
	private ?array $modelList = null;

	public function __construct(
		private array $settings,
	) {
	}

	public function status(): Status {
		if ($this->binary() === '') {
			return Status::notReady(Errors::NO_CLI, 'vibe-cli', 'mistral');
		}
		$home = (string)($this->settings['home'] ?? '');
		if ($home === '' || !self::signedIn($home)) {
			// Without its OIDC tokens or .env key, headless Vibe fails with config_error.
			return Status::notReady(Errors::NO_KEY, 'vibe-cli', 'mistral');
		}
		if (array_diff(self::REQUIRED, $this->flags()) !== []) {
			return Status::notReady(Errors::NO_CLI, 'vibe-cli', 'mistral');
		}
		return new Status(true, '', 'mistral', (string)($this->settings['model'] ?? '') ?: 'default', false, 0,
			false, false, false, $this->streamingOn(), true, 'vibe-cli');
	}

	/** Which of the flags the engine would use the installed CLI lacks (for occ talk_ai:check). */
	public function missingFlags(): array {
		return array_values(array_diff([...self::REQUIRED, '--workdir', '--model', '--thinking', '--max-price', '--time-limit'], $this->flags()));
	}

	/** Headless Vibe runs one prompt per process, so tools always go as text. */
	public function mcpOn(): bool {
		return false;
	}

	public function models(): array {
		if ($this->modelList !== null) {
			return $this->modelList;
		}
		$list = ['default'];
		$home = (string)($this->settings['home'] ?? '');
		if ($home !== '') {
			$raw = @file_get_contents($home . '/.vibe/model_catalog_cache.json');
			$cache = is_string($raw) ? json_decode($raw, true) : null;
			if (is_array($cache)) {
				$entries = array_values(array_filter($cache, 'is_array'));
				usort($entries, fn (array $a, array $b): int => (int)($b['stored_at_timestamp'] ?? 0) <=> (int)($a['stored_at_timestamp'] ?? 0));
				foreach ($entries as $entry) {
					$models = $entry['payload']['models'] ?? null;
					if (!is_array($models)) {
						continue;
					}
					foreach ($models as $m) {
						if (!is_array($m)) {
							continue;
						}
						foreach ([(string)($m['id'] ?? ''), ...(array)($m['aliases'] ?? [])] as $alias) {
							if (is_string($alias) && $alias !== '' && !in_array($alias, $list, true)) {
								$list[] = $alias;
							}
						}
					}
				}
			}
		}
		if (count($list) === 1) {
			$list[] = 'mistral-large-4-0';
		}
		return $this->modelList = $list;
	}

	public function turn(Request $request): Turn {
		if (!$this->status()->ready) {
			return Turn::failed($this->status()->reason);
		}
		try {
			return $this->runTurn($request);
		} catch (\Throwable $e) {
			return Turn::failed(Errors::provider($e->getMessage()));
		}
	}

	/** One headless Vibe process for the turn; tools and structured answers go by TextProtocol. */
	private function runTurn(Request $request): Turn {
		$dir = CliProcess::tempDir();
		$home = (string)($this->settings['home'] ?? '');
		// Keep Vibe's per-turn files inside HOME when writable: a Landlock sandbox around the CLI
		// allows HOME alone and blocks /tmp.
		$work = $dir;
		$workInHome = false;
		if ($home !== '' && is_dir($home . '/.vibe') && is_writable($home . '/.vibe')) {
			$candidate = $home . '/.vibe/talkai-' . bin2hex(random_bytes(8));
			if (@mkdir($candidate, 0700)) {
				$work = $candidate;
				$workInHome = true;
			}
		}
		$outDir = $work . '/out';
		$sessionId = '';

		try {
			mkdir($outDir, 0700);
			mkdir($work . '/.vibe', 0700);
			file_put_contents($work . '/.vibe/config.toml', self::workspaceConfig());

			$system = trim($request->system . "\n\n" . TextProtocol::instructions($request->tools, $request->answerSchema));
			if ($system === '') {
				$system = 'Answer the user directly without calling local tools.';
			}
			file_put_contents($work . '/system.txt', $system);
			file_put_contents($work . '/prompt.txt', self::promptText($request->messages));

			$timeout = max(1, (int)($this->settings['timeout'] ?? 600));
			$argv = [
				$this->binary(),
				'--prompt-file', $work . '/prompt.txt',
				'--system-prompt-file', $work . '/system.txt',
				'--output', 'streaming',
				'--output-dir', $outDir,
				'--trust',
				'--approval-policy', 'ask',
				'--disabled-tools', '*',
				'--max-turns', '1',
			];
			if ($this->has('--workdir')) {
				array_push($argv, '--workdir', $work);
			}
			$model = (string)($this->settings['model'] ?? '');
			if ($model !== '' && $model !== 'default' && $this->has('--model')) {
				array_push($argv, '--model', $model);
			}
			$effort = (string)($this->settings['effort'] ?? '');
			if ($effort !== '' && $this->has('--thinking')) {
				array_push($argv, '--thinking', $effort);
			}
			$budget = (float)($this->settings['maxBudgetUsd'] ?? 0);
			if ($budget > 0 && $this->has('--max-price')) {
				array_push($argv, '--max-price', (string)$budget);
			}
			if ($this->has('--time-limit')) {
				array_push($argv, '--time-limit', (string)$timeout);
			}

			$process = new CliProcess($argv, $this->env(), $dir);
			$process->closeInput();
			$deadline = microtime(true) + (float)$timeout + 5.0;
			$chunks = [];
			$timedOut = false;

			while (true) {
				if (microtime(true) > $deadline) {
					$timedOut = true;
					$process->kill();
					break;
				}
				$read = [$process->stdout()];
				$write = $except = null;
				if (@stream_select($read, $write, $except, 0, 200000) === false) {
					$process->kill();
					return Turn::failed(Errors::provider('the command line tool stopped'));
				}
				Waiting::tick();
				$lines = $process->lines();
				foreach ($lines as $line) {
					$event = json_decode($line, true);
					if (!is_array($event)) {
						continue;
					}
					if ($sessionId === '' && is_string($event['sessionId'] ?? null)) {
						$sessionId = $event['sessionId'];
					}
					if (($event['type'] ?? '') === 'message' && ($event['role'] ?? '') === 'assistant') {
						$piece = self::extractText($event['content'] ?? null);
						if ($piece !== '') {
							$chunks[] = $piece;
							if ($this->streamingOn() && is_callable($request->onDelta)) {
								($request->onDelta)($piece);
							}
						}
					}
				}
				if (!$process->running() && $lines === []) {
					break;
				}
			}

			$process->kill();
			$exportRaw = @file_get_contents($outDir . '/export.json');
			$export = is_string($exportRaw) ? json_decode($exportRaw, true) : null;
			$export = is_array($export) ? $export : [];
			if (is_string($export['session_id'] ?? null) && $export['session_id'] !== '') {
				$sessionId = $export['session_id'];
			}

			$usage = self::usageFromExport($export);
			if ($timedOut) {
				return Turn::failed(Errors::TIMEOUT, $usage);
			}

			$outcome = (string)($export['outcome'] ?? '');
			if ($outcome === 'terminated') {
				return Turn::failed(Errors::TIMEOUT, $usage);
			}
			$text = trim(implode("\n", $chunks));
			if ($outcome !== '' && $outcome !== 'finished') {
				$err = is_array($export['error'] ?? null) ? $export['error'] : [];
				$message = (string)($err['message'] ?? $err['code'] ?? '');
				if ($message === '') {
					$tail = $process->stderrTail();
					$message = $tail !== '' ? $tail : $outcome;
				}
				return Turn::failed(self::error($message), $usage);
			}
			if ($text === '') {
				$tail = $process->stderrTail();
				return Turn::failed(self::error($tail !== '' ? $tail : 'the command line tool ended without an answer'), $usage);
			}
			$parsed = TextProtocol::parse($text, array_keys($request->tools));
			return new Turn($parsed['text'], $parsed['calls'], $parsed['answer'], $usage, null, $parsed['calls'] !== [] ? 'tools' : 'end');
		} finally {
			$this->forget($sessionId);
			if ($workInHome) {
				self::removeTree($work);
			}
		}
	}

	/** Whether HOME holds a Vibe OIDC sign-in or a `.vibe/.env` with `MISTRAL_API_KEY`. */
	private static function signedIn(string $home): bool {
		if (is_file($home . '/' . self::SIGN_IN) || is_file($home . '/' . self::SIGN_IN_SEALED)) {
			return true;
		}
		$envFile = $home . '/' . self::SIGN_IN_ENV;
		if (!is_file($envFile)) {
			return false;
		}
		$text = (string)@file_get_contents($envFile);
		return preg_match('/^\s*(?:export\s+)?MISTRAL_API_KEY\s*=\s*\S+/m', $text) === 1;
	}

	/** Temporary workspace config that turns off Vibe's built-in tools, updates, and telemetry. */
	private static function workspaceConfig(): string {
		$lines = [
			'enable_update_checks = false',
			'enable_telemetry = false',
			'enable_auto_approve = false',
			'disabled_tools = ["*"]',
			'',
			'[session_logging]',
			'enabled = false',
		];
		foreach (self::DENIED_TOOLS as $tool) {
			$lines[] = '';
			$lines[] = '[tools.' . $tool . ']';
			$lines[] = 'permission = "never"';
		}
		return implode("\n", $lines) . "\n";
	}

	/** Extracts plain text from an assistant message's content field (string or content blocks). */
	private static function extractText(mixed $content): string {
		if (is_string($content)) {
			return $content;
		}
		if (!is_array($content)) {
			return '';
		}
		$parts = [];
		foreach ($content as $block) {
			if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
				$parts[] = $block['text'];
			}
		}
		return implode('', $parts);
	}

	private static function usageFromExport(array $export): Usage {
		$u = $export['usage'] ?? null;
		if (!is_array($u)) {
			return new Usage();
		}
		$cost = is_numeric($export['cost_usd'] ?? null) ? (float)$export['cost_usd'] : null;
		return new Usage(
			(int)($u['input_tokens'] ?? 0),
			(int)($u['output_tokens'] ?? 0),
			(int)($u['cached_input_tokens'] ?? 0),
			$cost,
			true,
		);
	}

	/** The prompt for a headless turn: earlier turns as a transcript, then the newest message. */
	private static function promptText(array $messages): string {
		$last = array_pop($messages) ?? ['role' => 'user', 'parts' => []];
		$dropped = count(Request::parts($last, 'image')) + count(Request::parts($last, 'document'));
		$now = $last['role'] === 'tool'
			? TextProtocol::results(Request::parts($last, 'tool_result')) . "\n" . Request::textOf($last)
			: Request::textOf($last);
		$text = '';
		if ($messages !== []) {
			$text .= "Earlier in this conversation:\n";
			foreach (TextProtocol::flatten($messages) as $t) {
				$text .= '[' . $t['role'] . "]\n" . $t['text'] . ($t['images'] !== [] ? "\n[" . count($t['images']) . ' image(s), not shown]' : '') . "\n\n";
			}
			$text .= "Now:\n";
		}
		$text .= $now;
		if ($dropped > 0) {
			$text .= "\n\n[" . $dropped . ' attachment(s) of this message cannot be shown to you here; say so if the answer needs them.]';
		}
		return trim($text) !== '' ? $text : '…';
	}

	/** Maps Vibe's stderr or export.json error text to an Errors word. */
	private static function error(string $text): string {
		return match (true) {
			preg_match('/sign_in_expired|invalid_api_key|missing mistral_api_key|sign in|signed in|not logged|logged in|authentication|unauthenticated|unauthorized|oauth|credential|\b401\b|\b403\b/i', $text) === 1 => Errors::NO_KEY,
			preg_match('/quota|rate.?limit|too many requests|resource.?exhausted|\b429\b/i', $text) === 1 => Errors::RATE_LIMITED,
			preg_match('/no capacity|unavailable|overloaded|\b503\b|\b529\b/i', $text) === 1 => Errors::BUSY,
			preg_match('/time(d)? ?out|deadline|time_limit/i', $text) === 1 => Errors::TIMEOUT,
			default => Errors::provider($text),
		};
	}

	/** Removes the session journal Vibe saved under HOME for a finished turn. */
	private function forget(string $sessionId): void {
		if (preg_match('/^[a-f0-9-]{8,64}$/', $sessionId) !== 1) {
			return;
		}
		$home = (string)($this->settings['home'] ?? '');
		if ($home === '') {
			return;
		}
		foreach (['/.vibe/logs/session/unified/' . $sessionId, '/.vibe/logs/session/plugins/data/' . $sessionId] as $rel) {
			self::removeTree($home . $rel);
		}
	}

	private static function removeTree(string $path): void {
		if (!is_dir($path) || is_link($path)) {
			return;
		}
		foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
			$child = $path . '/' . $name;
			is_dir($child) && !is_link($child) ? self::removeTree($child) : @unlink($child);
		}
		@rmdir($path);
	}

	private function streamingOn(): bool {
		return (bool)($this->settings['flags']['streaming'] ?? true);
	}

	private function env(): array {
		return [
			'HOME' => (string)($this->settings['home'] ?? ''),
			'PATH' => (string)($this->settings['path'] ?? '/usr/local/bin:/usr/bin:/bin'),
			'LANG' => 'C.UTF-8',
			'VIBE_ENABLE_UPDATE_CHECKS' => 'false',
			'VIBE_ENABLE_TELEMETRY' => 'false',
		];
	}

	/** The binary's full path, or '' when there is none to run. */
	private function binary(): string {
		$binary = (string)($this->settings['binary'] ?? 'vibe');
		if (!str_contains($binary, '/')) {
			foreach (explode(':', (string)($this->settings['path'] ?? '/usr/local/bin:/usr/bin:/bin')) as $dir) {
				if (is_file($dir . '/' . $binary) && is_executable($dir . '/' . $binary)) {
					return $dir . '/' . $binary;
				}
			}
			return '';
		}
		return is_file($binary) && is_executable($binary) ? $binary : '';
	}

	private function has(string $flag): bool {
		return in_array($flag, $this->flags(), true);
	}

	/** @return list<string> the long flags `--help` names */
	private function flags(): array {
		preg_match_all('/(?<![\w-])--[a-zA-Z][\w-]*/', $this->helpText(), $m);
		return array_values(array_unique($m[0]));
	}

	/** `vibe --help` of the installed version. */
	private function helpText(): string {
		$binary = $this->binary();
		return $this->help ??= $binary === '' ? '' : CliProcess::help($binary, $this->env(), (string)($this->settings['home'] ?? ''));
	}
}
