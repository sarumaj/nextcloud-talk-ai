<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/**
 * A person signing in to a command line engine with their own account, from their personal
 * settings: the CLI's own sign-in, run in their home (PersonalHomes) by Bridge/login.php apart
 * from the web request, which this class starts, reads, answers and stops through files in the
 * person's login directory.
 *
 *     signed-out ──start()──▶ starting ──(URL printed)──▶ waiting ──submit(code)──▶ checking
 *          ▲                     │                          │                        │
 *          │                     └──────────┬───────────────┴────────────────────────┤
 *          │                     failed / expired / cancelled             signed-in ◀┘
 *          └──────────────── signOut() (the home removed) ◀────────────────────┘
 *
 * One sign-in per person at a time (a lock and the login directory), each with a deadline
 * (TIMEOUT); clean() ends those whose runner stopped answering and removes what an abandoned
 * attempt left. Only the URL (on the CLI's provider's host), a device code and the account are
 * taken from what the CLI prints; nothing else of it reaches the person or the log.
 */
class PersonalLogins {
	/** Each CLI's binary when its engine's settings name none. */
	private const BINARIES = ['antigravity-cli' => 'agy', 'claude-cli' => 'claude', 'codex-cli' => 'codex', 'vibe-cli' => 'vibe'];
	/** Seconds a sign-in may take, from its start. */
	public const TIMEOUT = 600;
	/** A runner whose heartbeat is older than this (seconds) is taken for dead. */
	private const STALE = 30;
	/** A finished attempt's directory is kept this long (seconds) for its last status. */
	private const KEEP = 600;

	public function __construct(
		private PersonalHomes $homes,
		private Config $config,
	) {
	}

	/**
	 * Starts the person's sign-in to the engine, or gives the one already running.
	 *
	 * @throws \DomainException with the reason as its message: not-offered, signed-in, busy (another
	 *                          engine's sign-in runs), no-cli, no-php, failed
	 */
	public function start(string $userId, string $engine): array {
		if (!$this->homes->offered($engine)) {
			throw new \DomainException('not-offered');
		}
		if (PersonalHomes::ENGINES[$engine]['kind'] !== 'cli') {
			// An API key is pasted, not signed in with (saveKey()).
			throw new \DomainException('use-key');
		}
		return $this->locked($userId, true, function () use ($userId, $engine): array {
			if ($this->homes->signedIn($userId, $engine)) {
				throw new \DomainException('signed-in');
			}
			$dir = $this->loginDir($userId);
			$spec = $this->spec($dir);
			if ($spec !== null && $this->running($dir)) {
				if (($spec['engine'] ?? '') !== $engine) {
					throw new \DomainException('busy');
				}
				return $this->status($userId, $engine);
			}
			$settings = $this->config->engine($engine);
			$binary = self::binary($settings, self::BINARIES[$engine] ?? '');
			if ($binary === '') {
				throw new \DomainException('no-cli');
			}
			$php = (string)($settings['php'] ?? '') ?: PHP_BINDIR . '/php';
			if (!is_file($php) || !is_executable($php)) {
				throw new \DomainException('no-php');
			}
			$home = $this->homes->prepare($userId, $engine);
			PersonalHomes::removeTree($dir);
			$old = umask(0077);
			try {
				if (!@mkdir($dir, 0700)) {
					throw new \DomainException('failed');
				}
			} finally {
				umask($old);
			}
			$def = PersonalHomes::ENGINES[$engine];
			$env = ['HOME' => $home, 'PATH' => (string)($settings['path'] ?? '/usr/local/bin:/usr/bin:/bin'), 'LANG' => 'C.UTF-8'] + $def['env'];
			file_put_contents($dir . '/spec.json', json_encode(['engine' => $engine, 'argv' => [$binary, ...$def['login']], 'env' => $env, 'home' => $home,
				'signIn' => $def['signIn'], 'pty' => $def['pty'], 'input' => $def['input'], 'answers' => $def['answers'], 'capture' => $def['capture'], 'retry' => $def['retry'],
				'timeout' => self::TIMEOUT],
				JSON_UNESCAPED_SLASHES));
			$this->spawn($php, $dir);
			return $this->status($userId, $engine);
		});
	}

