<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai\Engine;

use OCA\TalkAi\Ai\Request;

/**
 * A live command line model's process between Loop's turns (Turn::$session), Claude Code's
 * or Antigravity's: its MCP bridge's socket, the calls waiting there for their results, and
 * what the process was started with, so a request with another prompt or other tools gets a
 * new one. Dropping the session ends the process (and runs $onEnd: Antigravity's
 * conversation is deleted then).
 */
final class ClaudeSession {
	/** @var array<string, resource> tool_use id => the bridge's connection waiting for the result */
	public array $waiting = [];
	/** @var array<string, array{name: string, args: array}> calls the model made, by tool_use id */
	public array $calls = [];
	/** Cost reported so far (the CLI reports it summed per process). */
	public float $cost = 0.0;
	/** @var array{input: int, output: int, cached: int} tokens reported so far (Antigravity sums them per process) */
	public array $tokens = ['input' => 0, 'output' => 0, 'cached' => 0];
	/** The CLI's own id of its conversation ('' until it says). */
	public string $conversation = '';
	/** Whether the process answered its last question and waits for the next. */
	public bool $idle = false;
	/** @var (\Closure(self): void)|null what to do once the process ended */
	public ?\Closure $onEnd = null;

	/** @param resource $server */
	public function __construct(
		public readonly CliProcess $process,
		public $server,
		public readonly string $token,
		public readonly string $fingerprint,
	) {
	}

	public function alive(): bool {
		return $this->process->running();
	}

	/**
	 * Calls from the bridge: each kept with its connection until Loop has run it. A call
	 * without the CLI's id of it (Antigravity sends none; an older Claude Code) is paired with
	 * the first announced call of no call yet, else given an id of its own.
	 *
	 * @param list<string> $announced the ids of the calls the CLI said it makes, in order
	 */
	public function accept(array $announced): void {
		while (is_resource($this->server) && ($conn = @stream_socket_accept($this->server, 0)) !== false) {
			stream_set_blocking($conn, true);
			stream_set_timeout($conn, 5);
			$call = json_decode((string)fgets($conn), true);
			if (!is_array($call) || !hash_equals($this->token, (string)($call['token'] ?? ''))) {
				fclose($conn);
				continue;
			}
			$id = (string)($call['id'] ?? '');
			if ($id === '' || isset($this->waiting[$id])) {
				$id = '';
				foreach ($announced as $candidate) {
					if (!isset($this->waiting[$candidate])) {
						$id = $candidate;
						break;
					}
				}
				$id = $id !== '' ? $id : 'bridge-' . bin2hex(random_bytes(4));
			}
			$this->waiting[$id] = $conn;
			$this->calls[$id] = ['name' => (string)($call['name'] ?? ''), 'args' => (array)($call['args'] ?? [])];
		}
	}

	/** Loop's results to the calls waiting at the bridge; what else the tool message holds goes with the first. */
	public function answer(array $message): void {
		$extraText = Request::textOf($message);
		$images = array_map(fn (array $p) => ['type' => $p['type'], 'data' => $p['data']], Request::parts($message, 'image'));
		foreach (Request::parts($message, 'tool_result') as $result) {
			$conn = $this->waiting[$result['id']] ?? null;
			if ($conn === null) {
				continue;
			}
			$content = (string)$result['content'] . ($extraText !== '' ? "\n\n" . $extraText : '');
			@fwrite($conn, json_encode(['content' => $content, 'error' => (bool)$result['error'], 'images' => $images], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
			@fclose($conn);
			unset($this->waiting[$result['id']]);
			[$extraText, $images] = ['', []];
		}
		// A call Loop gave no result for must not hang the model.
		foreach ($this->waiting as $conn) {
			@fwrite($conn, '{"content": "Not run.", "error": true}' . "\n");
			@fclose($conn);
		}
		$this->waiting = [];
		$this->calls = [];
	}

	public function __destruct() {
		foreach ($this->waiting as $conn) {
			@fclose($conn);
		}
		if (is_resource($this->server)) {
			fclose($this->server);
		}
		if ($this->onEnd !== null) {
			$this->process->kill();
			($this->onEnd)($this);
		}
	}
}
