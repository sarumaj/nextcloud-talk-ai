<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

use OCA\TalkAi\Ai\Engine\Missing;
use OCP\IAppConfig;
use OCP\Server;

/**
 * Builds the engine the administrator chose (app config "ai_engine"), or one by
 * name, once per request; each with its settings from Config.
 */
class Engines {
	/** The app whose settings hold the layer's: the one place to change when lib/Ai/ becomes an app. */
	public const APP = 'talk_ai';
	/** Engines over HTTP: name => class, built with (Http, settings). */
	public const HTTP = [
		'anthropic' => Engine\Anthropic::class,
		'gemini' => Engine\Gemini::class,
		'openai' => Engine\OpenAiCompatible::class,
	];

	/**
	 * Another bot's choice, for the request (the app's further bots): its engine, model and
	 * fallback instead of the administrator's, and no scenario's engine or model.
	 *
	 * @var array{engine: string, model: string, fallback: list<string>}|null
	 */
	private static ?array $steered = null;

	/** The person a request runs for, where their own sign-in may answer (PersonalCredentials); null: none. */
	private static ?string $person = null;

	/** Whether the person's requests come with an API key bound to them (else Talk's and the app's). */
	private static bool $bound = false;

	private static ?PersonalCredentials $personal = null;

	/** @var array<string, Engine> */
	private array $built = [];
	private ?Engine $fixed = null;
	/** Whether the engine build() made last runs on a person's own sign-in. */
	private bool $own = false;

	public function __construct(
		private IAppConfig $appConfig,
		private ?Config $config = null,
		private ?Http $http = null,
		private ?\OCP\TaskProcessing\IManager $taskProcessing = null,
		/** Records every engine's turns for monitoring; none in tests. */
		private ?Watch $watch = null,
	) {
	}

	/** Every engine there is, in the order the settings page lists them. */
	public const NAMES = ['anthropic', 'gemini', 'openai', 'claude-cli', 'antigravity-cli', 'vibe-cli', 'codex-cli', 'taskprocessing'];

	/** @param array{engine: string, model: string, fallback: list<string>}|null $choice null: the administrator's choice again */
	public static function steer(?array $choice): void {
		self::$steered = $choice;
	}

	/**
	 * The requests from now on run for this person (a question in Talk, an API key bound to a
	 * user): an engine with a personal sign-in for them (PersonalCredentials) answers with it;
	 * without one, the administrator's policy says whether the shared sign-in does. null: no person.
	 *
	 * @param bool $bound the requests come with an API key bound to the person
	 */
	public static function person(?string $userId, bool $bound = false): void {
		self::$person = $userId !== '' ? $userId : null;
		self::$bound = $bound;
	}

	/** @return array{0: ?string, 1: bool} the person requests run for now and whether by a bound key (to restore it) */
	public static function currentPerson(): array {
		return [self::$person, self::$bound];
	}

	/** Where personal sign-ins come from (PersonalHomes, set at the app's boot). */
	public static function personalCredentials(?PersonalCredentials $personal): void {
		self::$personal = $personal;
	}

	/** @return list<array{engine: string, model: string, fallback: list<string>}> the further bots' choices (for monitoring) */
	public function botChoices(): array {
		$bots = json_decode($this->appConfig->getValueString(self::APP, 'bots', '{}'), true);
		$out = [];
		foreach (is_array($bots) ? $bots : [] as $bot) {
			if (is_array($bot) && is_string($bot['engine'] ?? null)) {
				$out[] = ['engine' => $bot['engine'], 'model' => (string)($bot['model'] ?? ''), 'fallback' => array_values(array_map('strval', (array)($bot['fallback'] ?? [])))];
			}
		}
		return $out;
	}

	/** The name of the engine questions go to. */
	public function chosen(): string {
		if (self::$steered !== null) {
			return self::$steered['engine'];
		}
		// None until the administrator chooses one: the bot then says it is not set up.
		return $this->appConfig->getValueString(self::APP, 'ai_engine', '');
	}

	/** @return list<string> the engines that answer, in order, when the chosen one cannot (ai_fallback) */
	public function fallback(): array {
		if (self::$steered !== null) {
			return array_values(array_filter(self::$steered['fallback'], fn ($n) => in_array($n, self::NAMES, true)));
		}
		$chain = json_decode($this->appConfig->getValueString(self::APP, 'ai_fallback', '[]'), true);
		return array_values(array_filter(is_array($chain) ? $chain : [], fn ($n) => is_string($n) && in_array($n, self::NAMES, true)));
	}

