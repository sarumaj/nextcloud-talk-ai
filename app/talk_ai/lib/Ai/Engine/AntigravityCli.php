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
 * Google's Antigravity CLI (agy) on the server, for an Antigravity subscription instead of an
 * API key: Gemini (and the other models the subscription offers) as Claude Code is for
 * claude-cli. It runs the unmodified CLI headless, as Google's terms allow ("as a tool or
 * subagent from another harness"): `agy -p` with stream-json in and out, HOME set to the
 * directory with its sign-in, and nothing else of the server's environment. Its own updater is
 * off. The subscription is one person's: whom the bot answers with it is the administrator's
 * to keep to that person (Google's terms forbid sharing it).
 *
 * Its tools: every action of its own that touches the server is denied for the run (--settings,
 * never saved: run commands, read and write files, fetch URLs); its web search (the model's
 * own) stays. The question's tools are the MCP bridge (Bridge/mcp.php) in the process
 * directory's workspace configuration (.agents/mcp_config.json), each tool eager (its schema
 * given to the model at once: else it reads it from a file, which is denied). turn() returns
 * the calls the CLI announces (a tool step named mcp_talkai_<tool>) once they wait at the
 * bridge, Loop runs them, and the next turn() answers them; the process lives between the turns
 * in Turn::$session (ClaudeSession). With MCP off (setting), each turn is a new process and
 * tools go by TextProtocol.
 *
 * Antigravity takes text alone in its input: images and documents are left out (the status
 * says so). The system prompt goes ahead of the first message (it has no flag for one). The
 * conversation the CLI saves in its home is deleted when the process ends
 * (`agy conversations clean --yes <id>`).
 *
 * Settings: binary (default agy), home (the sign-in's directory, its .gemini; required), model
 * ('' for the CLI's default; `agy models` lists them), effort (low … max, '' for the model's),
 * timeout (seconds of waiting per turn, 600), php (the PHP command line for the bridge), path
 * (PATH for the CLI), flags {mcp, streaming} (default on).
 */
final class AntigravityCli implements CliEngine {
	private const REQUIRED = ['--print', '--input-format', '--output-format', '--settings'];
	private const PREFIX = 'mcp_talkai_';
	/** The CLI's own actions on the server, denied for the run (its permission rules). */
	private const DENIED = ['command(*)', 'unsandboxed(*)', 'read_file(*)', 'write_file(*)', 'read_url(*)', 'download_url(*)', 'execute_url(*)'];
	/** Where the CLI keeps its sign-in in its home: no file, not signed in. */
	public const SIGN_IN = '.gemini/antigravity-cli/antigravity-oauth-token';

	private ?string $help = null;
	/** @var list<string>|null */
	private ?array $modelList = null;

	public function __construct(
		private array $settings,
	) {
	}

	public function status(): Status {
		if ($this->binary() === '') {
			return Status::notReady(Errors::NO_CLI, 'antigravity-cli', 'google');
		}
		$home = (string)($this->settings['home'] ?? '');
		if ($home === '' || !is_file($home . '/' . self::SIGN_IN)) {
			// Without its sign-in the CLI asks for one.
			return Status::notReady(Errors::NO_KEY, 'antigravity-cli', 'google');
		}
		if (array_diff(self::REQUIRED, $this->flags()) !== []) {
			return Status::notReady(Errors::NO_CLI, 'antigravity-cli', 'google');
		}
		return new Status(true, '', 'google', (string)($this->settings['model'] ?? '') ?: 'default', false, 0,
			true, false, false, $this->streamingOn(), true, 'antigravity-cli');
	}

	/** Which of the flags the engine would use the installed CLI lacks (for occ talk_ai:check). */
	public function missingFlags(): array {
		return array_values(array_diff([...self::REQUIRED, '--model', '--effort'], $this->flags()));
	}

	/** Whether tools go to the model as real tool calls (MCP), not as text. */
	public function mcpOn(): bool {
		return (bool)($this->settings['flags']['mcp'] ?? true) && is_file($this->php()) && is_executable($this->php());
	}

	public function models(): array {
		if ($this->modelList !== null) {
			return $this->modelList;
		}
		$list = ['default'];
		if ($this->binary() !== '' && (string)($this->settings['home'] ?? '') !== '') {
			try {
				$process = new CliProcess([$this->binary(), 'models'], $this->env(), CliProcess::tempDir());
				$process->closeInput();
				foreach (explode("\n", (string)$process->collect(microtime(true) + 30.0)) as $line) {
					if (preg_match('/^([a-z0-9][a-z0-9.-]*)\t/', $line, $m) === 1) {
						$list[] = $m[1];
					}
				}
			} catch (\Throwable) {
				// The list stays the default: the CLI chooses.
			}
		}
		return $this->modelList = $list;
	}

	public function turn(Request $request): Turn {
		if (!$this->status()->ready) {
			return Turn::failed($this->status()->reason);
		}
		try {
			return $this->mcpOn() ? $this->live($request) : $this->textTurn($request);
		} catch (\Throwable $e) {
			return Turn::failed(Errors::provider($e->getMessage()));
		}
	}

	/** A turn with the process that lives between turns, its tools over MCP. */
	private function live(Request $request): Turn {
		$messages = $request->messages;
		$last = end($messages) ?: ['role' => 'user', 'parts' => []];
		$fingerprint = sha1($request->system . json_encode([array_keys($request->tools), $request->tools, $request->onDelta !== null]));
		$session = $request->session instanceof ClaudeSession && $request->session->alive() && $request->session->fingerprint === $fingerprint ? $request->session : null;
		if ($session !== null && $last['role'] === 'tool' && $session->waiting !== []) {
			$session->answer($last);
		} elseif ($session !== null && $session->idle && $last['role'] === 'user') {
			$session->idle = false;
			$session->process->write(self::userLine(Request::textOf($last), count(Request::parts($last, 'image')) + count(Request::parts($last, 'document'))));
		} else {
			$session = $this->start($request, $fingerprint, true);
			$session->process->write(self::userLine(self::firstText($request->system, $messages), self::dropped($messages)));
		}
		return $this->read($session, $request, true);
	}

	/** A turn as a new process that answers once: tools and answer by TextProtocol. */
	private function textTurn(Request $request): Turn {
		$system = trim($request->system . "\n\n" . TextProtocol::instructions($request->tools, $request->answerSchema));
		$session = $this->start($request, '', false);
		$session->process->write(self::userLine(self::firstText($system, $request->messages), self::dropped($request->messages)));
		$session->process->closeInput();
		$turn = $this->read($session, $request, false);
		if (!$turn->ok()) {
			return $turn;
		}
		$parsed = TextProtocol::parse($turn->text, array_keys($request->tools));
		return new Turn($parsed['text'], $parsed['calls'], $parsed['answer'], $turn->usage, null, $parsed['calls'] !== [] ? 'tools' : 'end');
	}

	private function start(Request $request, string $fingerprint, bool $mcp): ClaudeSession {
		$dir = CliProcess::tempDir();
		$settings = ['toolPermission' => 'always-proceed', 'permissions' => ['deny' => self::DENIED]];
		$argv = [$this->binary(), '--print', '', '--input-format', 'stream-json', '--output-format', 'stream-json',
			'--settings', (string)json_encode($settings, JSON_UNESCAPED_SLASHES)];
		$model = (string)($this->settings['model'] ?? '');
		if ($model !== '' && $model !== 'default' && $this->has('--model')) {
			array_push($argv, '--model', $model);
		}
		$effort = (string)($this->settings['effort'] ?? '');
		if ($effort !== '' && $this->has('--effort')) {
			array_push($argv, '--effort', $effort);
		}
		$server = null;
		$token = bin2hex(random_bytes(16));
		if ($mcp) {
			$socket = $dir . '/b.sock';
			$server = @stream_socket_server('unix://' . $socket, $errno, $errstr);
			if ($server === false) {
				throw new \RuntimeException('no socket for the tools: ' . $errstr);
			}
			chmod($socket, 0600);
			stream_set_blocking($server, false);
			file_put_contents($dir . '/tools.json', json_encode((object)$request->tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			// Its workspace is the process directory: the bridge in the workspace's MCP configuration.
			mkdir($dir . '/.agents', 0700);
			$eager = [];
			foreach (array_keys($request->tools) as $name) {
				$eager[(string)$name] = ['eager' => true];
			}
			file_put_contents($dir . '/.agents/mcp_config.json', json_encode(['mcpServers' => ['talkai' => [
				'command' => $this->php(), 'args' => [dirname(__DIR__) . '/Bridge/mcp.php'],
				'env' => ['TALKAI_BRIDGE_SOCKET' => $socket, 'TALKAI_BRIDGE_TOKEN' => $token, 'TALKAI_BRIDGE_TOOLS' => $dir . '/tools.json'],
				'tools' => (object)$eager, 'timeoutSeconds' => -1,
			]]], JSON_UNESCAPED_SLASHES));
		}
		$process = new CliProcess($argv, $this->env(), $dir);
		$session = new ClaudeSession($process, $server, $token, $fingerprint);
		$session->onEnd = fn (ClaudeSession $s) => $this->forget($s->conversation);
		return $session;
	}

	/** Reads the process until it waits for tool results, answers, fails or takes too long. */
	private function read(ClaudeSession $session, Request $request, bool $keep): Turn {
		$timeout = (float)max(1, (int)($this->settings['timeout'] ?? 600));
		$deadline = microtime(true) + $timeout;
		$usage = new Usage();
		$announced = [];
		$quietSince = $session->waiting !== [] ? microtime(true) : null;
		while (true) {
			// Loop's turn: every announced call waits at the bridge, or some do and nothing more came for a moment.
			$all = $announced !== [] && array_diff($announced, array_keys($session->waiting)) === [];
			if ($session->waiting !== [] && ($all || ($quietSince !== null && microtime(true) - $quietSince > 0.5))) {
				$calls = [];
				foreach ($session->calls as $id => $call) {
					$calls[] = ['id' => (string)$id] + $call;
				}
				return new Turn('', $calls, null, $usage, $session, 'tools');
			}
			if (microtime(true) > $deadline) {
				$session->process->kill();
				return Turn::failed(Errors::TIMEOUT, $usage);
			}
			$read = [$session->process->stdout()];
			if (is_resource($session->server)) {
				$read[] = $session->server;
			}
			$write = $except = null;
			if (@stream_select($read, $write, $except, 0, 200000) === false) {
				return Turn::failed(Errors::provider('the command line tool stopped'), $usage);
			}
			Waiting::tick();
			if (is_resource($session->server) && in_array($session->server, $read, true)) {
				$session->accept($announced);
				$quietSince = microtime(true);
			}
			$lines = $session->process->lines();
			if ($lines !== [] && $quietSince !== null) {
				$quietSince = microtime(true);
			}
			foreach ($lines as $line) {
				$event = json_decode($line, true);
				if (!is_array($event)) {
					continue;
				}
				$kind = (string)($event['event'] ?? '');
				if ($kind === 'init') {
					$session->conversation = (string)($event['conversation_id'] ?? '');
				} elseif ($kind === 'step_update') {
					$step = (array)($event['step_update'] ?? []);
					$name = (string)($step['tool_name'] ?? '');
					if (($step['step_type'] ?? '') === 'tool' && ($step['state'] ?? '') === 'ACTIVE' && str_starts_with($name, self::PREFIX)) {
						$id = 'agy-' . (int)($step['step_index'] ?? count($announced));
						if (!in_array($id, $announced, true)) {
							$announced[] = $id;
						}
					} elseif (($step['step_type'] ?? '') === 'agent_response' && ($step['text_delta'] ?? '') !== '' && is_callable($request->onDelta) && $this->streamingOn()) {
						($request->onDelta)((string)$step['text_delta']);
					}
				} elseif ($kind === 'result') {
					return $this->result($session, (array)($event['result'] ?? []), $usage, $keep);
				}
			}
			if (!$session->process->running() && $lines === []) {
				$tail = $session->process->stderrTail();
				$session->process->kill();
				return Turn::failed(self::error($tail !== '' ? $tail : 'the command line tool ended without an answer'), $usage);
			}
		}
	}

	private function result(ClaudeSession $session, array $result, Usage $usage, bool $keep): Turn {
		$session->conversation = (string)($result['conversation_id'] ?? $session->conversation);
		// The CLI sums the tokens over its process: this turn's are the difference.
		$u = (array)($result['usage'] ?? []);
		$now = ['input' => (int)($u['input_tokens'] ?? 0), 'output' => (int)($u['output_tokens'] ?? 0) + (int)($u['thinking_tokens'] ?? 0),
			'cached' => (int)($u['cache_read_tokens'] ?? 0)];
		$usage = $usage->add(new Usage(max(0, $now['input'] - $session->tokens['input']) + max(0, $now['cached'] - $session->tokens['cached']),
			max(0, $now['output'] - $session->tokens['output']), max(0, $now['cached'] - $session->tokens['cached']), null, true));
		$session->tokens = $now;
		if (($result['status'] ?? '') !== 'SUCCESS') {
			$session->process->kill();
			return Turn::failed(self::error((string)($result['error'] ?? $result['response'] ?? $result['status'] ?? 'error')), $usage);
		}
		$session->idle = true;
		return new Turn(trim((string)($result['response'] ?? '')), [], null, $usage, $keep ? $session : null, 'end');
	}

	/** The first message of a new process: the instructions, what came before as a transcript, then the question. */
	private static function firstText(string $system, array $messages): string {
		$last = array_pop($messages) ?? ['role' => 'user', 'parts' => []];
		$now = $last['role'] === 'tool'
			// The process that made these calls is gone: the results go as words.
			? TextProtocol::results(Request::parts($last, 'tool_result')) . "\n" . Request::textOf($last)
			: Request::textOf($last);
		$text = "Your instructions for this conversation:\n" . $system . "\n\n";
		if ($messages !== []) {
			$text .= "Earlier in this conversation:\n";
			foreach (TextProtocol::flatten($messages) as $t) {
				$text .= '[' . $t['role'] . "]\n" . $t['text'] . ($t['images'] !== [] ? "\n[" . count($t['images']) . ' image(s), not shown]' : '') . "\n\n";
			}
			$text .= "Now:\n";
		}
		return $text . $now;
	}

	/** How many images and documents the newest message has, which Antigravity is not given. */
	private static function dropped(array $messages): int {
		$last = end($messages) ?: ['parts' => []];
		return count(Request::parts($last, 'image')) + count(Request::parts($last, 'document'));
	}

	/** A user message for stream-json input: text alone (Antigravity takes no other block). */
	private static function userLine(string $text, int $dropped = 0): string {
		if ($dropped > 0) {
			$text .= "\n\n[" . $dropped . ' attachment(s) of this message cannot be shown to you here; say so if the answer needs them.]';
		}
		$text = trim($text) !== '' ? $text : '…';
		return (string)json_encode(['event' => 'user', 'message' => ['content' => $text]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}

	/** The CLI's words for what went wrong as an error word. */
	private static function error(string $text): string {
		return match (true) {
			preg_match('/sign in|signed in|not logged|logged into|authentication required|oauth|credential/i', $text) === 1 => Errors::NO_KEY,
			preg_match('/quota|rate.?limit|resource.?exhausted|\b429\b/i', $text) === 1 => Errors::RATE_LIMITED,
			preg_match('/no capacity|unavailable|overloaded|\b503\b/i', $text) === 1 => Errors::BUSY,
			preg_match('/time(d)? ?out|deadline/i', $text) === 1 => Errors::TIMEOUT,
			default => Errors::provider($text),
		};
	}

	/** Deletes the conversation the CLI saved for a process that ended. */
	private function forget(string $conversation): void {
		if (preg_match('/^[a-f0-9-]{8,64}$/', $conversation) !== 1) {
			return;
		}
		try {
			$process = new CliProcess([$this->binary(), 'conversations', 'clean', '--yes', $conversation], $this->env(), CliProcess::tempDir());
			$process->closeInput();
			$process->collect(microtime(true) + 20.0);
		} catch (\Throwable) {
			// Left in its home: the next start's clean takes it.
		}
	}

	private function streamingOn(): bool {
		return (bool)($this->settings['flags']['streaming'] ?? true);
	}

	private function env(): array {
		return [
			'HOME' => (string)($this->settings['home'] ?? ''),
			'PATH' => (string)($this->settings['path'] ?? '/usr/local/bin:/usr/bin:/bin'),
			'LANG' => 'C.UTF-8',
			'AGY_CLI_DISABLE_AUTO_UPDATE' => 'true',
		];
	}

	private function php(): string {
		$php = (string)($this->settings['php'] ?? '');
		// PHP_BINARY is php-fpm under a web server; the command line PHP sits beside it in PHP_BINDIR.
		return $php !== '' ? $php : PHP_BINDIR . '/php';
	}

	/** The binary's full path, or '' when there is none to run. */
	private function binary(): string {
		$binary = (string)($this->settings['binary'] ?? 'agy');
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

	/** `agy --help` of the installed version. */
	private function helpText(): string {
		$binary = $this->binary();
		return $this->help ??= $binary === '' ? '' : CliProcess::help($binary, $this->env(), (string)($this->settings['home'] ?? ''));
	}
}