	/**
	 * Where the person's sign-in to the engine stands, for their settings page: the state, the URL
	 * to open and the code to enter where there are, whether a code is to be pasted back, why it
	 * failed, and once signed in the account, since when and when last used.
	 *
	 * @return array{engine: string, provider: string, kind: string, state: string, url: string, code: string, input: bool, reason: string,
	 *     account: string, since: int, used: int, deadline: int}
	 */
	public function status(string $userId, string $engine): array {
		$def = PersonalHomes::ENGINES[$engine] ?? null;
		$out = ['engine' => $engine, 'provider' => $def['provider'] ?? '', 'kind' => $def['kind'] ?? 'cli', 'state' => 'signed-out', 'url' => '', 'code' => '',
			'input' => false, 'reason' => '', 'account' => '', 'since' => 0, 'used' => 0, 'deadline' => 0];
		if ($def === null) {
			return $out;
		}
		$dir = $this->loginDir($userId);
		$spec = $this->spec($dir);
		$state = $spec !== null && ($spec['engine'] ?? '') === $engine ? $this->state($dir) : null;
		if ($state !== null && $this->homes->signedIn($userId, $engine)) {
			// Signed in (the runner may still be giving the CLI a moment): the record once, the attempt gone once it ended.
			if (!is_file($dir . '/recorded')) {
				$this->homes->record($userId, $engine, self::account($dir, $def));
				@touch($dir . '/recorded');
			}
			if (!$this->running($dir)) {
				PersonalHomes::removeTree($dir);
			}
		}
		$info = $this->homes->info($userId, $engine);
		if ($info['signedIn']) {
			return ['state' => 'signed-in', 'account' => $info['account'], 'since' => $info['since'], 'used' => $info['used']] + $out;
		}
		if ($spec === null || ($spec['engine'] ?? '') !== $engine) {
			return $out;
		}
		if ($state === null || ($state['state'] ?? '') === 'running') {
			// A runner that never wrote its state, or whose heartbeat stopped, is not coming back.
			if (!$this->running($dir)) {
				return ['state' => 'failed', 'reason' => 'stopped'] + $out;
			}
			// One reading of what the CLI printed, for the URL and for its question alike.
			$raw = self::raw($dir);
			$found = self::found(TerminalText::plain($raw), $def);
			// A code handed over is being checked until the CLI asks again (it refused it) or signs in; the
			// person is asked once the CLI shows its URL (or code) and, where a code is pasted back, asks for it.
			$since = is_file($dir . '/submitted') ? (int)@file_get_contents($dir . '/submitted') : null;
			$asks = self::asks(TerminalText::plain(substr($raw, $since ?? 0)), $def);
			$checking = $since !== null && !$asks;
			return ['state' => $checking ? 'checking' : (($found['url'] !== '' || $found['code'] !== '') && $asks ? 'waiting' : 'starting'),
				'url' => $found['url'], 'code' => $found['code'], 'input' => $def['input'], 'deadline' => (int)($state['deadline'] ?? 0)] + $out;
		}
		$final = (string)$state['state'];
		return ['state' => 'failed', 'reason' => in_array($final, ['expired', 'cancelled'], true) ? $final : 'failed'] + $out;
	}

	/**
	 * Keeps the API key the person pasted as their sign-in (an engine of kind "key").
	 *
	 * @throws \DomainException not-offered, bad-key, not-a-key-engine
	 */
	public function saveKey(string $userId, string $engine, #[\SensitiveParameter] string $key): array {
		if (!$this->homes->offered($engine)) {
			throw new \DomainException('not-offered');
		}
		return $this->locked($userId, true, function () use ($userId, $engine, $key): array {
			$this->homes->saveKey($userId, $engine, $key);
			return $this->status($userId, $engine);
		});
	}

	/**
	 * Hands the code the person pasted to the CLI that waits for it.
	 *
	 * @throws \DomainException not-waiting, bad-code
	 */
	public function submit(string $userId, string $engine, #[\SensitiveParameter] string $code): array {
		$code = trim($code);
		// A code or the whole URL the browser landed on: printable, no spaces, nothing a terminal acts on.
		if (preg_match('/^[\x21-\x7e]{1,4096}$/', $code) !== 1) {
			throw new \DomainException('bad-code');
		}
		return $this->locked($userId, false, function () use ($userId, $engine, $code): array {
			$dir = $this->loginDir($userId);
			$spec = $this->spec($dir);
			// Only while the CLI waits for a code: its URL is out, no code is being checked, it has no sign-in yet.
			$status = $this->status($userId, $engine);
			if ($spec === null || ($spec['engine'] ?? '') !== $engine || !($spec['input'] ?? false) || $status['state'] !== 'waiting' || $status['url'] === '') {
				throw new \DomainException('not-waiting');
			}
			$tmp = $dir . '/input.' . bin2hex(random_bytes(4));
			$old = umask(0077);
			try {
				file_put_contents($tmp, $code);
				// From here on the CLI's question must come anew before another code is taken.
				file_put_contents($dir . '/submitted', (string)strlen(self::raw($dir)));
				rename($tmp, $dir . '/input');
			} finally {
				umask($old);
			}
			return $this->status($userId, $engine);
		});
	}

