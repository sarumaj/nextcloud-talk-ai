<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Security\ISecureRandom;

/**
 * The keys of the OpenAI-compatible API, one per client app: "tai_<id>_<secret>", shown once
 * when made. Kept in the app config (lazy, "api_key_<id>"), with the id for the lookup and
 * only an HMAC of the whole key with the instance's secret, compared in constant time.
 * Each key has a name, the models it may use ("*": all), its limits (requests per minute,
 * per 24 hours, at once; 0: none), optionally the Nextcloud user it acts for, and when it was
 * made and last used.
 *
 * @psalm-type Key = array{id: string, name: string, hash: string, models: list<string>, rate: int, daily: int,
 *     concurrent: int, user: string, created: int, last_used: int}
 */
class ApiKeys {
	public const PREFIX = 'api_key_';
	/** When a key was last used, apart from its record. */
	public const USED = 'api_used_';
	public const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';
	private const FORMAT = '/^tai_([a-f0-9]{12})_([A-Za-z0-9]{40})$/';
	/** last_used is written at most this often (seconds): not on every request. */
	private const TOUCH = 60;

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private ISecureRandom $random,
	) {
	}

	/**
	 * A new key; the key itself is in the result only here.
	 *
	 * @param list<string> $models
	 * @return array{0: string, 1: array} the key and its record
	 */
	public function create(string $name, array $models, int $rate, int $daily, int $concurrent, string $user = ''): array {
		if (preg_match(self::NAME, $name) !== 1 || preg_match('/^[a-f0-9]{12}$/', $name) === 1) {
			throw new \InvalidArgumentException('a name of letters, digits, ".", "_" and "-", at most 64, and not like a key\'s id');
		}
		if ($this->byName($name) !== null) {
			throw new \InvalidArgumentException('a key named ' . $name . ' exists');
		}
		$models = self::checked($models, $rate, $daily, $concurrent);
		do {
			$id = bin2hex(random_bytes(6));
		} while ($this->get($id) !== null);
		$key = 'tai_' . $id . '_' . $this->random->generate(40, ISecureRandom::CHAR_ALPHANUMERIC);
		$record = ['id' => $id, 'name' => $name, 'hash' => $this->hash($key), 'models' => $models, 'rate' => $rate,
			'daily' => $daily, 'concurrent' => $concurrent, 'user' => $user, 'created' => time(), 'last_used' => 0];
		$this->put($record);
		return [$key, $record];
	}

	/**
	 * Changes a key's models and limits (its name, user and secret stay); its record without the
	 * hash, or null when there is no such key.
	 *
	 * @param list<string> $models
	 */
	public function update(string $id, array $models, int $rate, int $daily, int $concurrent): ?array {
		$models = self::checked($models, $rate, $daily, $concurrent);
		$record = $this->get($id);
		if ($record === null) {
			return null;
		}
		$record = ['models' => $models, 'rate' => $rate, 'daily' => $daily, 'concurrent' => $concurrent] + $record;
		// Read again right before the write, which narrows (not closes) the window in which a revoke
		// meanwhile is undone; Nextcloud's app config then updates a row that is gone, which brings
		// nothing back. A revoke is final either way when made after the change.
		if ($this->get($id) === null) {
			return null;
		}
		$this->put($record);
		unset($record['hash']);
		return $record;
	}

	/**
	 * The models as a key keeps them, once the limits are checked.
	 *
	 * @param list<string> $models
	 * @return list<string>
	 */
	private static function checked(array $models, int $rate, int $daily, int $concurrent): array {
		$models = array_values(array_unique(array_filter(array_map('trim', $models), 'strlen')));
		if ($models === []) {
			throw new \InvalidArgumentException('name the models the key may use (or *)');
		}
		foreach ($models as $model) {
			if (strlen($model) > 100 || preg_match('/[\x00-\x1f,]/', $model) === 1) {
				throw new \InvalidArgumentException('a model id is at most 100 characters (as a request\'s), without commas');
			}
		}
		if ($rate < 0 || $daily < 0 || $concurrent < 0) {
			throw new \InvalidArgumentException('a limit is 0 (none) or more');
		}
		return $models;
	}

	/** @return list<array> every key, by name; without their hashes */
	public function all(): array {
		$out = [];
		foreach ($this->appConfig->getKeys(Engines::APP) as $key) {
			if (str_starts_with($key, self::PREFIX) && ($record = $this->get(substr($key, strlen(self::PREFIX)))) !== null) {
				unset($record['hash']);
				$out[] = $record;
			}
		}
		usort($out, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
		return $out;
	}

	/** The record of the key a client presents, or null when it is no key of ours. */
	public function find(string $presented): ?array {
		if (preg_match(self::FORMAT, $presented, $m) !== 1) {
			return null;
		}
		$record = $this->get($m[1]);
		if ($record === null || !hash_equals($record['hash'], $this->hash($presented))) {
			return null;
		}
		return $record;
	}

	/** Revokes a key by its name or id; whether there was one. */
	public function revoke(string $nameOrId): bool {
		$record = $this->byName($nameOrId) ?? (preg_match('/^[a-f0-9]{12}$/', $nameOrId) === 1 ? $this->get($nameOrId) : null);
		if ($record === null) {
			return false;
		}
		$this->appConfig->deleteKey(Engines::APP, self::PREFIX . $record['id']);
		$this->appConfig->deleteKey(Engines::APP, self::USED . $record['id']);
		return true;
	}

	/** Revokes every key bound to the user (their user is deleted: a new one of the same id gets none); how many. */
	public function revokeForUser(string $user): int {
		$revoked = 0;
		foreach ($this->all() as $record) {
			if ($user !== '' && $record['user'] === $user && $this->revoke($record['id'])) {
				$revoked++;
			}
		}
		return $revoked;
	}

	/**
	 * The key was used now (written at most once a minute), apart from the key's record: a
	 * request still running when the key is revoked must not write the record back.
	 */
	public function touch(array $record): void {
		if ((int)$record['last_used'] > time() - self::TOUCH) {
			return;
		}
		$this->appConfig->setValueString(Engines::APP, self::USED . $record['id'], (string)time(), lazy: true);
	}

	/** Whether the key may use the model (its list names it, or "*"). */
	public static function allows(array $record, string $model): bool {
		$models = (array)($record['models'] ?? []);
		return in_array('*', $models, true) || in_array($model, $models, true);
	}

	private function byName(string $name): ?array {
		foreach ($this->all() as $record) {
			if ($record['name'] === $name) {
				return $this->get($record['id']);
			}
		}
		return null;
	}

	private function get(string $id): ?array {
		if (preg_match('/^[a-f0-9]{12}$/', $id) !== 1) {
			return null;
		}
		$record = json_decode($this->appConfig->getValueString(Engines::APP, self::PREFIX . $id, '', lazy: true), true);
		if (!is_array($record) || !is_string($record['hash'] ?? null) || ($record['id'] ?? '') !== $id) {
			return null;
		}
		return ['id' => $id, 'name' => (string)($record['name'] ?? ''), 'hash' => $record['hash'],
			'models' => array_values(array_map('strval', (array)($record['models'] ?? []))), 'rate' => (int)($record['rate'] ?? 0),
			'daily' => (int)($record['daily'] ?? 0), 'concurrent' => (int)($record['concurrent'] ?? 0), 'user' => (string)($record['user'] ?? ''),
			'created' => (int)($record['created'] ?? 0),
			'last_used' => (int)$this->appConfig->getValueString(Engines::APP, self::USED . $id, '0', lazy: true)];
	}

	private function put(array $record): void {
		unset($record['last_used']);
		$this->appConfig->setValueString(Engines::APP, self::PREFIX . $record['id'],
			(string)json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lazy: true, sensitive: true);
	}

	private function hash(string $key): string {
		$secret = $this->config->getSystemValueString('secret', '');
		if ($secret === '') {
			// Every Nextcloud has one (config.php); without it a key cannot be checked safely.
			throw new \RuntimeException('the instance has no secret');
		}
		return hash_hmac('sha256', $key, $secret);
	}
}
