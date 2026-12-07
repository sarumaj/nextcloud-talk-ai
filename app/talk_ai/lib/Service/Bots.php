<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Service;

use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IGroupManager;

/**
 * The app's bots in Talk: the bot (id '', the engine the administrator chose) and further bots,
 * each with an engine of its own ("Claude" on claude-cli, "Gemini" on antigravity-cli), its own
 * model and fallback, and optionally the people and groups it answers alone (a subscription is
 * one person's). They share everything else: tools, limits, memory.
 *
 * Each further bot is a bot of its own in Talk, at nextcloudapp://talk_ai/<id> (Talk takes the
 * app from the address's first part), enabled per conversation as any bot. Which one a request
 * is for is the current bot, set where a request enters (Talk's event by its address, the
 * hand-offs and jobs by the id they carry); the engine, the name and the actor id the bot
 * writes as follow it.
 *
 * App config "bots": {id: {name, engine, model?, fallback?, users?, groups?}}.
 */
class Bots {
	public const KEY = 'bots';
	public const ID = '/^[a-z0-9][a-z0-9-]{0,31}$/';

	private static string $current = '';

	public function __construct(
		private IAppConfig $appConfig,
		private ?IGroupManager $groups = null,
	) {
	}

	/** The bot the request is for: '' for the bot, else a further bot's id. */
	public static function current(): string {
		return self::$current;
	}

	/** A bot's address in Talk. */
	public static function url(string $id): string {
		return $id === '' ? Application::BOT_URL : Application::BOT_URL . '/' . $id;
	}

	/** The bot of an address: '' for the bot, its id, or null for another app's. */
	public static function idOf(string $url): ?string {
		if ($url === Application::BOT_URL) {
			return '';
		}
		$id = str_starts_with($url, Application::BOT_URL . '/') ? substr($url, strlen(Application::BOT_URL) + 1) : '';
		return preg_match(self::ID, $id) === 1 ? $id : null;
	}

	/** The id Talk gives a bot's messages: "bot-" and the SHA-1 of its address. */
	public static function actorId(?string $id = null): string {
		return 'bot-' . sha1(self::url($id ?? self::$current));
	}

	/** @return array<string, array{name: string, engine: string, model?: string, fallback?: list<string>, users?: list<string>, groups?: list<string>}> the further bots */
	public function all(): array {
		$all = json_decode($this->appConfig->getValueString(Application::APP_ID, self::KEY, '{}'), true);
		$out = [];
		foreach (is_array($all) ? $all : [] as $id => $bot) {
			if (is_string($id) && preg_match(self::ID, $id) === 1 && is_array($bot) && trim((string)($bot['name'] ?? '')) !== '' && (string)($bot['engine'] ?? '') !== '') {
				$out[$id] = $bot;
			}
		}
		return $out;
	}

	public function get(string $id): ?array {
		return $this->all()[$id] ?? null;
	}

	/**
	 * The request is for this bot from now on: its engine, model and fallback. A bot no
	 * longer configured (removed while a job of it waited) is the bot.
	 */
	public function use(string $id): void {
		$bot = $id !== '' ? $this->get($id) : null;
		self::$current = $bot !== null ? $id : '';
		Engines::steer($bot === null ? null : [
			'engine' => (string)$bot['engine'],
			'model' => (string)($bot['model'] ?? ''),
			'fallback' => array_values(array_map('strval', (array)($bot['fallback'] ?? []))),
		]);
	}

	/** Whether the bot answers this person: everyone, or the people and groups it is limited to. */
	public function mayUse(string $id, string $userId): bool {
		$bot = $id !== '' ? $this->get($id) : null;
		$users = (array)($bot['users'] ?? []);
		$groups = (array)($bot['groups'] ?? []);
		if ($bot === null || ($users === [] && $groups === [])) {
			return true;
		}
		if (in_array($userId, $users, true)) {
			return true;
		}
		foreach ($groups as $group) {
			if ($this->groups !== null && !str_contains($userId, ':') && $this->groups->isInGroup($userId, (string)$group)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validates and normalises a further bot's configuration.
	 *
	 * @param array<string, mixed> $input
	 * @return array{array{name: string, engine: string, model?: string, fallback?: list<string>, users?: list<string>, groups?: list<string>}, array<string, string>}
	 */
	public static function validate(array $input): array {
		$errors = [];
		$name = trim((string)($input['name'] ?? ''));
		if ($name === '') {
			$errors['name'] = 'a name is required';
		}
		$engine = trim((string)($input['engine'] ?? ''));
		if (!in_array($engine, Engines::NAMES, true)) {
			$errors['engine'] = 'unknown engine';
		}
		$model = trim((string)($input['model'] ?? ''));
		$fallback = [];
		foreach ((array)($input['fallback'] ?? []) as $item) {
			$fb = trim((string)$item);
			if ($fb === '') {
				continue;
			}
			if (!in_array($fb, Engines::NAMES, true)) {
				$errors['fallback'] = 'unknown engine: ' . $fb;
				break;
			}
			if ($fb !== $engine && !in_array($fb, $fallback, true)) {
				$fallback[] = $fb;
			}
		}
		$cleanList = static function (mixed $raw): array {
			$out = [];
			foreach ((array)$raw as $item) {
				$v = mb_substr(trim((string)$item), 0, 64);
				if ($v !== '' && !in_array($v, $out, true)) {
					$out[] = $v;
				}
			}
			return $out;
		};
		$bot = ['name' => $name, 'engine' => $engine];
		if ($model !== '') {
			$bot['model'] = $model;
		}
		if ($fallback !== []) {
			$bot['fallback'] = $fallback;
		}
		$users = $cleanList($input['users'] ?? []);
		if ($users !== []) {
			$bot['users'] = $users;
		}
		$groups = $cleanList($input['groups'] ?? []);
		if ($groups !== []) {
			$bot['groups'] = $groups;
		}
		return [$bot, $errors];
	}

	/** Adds or changes a further bot (validated by the caller). */
	public function set(string $id, array $bot): void {
		$all = $this->all();
		$all[$id] = array_filter($bot, fn ($v) => $v !== null && $v !== '' && $v !== []);
		$this->store($all);
	}

	public function remove(string $id): void {
		$all = $this->all();
		unset($all[$id]);
		$this->store($all);
	}

	private function store(array $all): void {
		ksort($all);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY, json_encode((object)$all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
	}
}