	/** Stops the person's sign-in in progress (any engine's), and removes what it left. */
	public function cancel(string $userId): void {
		$this->locked($userId, false, function () use ($userId): void {
			$this->stop($this->loginDir($userId));
			// A home that never got its sign-in goes with the attempt.
			foreach (array_keys(PersonalHomes::ENGINES) as $engine) {
				if (!$this->homes->signedIn($userId, $engine)) {
					$this->homes->remove($userId, $engine);
				}
			}
		});
	}

	/** Signs the person out of the engine: any attempt stopped, their home for it removed. */
	public function signOut(string $userId, string $engine): bool {
		return $this->locked($userId, false, function () use ($userId, $engine): bool {
			$dir = $this->loginDir($userId);
			if (($this->spec($dir)['engine'] ?? '') === $engine) {
				$this->stop($dir);
			}
			return $this->homes->remove($userId, $engine);
		});
	}

	/** Everything of the person (their user is deleted): any attempt stopped, every home removed. */
	public function removePerson(string $userId): void {
		$this->locked($userId, false, fn () => $this->stop($this->loginDir($userId)));
		$this->homes->remove($userId);
	}

	/**
	 * Ends attempts whose runner stopped answering or ran past its deadline, removes finished
	 * attempts after a while and homes an abandoned attempt left without a sign-in; how many.
	 */
	public function clean(): int {
		$cleaned = 0;
		foreach ($this->homes->people() as ['uid' => $uid, 'dir' => $person]) {
			$this->locked($uid, false, function () use ($uid, $person, &$cleaned): void {
				$dir = $person . '/login';
				$state = $this->state($dir);
				if (is_dir($dir)) {
					$running = $this->running($dir);
					$finishedAt = (int)($state['updated'] ?? (int)@filemtime($dir));
					if ((!$running && $finishedAt < time() - self::KEEP) || ($running && (int)($state['deadline'] ?? 0) < time() - self::STALE)
						|| ($state === null && (int)@filemtime($dir) < time() - self::TIMEOUT)) {
						$this->stop($dir);
						$cleaned++;
					}
				}
				if (!is_dir($dir)) {
					foreach (array_keys(PersonalHomes::ENGINES) as $engine) {
						if (is_dir($person . '/' . $engine) && !$this->homes->signedIn($uid, $engine) && $this->homes->remove($uid, $engine)) {
							$cleaned++;
						}
					}
				}
			});
		}
		return $cleaned;
	}

	private function loginDir(string $userId): string {
		return $this->homes->personDir($userId) . '/login';
	}

	/** The attempt's spec.json, or null when there is no attempt. */
	private function spec(string $dir): ?array {
		if (is_link($dir) || is_link($dir . '/spec.json')) {
			return null;
		}
		$spec = json_decode((string)@file_get_contents($dir . '/spec.json'), true);
		return is_array($spec) ? $spec : null;
	}

	/** The runner's state.json, or null before it wrote one. */
	private function state(string $dir): ?array {
		if (is_link($dir) || is_link($dir . '/state.json')) {
			return null;
		}
		$state = json_decode((string)@file_get_contents($dir . '/state.json'), true);
		return is_array($state) ? $state : null;
	}

	/** Whether the attempt's runner works: it says so and its heartbeat is fresh (a new attempt: a few seconds to start). */
	private function running(string $dir): bool {
		$state = $this->state($dir);
		if ($state === null) {
			return is_file($dir . '/spec.json') && (int)@filemtime($dir . '/spec.json') > time() - self::STALE;
		}
		return ($state['state'] ?? '') === 'running' && (int)($state['updated'] ?? 0) > time() - self::STALE;
	}

