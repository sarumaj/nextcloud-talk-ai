<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

use OCA\TalkAi\Ai\Engine\AntigravityCli;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * Each person's own sign-in to a command line engine: a home per person and engine, used as the
 * CLI's HOME instead of the shared one once that person signed in there (PersonalLogins), so a
 * personal subscription answers only its owner.
 *
 *     <root>/<person>/person.json        {"uid": …}: whose directory it is (for the administrator's list)
 *     <root>/<person>/<engine>/          the CLI's home: its sign-in, nothing else of ours
 *     <root>/<person>/<engine>.json      {"account", "since", "used"}: shown, never a credential
 *     <root>/<person>/login/             a sign-in in progress (PersonalLogins), outside the home
 *
 * <person> is a hash of the user id (ids may hold any character); <root> is the app config
 * personal_homes, else the app's folder in Nextcloud's data directory (not served by the web
 * server). Every directory is 0700 and the process user's; a symbolic link where a directory of
 * ours should be is refused. A sandbox around the CLI (HomeLab's ai-cli-sandbox) gives each run
 * that one home and nothing else of <root>.
 *
 * The administrator's policy, per engine (app config, "yes"/"no"):
 *   personal_login_<engine>         whether people may sign in with their own account (no)
 *   personal_fallback_<engine>      Talk and the app's other ways in: someone without a sign-in
 *                                   of their own gets the shared one (yes), or "sign in first"
 *   personal_fallback_api_<engine>  the same for an API key bound to a person (no)
 * An engine where personal sign-ins are not offered answers everyone with its shared sign-in.
 */
class PersonalHomes implements PersonalCredentials {
	/**
	 * The engines with personal sign-ins, and how each CLI signs in: the arguments after its
	 * binary (login), whether it needs a terminal (pty) and a code pasted back (input), where its
	 * sign-in is in its home (signIn), the URL to open (url, its host fixed: nothing else the CLI
	 * prints is shown as a link), a device code to enter there (code), what it shows when it
	 * waits for the code to be pasted (prompt; null: no code to paste), the account it names
	 * (account), the keys the runner presses once when a screen shows (answers: a menu's choice)
	 * and its environment besides HOME, PATH and LANG (env). The patterns match the screen as
	 * plain text (PersonalLogins::plain()), escape sequences taken out.
	 *
	 * claude-cli, codex-cli and vibe-cli can follow with an entry each (Codex: `login
	 * --device-auth`, no terminal, a device code; Vibe: its OAuth device flow).
	 *
	 * @var array<string, array{login: list<string>, pty: bool, input: bool, signIn: string, url: string, code: ?string,
	 *     prompt: ?string, account: ?string, answers: list<array{screen: string, keys: string}>, env: array<string, string>,
	 *     provider: string}>
	 */
	public const ENGINES = [
		'antigravity-cli' => [
			// `agy` alone, not signed in (recorded 2026-12-25): a menu "Select login method:" with the
			// cursor on "> 1. Google OAuth" (Enter chooses it), then "Your browser should open
			// automatically. If not:" with the URL on one line, an OSC 8 link "Click here to
			// authenticate" and "paste the authorization code below:" over a text field. Before the
			// sign-in it writes other files into .gemini (config, state, installation id): only the
			// OAuth token means signed in.
			'login' => [],
			'pty' => true,
			'input' => true,
			'signIn' => AntigravityCli::SIGN_IN,
			'url' => '#https://accounts\.google\.com/o/oauth2/[^\s"\'<>\\\\\x1b\x07]+#',
			'code' => null,
			'prompt' => '/paste the authorization code/i',
			'account' => '/signed in (?:as|to) ([^\s"\'<>@]+@[A-Za-z0-9.-]+)/i',
			'answers' => [['screen' => '/Select login method:\s*>\s*1\.\s*Google OAuth/', 'keys' => "\r"]],
			'env' => ['AGY_CLI_DISABLE_AUTO_UPDATE' => 'true', 'TERM' => 'xterm', 'NO_COLOR' => '1'],
			'provider' => 'Google',
		],
	];

	/** last used is written at most this often (seconds). */
	private const TOUCH = 300;

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	/** Whether people may sign in to the engine with their own account. */
	public function offered(string $engine): bool {
		return isset(self::ENGINES[$engine]) && $this->appConfig->getValueString(Engines::APP, 'personal_login_' . $engine, 'no') === 'yes';
	}

	/** @return list<string> the engines where people may sign in */
	public function offeredEngines(): array {
		return array_values(array_filter(array_keys(self::ENGINES), fn (string $e) => $this->offered($e)));
	}

	public function settings(string $engine, string $userId): ?array {
		if (!$this->offered($engine) || !$this->signedIn($userId, $engine)) {
			return null;
		}
		$this->touch($userId, $engine);
		return ['home' => $this->home($userId, $engine)];
	}

	public function shared(string $engine, string $userId, bool $bound): bool {
		if (!$this->offered($engine)) {
			return true;
		}
		$key = ($bound ? 'personal_fallback_api_' : 'personal_fallback_') . $engine;
		return $this->appConfig->getValueString(Engines::APP, $key, $bound ? 'no' : 'yes') === 'yes';
	}

	/** Where the homes are: the app config personal_homes, else the app's folder in the data directory. */
	public function root(): string {
		$root = trim($this->appConfig->getValueString(Engines::APP, 'personal_homes', ''));
		if ($root === '') {
			$data = rtrim($this->config->getSystemValueString('datadirectory', ''), '/');
			if ($data === '') {
				throw new \RuntimeException('no data directory: set the app config personal_homes');
			}
			$root = $data . '/appdata_' . $this->config->getSystemValueString('instanceid', '') . '/' . Engines::APP . '/personal-homes';
		}
		return rtrim($root, '/');
	}

	/**
	 * The person's directory (it may not exist): a hash of the id under the root, never the id.
	 *
	 * @psalm-taint-escape input
	 */
	public function personDir(string $userId): string {
		return $this->root() . '/' . substr(hash('sha256', 'talk_ai-person|' . $userId), 0, 32);
	}

	/**
	 * The person's home for the engine (it may not exist); the engine one of ENGINES.
	 *
	 * @psalm-taint-escape input
	 */
	public function home(string $userId, string $engine): string {
		if (!isset(self::ENGINES[$engine])) {
			throw new \InvalidArgumentException('no personal sign-in for ' . $engine);
		}
		return $this->personDir($userId) . '/' . $engine;
	}

	public function signedIn(string $userId, string $engine): bool {
		if (!isset(self::ENGINES[$engine])) {
			return false;
		}
		$home = $this->home($userId, $engine);
		$file = $home . '/' . self::ENGINES[$engine]['signIn'];
		// The file's real path is where it should be: no link anywhere on the way (root, person, home, the CLI's folders).
		$root = realpath($this->root());
		$real = is_file($file) ? realpath($file) : false;
		return $root !== false && $real !== false && hash_equals($root . substr($file, strlen($this->root())), $real);
	}

	/**
	 * The person's directory and home for the engine, made where missing: 0700, the process
	 * user's, no symbolic links; the home's path.
	 */
	public function prepare(string $userId, string $engine): string {
		$home = $this->home($userId, $engine);
		$this->preparePerson($userId);
		self::directory($home, false);
		return $home;
	}

	/** The person's directory, made where missing (as prepare()); its path. */
	public function preparePerson(string $userId): string {
		$root = $this->root();
		if (!str_starts_with($root, '/')) {
			throw new \RuntimeException('personal_homes must be an absolute path');
		}
		self::directory($root, true);
		$person = $this->personDir($userId);
		self::directory($person, false);
		if (!is_file($person . '/person.json')) {
			self::writeFile($person . '/person.json', (string)json_encode(['uid' => $userId], JSON_UNESCAPED_UNICODE));
		}
		return $person;
	}

	/** A record of the sign-in: the account the CLI named (or ''), and since when. */
	public function record(string $userId, string $engine, string $account): void {
		$meta = $this->meta($userId, $engine);
		// Shown on the page and by occ: no control characters, nothing a terminal or console markup acts on.
		$account = mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f-\x9f<>]/u', '', $account)), 0, 200);
		$meta['account'] = $account !== '' ? $account : (string)($meta['account'] ?? '');
		$meta['since'] = time();
		self::writeFile($this->home($userId, $engine) . '.json', (string)json_encode($meta, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * What the person and the administrator may see of a sign-in.
	 *
	 * @return array{signedIn: bool, account: string, since: int, used: int}
	 */
	public function info(string $userId, string $engine): array {
		if (!$this->signedIn($userId, $engine)) {
			return ['signedIn' => false, 'account' => '', 'since' => 0, 'used' => 0];
		}
		$meta = $this->meta($userId, $engine);
		$since = (int)($meta['since'] ?? 0) ?: (int)@filemtime($this->home($userId, $engine) . '/' . self::ENGINES[$engine]['signIn']);
		return ['signedIn' => true, 'account' => (string)($meta['account'] ?? ''), 'since' => $since, 'used' => (int)($meta['used'] ?? 0)];
	}

	/**
	 * Every personal sign-in there is (for occ): whose, which engine, the account, since, last used.
	 *
	 * @return list<array{uid: string, engine: string, account: string, since: int, used: int}>
	 */
	public function all(): array {
		$out = [];
		foreach ($this->people() as ['uid' => $uid]) {
			foreach (array_keys(self::ENGINES) as $engine) {
				$info = $this->info($uid, $engine);
				if ($info['signedIn']) {
					$out[] = ['uid' => $uid, 'engine' => $engine, 'account' => $info['account'], 'since' => $info['since'], 'used' => $info['used']];
				}
			}
		}
		usort($out, fn (array $a, array $b) => [$a['uid'], $a['engine']] <=> [$b['uid'], $b['engine']]);
		return $out;
	}

	/** @return list<array{uid: string, dir: string}> everyone with a directory (a list: an id of digits stays a string) */
	public function people(): array {
		$root = $this->root();
		$out = [];
		if (!is_dir($root) || is_link($root)) {
			return $out;
		}
		foreach (array_diff(@scandir($root) ?: [], ['.', '..']) as $name) {
			$dir = $root . '/' . $name;
			if (preg_match('/^[a-f0-9]{32}$/', $name) !== 1 || !is_dir($dir) || is_link($dir)) {
				continue;
			}
			$person = json_decode((string)@file_get_contents($dir . '/person.json'), true);
			$uid = is_array($person) ? (string)($person['uid'] ?? '') : '';
			// Only a directory whose name fits the id it names: a file written into another's is not believed.
			if ($uid !== '' && hash_equals($this->personDir($uid), $dir)) {
				$out[] = ['uid' => $uid, 'dir' => $dir];
			}
		}
		return $out;
	}

	/** Removes the person's home for an engine (its sign-in) and its record; null: everything of the person. */
	public function remove(string $userId, ?string $engine = null): bool {
		$person = $this->personDir($userId);
		if (!file_exists($person) && !is_link($person)) {
			return false;
		}
		if ($engine === null || is_link($person) || !is_dir($person)) {
			// A link where the person's directory should be is taken away itself, never followed.
			self::removeTree($person);
			return true;
		}
		$home = $this->home($userId, $engine);
		$had = file_exists($home) || is_link($home);
		self::removeTree($home);
		@unlink($home . '.json');
		return $had;
	}

	/**
	 * Removes a tree without following a symbolic link out of it.
	 *
	 * @throws \RuntimeException when something of it is left (a sign-out must not say done when it is not)
	 */
	public static function removeTree(string $path): void {
		self::removeQuietly($path);
		clearstatcache();
		if (file_exists($path) || is_link($path)) {
			throw new \RuntimeException('could not remove ' . basename($path));
		}
	}

	private static function removeQuietly(string $path): void {
		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		// The CLI may have left a directory it cannot be listed or entered without.
		@chmod($path, 0700);
		foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
			self::removeQuietly($path . '/' . $name);
		}
		@rmdir($path);
	}

	/** Makes a directory 0700 where missing; a symbolic link or another owner's is refused. */
	private static function directory(string $path, bool $parents): void {
		if (is_link($path)) {
			throw new \RuntimeException('a symbolic link where a personal home should be: ' . basename($path));
		}
		if (!is_dir($path)) {
			$old = umask(0077);
			try {
				if (!@mkdir($path, 0700, $parents) && !is_dir($path)) {
					throw new \RuntimeException('cannot make the directory for personal homes');
				}
			} finally {
				umask($old);
			}
		}
		if (is_link($path) || (function_exists('posix_geteuid') && @fileowner($path) !== posix_geteuid())) {
			throw new \RuntimeException('a personal home that is not the server\'s: ' . basename($path));
		}
		@chmod($path, 0700);
	}

	/** Writes a file 0600 by renaming a temporary one over it (never through a link). */
	private static function writeFile(string $path, string $content): void {
		$tmp = $path . '.' . bin2hex(random_bytes(4));
		$old = umask(0077);
		try {
			if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $path)) {
				@unlink($tmp);
				throw new \RuntimeException('cannot write ' . basename($path));
			}
		} finally {
			umask($old);
		}
	}

	private function meta(string $userId, string $engine): array {
		$file = $this->home($userId, $engine) . '.json';
		$meta = is_link($file) ? null : json_decode((string)@file_get_contents($file), true);
		return is_array($meta) ? $meta : [];
	}

	private function touch(string $userId, string $engine): void {
		$meta = $this->meta($userId, $engine);
		if ((int)($meta['used'] ?? 0) > time() - self::TOUCH) {
			return;
		}
		$meta['used'] = time();
		try {
			self::writeFile($this->home($userId, $engine) . '.json', (string)json_encode($meta, JSON_UNESCAPED_UNICODE));
		} catch (\RuntimeException) {
			// Last used is for show: an answer never fails over it.
		}
	}
}
