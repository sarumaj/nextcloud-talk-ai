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
 * OpenAI Codex CLI (`codex`) on the server, for a ChatGPT subscription instead of an API key, as
 * Claude Code is for claude-cli, Antigravity CLI is for antigravity-cli, and Mistral Vibe is for
 * vibe-cli. It runs the unmodified CLI headless (`codex exec --json --ephemeral ... -`), with
 * HOME set to the directory holding its sign-in (`.codex/auth.json`) and nothing else of the
 * server's environment. Updates and analytics are off. The subscription is one person's: whom the
 * bot answers with it is the administrator's to keep to that person.
 *
 * Its tools: shell, multi-agent, plugins and apps are switched off (`--disable`), the sandbox is
 * `read-only` with `approval_policy="never"`, and `web_search` follows the `search` flag (`live`
 * or `disabled`). Because `codex exec` runs one prompt per process (fed on stdin via `-`, leaving
 * no temporary files outside the sandbox), tools and structured answers go by TextProtocol, and
 * `--ephemeral` persists no session files to disk.
 *
 * Codex takes text alone here: images and documents are left out (the status says so, and the
 * prompt names them).
 *
 * Settings: binary (default codex), home (the sign-in's directory, its .codex; required), model
 * ('' for the CLI's default), effort (low … max, mapped to -c model_reasoning_effort=…; '' for
 * the model's), timeout (seconds of waiting per turn, 600), path (PATH for the CLI), expires
 * (date for monitoring), flags {search, streaming} (default on).
 */
final class CodexCli implements CliEngine {
	private const REQUIRED = [
		'--json', '--ephemeral', '--skip-git-repo-check', '--sandbox',
		'--disable', '--config', '--color',
	];
	/** Features turned off on every headless turn so Codex runs no local shell or plugins. */
	private const DISABLED_FEATURES = ['shell_tool', 'multi_agent', 'plugins', 'apps'];
	/** Subscription / CLI sign-in file in HOME (`.codex/auth.json`). */
	public const SIGN_IN = '.codex/auth.json';

	private ?string $help = null;
	/** @var list<string>|null */
	private ?array $modelList = null;

	public function __construct(
		private array $settings,
	) {
	}

	public function status(): Status {
		if ($this->binary() === '') {
			return Status::notReady(Errors::NO_CLI, 'codex-cli', 'openai');
		}
		$home = (string)($this->settings['home'] ?? '');
		if ($home === '' || !is_file($home . '/' . self::SIGN_IN)) {
			// Without its auth.json sign-in, headless codex exec fails with missing auth.
			return Status::notReady(Errors::NO_KEY, 'codex-cli', 'openai');
		}
		if (array_diff(self::REQUIRED, $this->flags()) !== []) {
			return Status::notReady(Errors::NO_CLI, 'codex-cli', 'openai');
		}
		return new Status(true, '', 'openai', (string)($this->settings['model'] ?? '') ?: 'default', false, 0,
			$this->searchOn(), false, false, $this->streamingOn(), true, 'codex-cli');
	}

	/** Which of the flags the engine would use the installed CLI lacks (for occ talk_ai:check). */
	public function missingFlags(): array {
		return array_values(array_diff([...self::REQUIRED, '--model'], $this->flags()));
	}

	/** Headless `codex exec` runs one prompt per process, so tools always go as text. */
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
			$raw = @file_get_contents($home . '/.codex/models_cache.json');
			$cache = is_string($raw) ? json_decode($raw, true) : null;
			$models = is_array($cache['models'] ?? null) ? $cache['models'] : [];
			foreach ($models as $m) {
				if (!is_array($m)) {
					continue;
				}
				$slug = (string)($m['slug'] ?? $m['id'] ?? '');
				if ($slug !== '' && !in_array($slug, $list, true)) {
					$list[] = $slug;
				}
			}
		}
		if (count($list) === 1) {
			array_push($list, 'gpt-5.4', 'gpt-5.4-mini');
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

	/** One headless `codex exec` process for the turn; tools and structured answers go by TextProtocol. */
	private function runTurn(Request $request): Turn {
		$dir = CliProcess::tempDir();
		$system = trim($request->system . "\n\n" . TextProtocol::instructions($request->tools, $request->answerSchema));
		$prompt = self::firstText($system, $request->messages);
		$search = $this->searchOn() && $request->search;

		$argv = [
			$this->binary(),
			'exec',
			'--json',
			'--ephemeral',
			'--skip-git-repo-check',
			'--sandbox', 'read-only',
			'--color', 'never',
		];
		foreach (self::DISABLED_FEATURES as $feature) {
			array_push($argv, '--disable', $feature);
		}
		array_push(
			$argv,
			'--config', 'approval_policy="never"',
			'--config', 'check_for_update_on_startup=false',
			'--config', 'analytics.enabled=false',
			'--config', 'web_search="' . ($search ? 'live' : 'disabled') . '"',
		);
		$model = (string)($this->settings['model'] ?? '');
		if ($model !== '' && $model !== 'default' && $this->has('--model')) {
			array_push($argv, '--model', $model);
		}
		$effort = (string)($this->settings['effort'] ?? '');
		if ($effort !== '') {
			array_push($argv, '--config', 'model_reasoning_effort="' . $effort . '"');
		}
		$argv[] = '-';

		$timeout = max(1, (int)($this->settings['timeout'] ?? 600));
		$process = new CliProcess($argv, $this->env(), $dir);
		$process->write($prompt);
		$process->closeInput();

		$deadline = microtime(true) + (float)$timeout;
		$chunks = [];
		$usage = new Usage();
		$failedError = '';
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
				return Turn::failed(Errors::provider('the command line tool stopped'), $usage);
			}
			Waiting::tick();
			$lines = $process->lines();
			foreach ($lines as $line) {
				$event = json_decode($line, true);
				if (!is_array($event)) {
					continue;
				}
				$type = (string)($event['type'] ?? '');
				if ($type === 'item.completed') {
					$item = is_array($event['item'] ?? null) ? $event['item'] : [];
					if (($item['type'] ?? '') === 'agent_message' && is_string($item['text'] ?? null) && $item['text'] !== '') {
						$chunks[] = $item['text'];
						if ($this->streamingOn() && is_callable($request->onDelta)) {
							($request->onDelta)($item['text']);
						}
					}
				} elseif ($type === 'turn.completed' && is_array($event['usage'] ?? null)) {
					$u = $event['usage'];
					$usage = $usage->add(new Usage(
						(int)($u['input_tokens'] ?? 0),
						(int)($u['output_tokens'] ?? 0) + (int)($u['reasoning_output_tokens'] ?? 0),
						(int)($u['cached_input_tokens'] ?? 0),
						null,
						true,
					));
				} elseif ($type === 'turn.failed') {
					$err = is_array($event['error'] ?? null) ? $event['error'] : [];
					$failedError = (string)($err['message'] ?? $event['message'] ?? 'turn failed');
				} elseif ($type === 'error' && is_string($event['message'] ?? null) && $event['message'] !== '') {
					$failedError = $event['message'];
				}
			}
			if (!$process->running() && $lines === []) {
				break;
			}
		}

		$process->kill();
		if ($timedOut) {
			return Turn::failed(Errors::TIMEOUT, $usage);
		}
		if ($failedError !== '') {
			return Turn::failed(self::error($failedError), $usage);
		}
		$text = trim(implode("\n", $chunks));
		if ($text === '') {
			$tail = $process->stderrTail();
			return Turn::failed(self::error($tail !== '' ? $tail : 'the command line tool ended without an answer'), $usage);
		}
		$parsed = TextProtocol::parse($text, array_keys($request->tools));
		return new Turn($parsed['text'], $parsed['calls'], $parsed['answer'], $usage, null, $parsed['calls'] !== [] ? 'tools' : 'end');
	}

	/** The prompt for a headless turn: instructions, earlier turns as a transcript, then the newest message. */
	private static function firstText(string $system, array $messages): string {
		$last = array_pop($messages) ?? ['role' => 'user', 'parts' => []];
		$dropped = count(Request::parts($last, 'image')) + count(Request::parts($last, 'document'));
		$now = $last['role'] === 'tool'
			? TextProtocol::results(Request::parts($last, 'tool_result')) . "\n" . Request::textOf($last)
			: Request::textOf($last);
		$text = '';
		if ($system !== '') {
			$text .= "Your instructions for this conversation:\n" . $system . "\n\n";
		}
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

	/** Maps Codex's error messages or stderr tail to an Errors word. */
	private static function error(string $text): string {
		return match (true) {
			preg_match('/auth_recovery_missing_auth|missing environment variable|invalid_api_key|sign in|signed in|not logged|logged in|log out and sign in|authentication|unauthenticated|unauthorized|oauth|credential|\b401\b|\b403\b/i', $text) === 1 => Errors::NO_KEY,
			preg_match('/usage_limit|rate.?limit|quota|too many requests|resource.?exhausted|\b429\b/i', $text) === 1 => Errors::RATE_LIMITED,
			preg_match('/no capacity|unavailable|overloaded|service unavailable|\b503\b|\b529\b/i', $text) === 1 => Errors::BUSY,
			preg_match('/time(d)? ?out|deadline/i', $text) === 1 => Errors::TIMEOUT,
			default => Errors::provider($text),
		};
	}

	private function searchOn(): bool {
		return (bool)($this->settings['flags']['search'] ?? true);
	}

	private function streamingOn(): bool {
		return (bool)($this->settings['flags']['streaming'] ?? true);
	}

	private function env(): array {
		return [
			'HOME' => (string)($this->settings['home'] ?? ''),
			'PATH' => (string)($this->settings['path'] ?? '/usr/local/bin:/usr/bin:/bin'),
			'LANG' => 'C.UTF-8',
		];
	}

	/** The binary's full path, or '' when there is none to run. */
	private function binary(): string {
		$binary = (string)($this->settings['binary'] ?? 'codex');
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

	/** @return list<string> the long flags `codex exec --help` names */
	private function flags(): array {
		preg_match_all('/(?<![\w-])--[a-zA-Z][\w-]*/', $this->helpText(), $m);
		return array_values(array_unique($m[0]));
	}

	/** `codex exec --help` of the installed version, cached per binary and mtime. */
	private function helpText(): string {
		if ($this->help !== null) {
			return $this->help;
		}
		$binary = $this->binary();
		if ($binary === '') {
			return $this->help = '';
		}
		$salt = (string)($this->settings['home'] ?? '');
		$cache = sys_get_temp_dir() . '/talkai-cli-help-' . sha1($binary . '|exec|' . filemtime($binary) . '|' . filesize($binary) . '|' . $salt);
		$text = @file_get_contents($cache);
		if (is_string($text) && $text !== '') {
			return $this->help = $text;
		}
		try {
			$process = new CliProcess([$binary, 'exec', '--help'], $this->env(), CliProcess::tempDir());
			$process->closeInput();
			$text = (string)$process->collect(microtime(true) + 20.0) . (string)@file_get_contents($process->dir . '/stderr.txt');
		} catch (\Throwable) {
			return $this->help = '';
		}
		if ($text !== '') {
			@file_put_contents($cache, $text);
		}
		return $this->help = $text;
	}
}