	/** Asks the runner to stop, waits for it a moment, and removes the attempt's directory. */
	private function stop(string $dir): void {
		if (!is_dir($dir) || is_link($dir)) {
			PersonalHomes::removeTree($dir);
			return;
		}
		if ($this->running($dir)) {
			@touch($dir . '/cancel');
			for ($i = 0; $i < 30 && ($this->state($dir)['state'] ?? 'running') === 'running' && $this->running($dir); $i++) {
				usleep(100000);
			}
		}
		PersonalHomes::removeTree($dir);
	}

	/**
	 * Starts the runner apart from this request: a shell puts it in the background (in a session
	 * of its own where setsid is there) and exits at once, so the request does not wait for it.
	 * Only fixed words go through the shell; the paths are its arguments.
	 */
	private function spawn(string $php, string $dir): void {
		$runner = __DIR__ . '/Bridge/login.php';
		$argv = ['/bin/sh', '-c', 'if command -v setsid >/dev/null 2>&1; then setsid "$0" "$@"; else "$0" "$@"; fi </dev/null >/dev/null 2>&1 &',
			$php, $runner, $dir];
		$proc = proc_open($argv, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $dir, ['PATH' => '/usr/bin:/bin']);
		if (!is_resource($proc)) {
			throw new \DomainException('failed');
		}
		proc_close($proc);
	}

	/**
	 * The URL and device code the CLI printed (its last ones: a CLI that renews its link prints the new one).
	 *
	 * @return array{url: string, code: string}
	 */
	private static function found(string $text, array $def): array {
		$url = '';
		preg_match_all((string)$def['url'], $text, $urls, PREG_OFFSET_CAPTURE);
		foreach ($urls[0] as [$match, $offset]) {
			// Only a whole one: a URL that runs to the end of what was read may still be coming.
			if ($offset + strlen($match) < strlen($text)) {
				$url = $match;
			}
		}
		$code = '';
		if (($def['code'] ?? null) !== null && preg_match_all((string)$def['code'], $text, $codes) > 0) {
			$code = (string)end($codes[1]);
		}
		return ['url' => $url, 'code' => $code];
	}

	/** Whether the CLI asks for the code to be pasted in this text (always, for a CLI that takes none). */
	private static function asks(string $text, array $def): bool {
		$prompt = $def['prompt'] ?? null;
		return !is_string($prompt) || preg_match($prompt, $text) === 1;
	}

	/** What the CLI printed, as it printed it (at most what the runner keeps). */
	private static function raw(string $dir): string {
		return is_link($dir . '/output.log') ? '' : (string)@file_get_contents($dir . '/output.log', false, null, 0, 262144);
	}

	/** The account the CLI named on signing in, or ''. */
	private static function account(string $dir, array $def): string {
		if (($def['account'] ?? null) === null || preg_match_all((string)$def['account'], self::output($dir), $m) < 1) {
			return '';
		}
		return mb_substr((string)end($m[1]), 0, 200);
	}

	/** What the CLI printed, as plain text (TerminalText). */
	public static function output(string $dir): string {
		return TerminalText::plain(self::raw($dir));
	}

	/** The CLI's binary from the engine's settings (a name looked up in its PATH), or '' when there is none to run. */
	private static function binary(array $settings, string $default): string {
		$binary = (string)($settings['binary'] ?? $default);
		if (!str_contains($binary, '/')) {
			foreach (explode(':', (string)($settings['path'] ?? '/usr/local/bin:/usr/bin:/bin')) as $dir) {
				if (is_file($dir . '/' . $binary) && is_executable($dir . '/' . $binary)) {
					return $dir . '/' . $binary;
				}
			}
			return '';
		}
		return is_file($binary) && is_executable($binary) ? $binary : '';
	}

	/**
	 * What $work gives under the person's lock (a file in their directory): one start, answer or
	 * stop of their sign-in at a time.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function locked(string $userId, bool $create, callable $work): mixed {
		$person = $this->homes->personDir($userId);
		if ($create) {
			$this->homes->preparePerson($userId);
		} elseif (!is_dir($person) || is_link($person)) {
			// Nothing of the person: nothing to share a lock over.
			return $work();
		}
		$lock = @fopen($person . '/lock', 'c');
		if ($lock === false) {
			throw new \RuntimeException('cannot open the lock of a personal sign-in');
		}
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new \RuntimeException('cannot lock a personal sign-in');
			}
			return $work();
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}
}