	/** An app setting of the layer's (stored as text, as the settings page stores them). */
	public function setting(string $key, string $default): string {
		// An emptied field on the settings page means the default too.
		$value = $this->appConfig->getValueString(self::APP, $key, $default);
		return $value !== '' ? $value : $default;
	}

	/** @return array{engine?: string, model?: string, prompt?: string} the administrator's choice for a scenario (ai_scenarios) */
	public function scenario(string $name): array {
		$all = json_decode($this->appConfig->getValueString(self::APP, 'ai_scenarios', '{}'), true);
		$choice = is_array($all[$name] ?? null) ? $all[$name] : [];
		// Another bot answers with its own engine: a scenario keeps only its extra instruction.
		return self::$steered !== null ? array_intersect_key($choice, ['prompt' => true]) : $choice;
	}

	/**
	 * The engine by name, or the chosen one followed by the fallback chain; with another
	 * model where a scenario asks for one.
	 */
	public function get(?string $name = null, ?string $model = null): Engine {
		if ($this->fixed !== null) {
			return $this->fixed;
		}
		if ($name !== null) {
			return $this->one($name, $model);
		}
		if (($model === null || $model === '') && self::$steered !== null && self::$steered['model'] !== '') {
			$model = self::$steered['model'];
		}
		$chain = array_values(array_unique([$this->chosen(), ...$this->fallback()]));
		if (count($chain) === 1) {
			return $this->one($chain[0], $model);
		}
		$engines = [];
		foreach ($chain as $i => $member) {
			// The model of a scenario's choice is the first engine's; the others keep theirs.
			$engines[$member] = $this->one($member, $i === 0 ? $model : null);
		}
		return new Engine\Fallback($engines);
	}

	/** Every question goes to this engine (tests, and `occ talk_ai:ask --engine`). */
	public function fix(Engine $engine): void {
		$this->fixed = $engine;
	}

	/** The engine itself, without the watch around it (what only its own class offers: a CLI's flags). */
	public static function bare(Engine $engine): Engine {
		return $engine instanceof Engine\Watched ? $engine->inner() : $engine;
	}

	private function one(string $name, ?string $model): Engine {
		$key = $name . "\n" . (string)$model;
		if (self::$person === null && isset($this->built[$key])) {
			return $this->built[$key];
		}
		$this->own = false;
		$engine = $this->build($name, $model);
		// A person's own sign-in is not the engine's: its state (a sign-in that ran out) stays out of
		// the engine's monitoring, which is about the shared one.
		$engine = $this->watch !== null && !$this->own ? new Engine\Watched($name, $engine, $this->watch) : $engine;
		// For a person the choice is made anew each time (a sign-in made or removed meanwhile, in a
		// worker that runs for hours); the shared engines are built once.
		if (self::$person === null) {
			$this->built[$key] = $engine;
		}
		return $engine;
	}

	private function build(string $name, ?string $model): Engine {
		// An unknown name is the match's default; its settings are none.
		$settings = ($this->config ??= Server::get(Config::class))->engine($name);
		if ($model !== null && $model !== '') {
			$settings['model'] = $model;
		}
		if (self::$person !== null && self::$personal !== null) {
			$own = self::$personal->settings($name, self::$person);
			if ($own !== null) {
				$settings = array_replace($settings, $own);
				$this->own = true;
			} elseif (!self::$personal->shared($name, self::$person, self::$bound)) {
				return new Missing(Errors::SIGN_IN_FIRST, $name);
			}
		}
		return match ($name) {
			'anthropic', 'gemini', 'openai' => $this->overHttp(self::HTTP[$name], $settings),
			'claude-cli' => new Engine\ClaudeCli($settings),
			'antigravity-cli' => new Engine\AntigravityCli($settings),
			'vibe-cli' => new Engine\VibeCli($settings),
			'codex-cli' => new Engine\CodexCli($settings),
			'taskprocessing' => new Engine\TaskProcessing($this->taskProcessing ??= Server::get(\OCP\TaskProcessing\IManager::class), $settings),
			default => new Missing(Errors::NOT_READY, $name),
		};
	}

	/** @param class-string<Engine> $class */
	private function overHttp(string $class, array $settings): Engine {
		return new $class($this->http ??= Server::get(Http::class), $settings);
	}
}
