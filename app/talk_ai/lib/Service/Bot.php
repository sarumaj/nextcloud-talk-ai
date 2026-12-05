<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Service;

use OCA\TalkAi\Ai\Hub;
use OCA\TalkAi\Ai\Status;
use OCA\TalkAi\AppInfo\Application;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;
use OCP\Server;

/**
 * The bot in Talk and its name. The app setting "name" fixes the name; without
 * it the bot is named after the AI that answers (the engine's provider and model:
 * Claude, Gemini, ChatGPT, …), and renamed when that changes. Talk renames
 * a bot when it is installed again with the same address and secret. A further bot
 * (Bots) has the name it was given; name() is the current bot's.
 */
class Bot {
	/** Talk's bot features: events in-process (4: BotInvokeEvent, with its reactions and answers) and reactions (8). */
	private const FEATURES = 4 | 8;
	private const DESCRIPTION = 'Answers with AI: reads the files shared here, writes documents, slides, spreadsheets and flash cards, does maths and searches the web.';

	/** Names by provider, and for OpenAI-compatible servers by the model's family. */
	private const PROVIDERS = ['claude' => 'Claude', 'anthropic' => 'Claude', 'gemini' => 'Gemini', 'google' => 'Gemini'];
	private const MODELS = ['gpt' => 'ChatGPT', 'o1' => 'ChatGPT', 'o3' => 'ChatGPT', 'o4' => 'ChatGPT', 'claude' => 'Claude', 'gemini' => 'Gemini',
		'gemma' => 'Gemma', 'llama' => 'Llama', 'mistral' => 'Mistral', 'mixtral' => 'Mistral', 'qwen' => 'Qwen', 'deepseek' => 'DeepSeek', 'phi' => 'Phi'];

	public function __construct(
		private IEventDispatcher $dispatcher,
		private IAppConfig $appConfig,
		private ISecureRandom $random,
		private Hub $hub,
		private Bots $bots,
	) {
	}

	/** The name the current bot has in Talk now. */
	public function name(): string {
		return $this->nameOf(Bots::current());
	}

	/** The name a bot has in Talk now ('' for the bot). */
	public function nameOf(string $id): string {
		$further = $id !== '' ? $this->bots->get($id) : null;
		if ($further !== null) {
			return trim((string)$further['name']);
		}
		return $this->appConfig->getValueString(Application::APP_ID, 'installed_name', '')
			?: $this->wanted();
	}

	/** The name the bot should have: the setting, else after the AI that answers. */
	public function wanted(?Status $status = null): string {
		$fixed = trim($this->appConfig->getValueString(Application::APP_ID, 'name', ''));
		if ($fixed !== '') {
			return $fixed;
		}
		$status ??= $this->hub->status();
		return self::nameFor($status->provider, $status->model);
	}

	public static function nameFor(string $provider, string $model): string {
		if (isset(self::PROVIDERS[$provider])) {
			return self::PROVIDERS[$provider];
		}
		$family = strtolower(preg_replace('#^.*/#', '', $model) ?? $model);
		foreach (self::MODELS as $prefix => $name) {
			if (str_starts_with($family, $prefix)) {
				return $name;
			}
		}
		return Application::DEFAULT_NAME;
	}

	/** Installs the bot and the further bots in Talk, or renames them; false without Talk. */
	public function install(?Status $status = null): bool {
		$class = 'OCA\Talk\Events\BotInstallEvent';
		if (!class_exists($class)) {
			return false;
		}
		$name = $this->wanted($status);
		$this->dispatcher->dispatchTyped(new $class($name, $this->secret(''), Application::BOT_URL, self::DESCRIPTION, self::FEATURES));
		$this->appConfig->setValueString(Application::APP_ID, 'installed_name', $name);
		$this->ensureFeatures(Application::BOT_URL);
		foreach (array_keys($this->bots->all()) as $id) {
			$this->installFurther($id);
		}
		return true;
	}

	/** Installs a further bot in Talk, or renames it (its name and engine in Bots); false without Talk. */
	public function installFurther(string $id): bool {
		$class = 'OCA\Talk\Events\BotInstallEvent';
		if (!class_exists($class)) {
			return false;
		}
		$bot = $this->bots->get($id);
		if ($bot === null) {
			return false;
		}
		$this->dispatcher->dispatchTyped(new $class(trim((string)$bot['name']), $this->secret($id), Bots::url($id), self::DESCRIPTION, self::FEATURES));
		$this->ensureFeatures(Bots::url($id));
		return true;
	}

	/** Removes a further bot from Talk (from every conversation); false without Talk. */
	public function uninstallFurther(string $id): bool {
		$class = 'OCA\Talk\Events\BotUninstallEvent';
		if (!class_exists($class)) {
			return false;
		}
		$secret = $this->appConfig->getValueString(Application::APP_ID, 'secret_bot_' . $id, '', lazy: true);
		if ($secret === '') {
			return false;
		}
		$this->dispatcher->dispatchTyped(new $class($secret, Bots::url($id)));
		$this->appConfig->deleteKey(Application::APP_ID, 'secret_bot_' . $id);
		return true;
	}

	/** A bot's secret in Talk, made the first time: the bot's 'secret' (also the hand-offs' key), a further bot's its own. */
	private function secret(string $id): string {
		$key = $id === '' ? 'secret' : 'secret_bot_' . $id;
		$secret = $this->appConfig->getValueString(Application::APP_ID, $key, '', lazy: true);
		if ($secret === '') {
			$secret = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
			$this->appConfig->setValueString(Application::APP_ID, $key, $secret, lazy: true, sensitive: true);
		}
		return $secret;
	}

	/**
	 * Talk keeps the features of a bot installed before (it updates only name and
	 * description), so newer features (reactions) are set here, as occ talk:bot:state does.
	 */
	private function ensureFeatures(string $url): void {
		try {
			$mapper = Server::get('OCA\Talk\Model\BotServerMapper');
			$bot = $mapper->findByUrl($url);
			if (($bot->getFeatures() & self::FEATURES) !== self::FEATURES) {
				$bot->setFeatures($bot->getFeatures() | self::FEATURES);
				$mapper->update($bot);
			}
		} catch (\Throwable) {
			// Without Talk, or not installed yet: Talk sets them when it installs the bot.
		}
	}

	/** Renames the bot when the wanted name changed (a new setting, another AI). */
	public function sync(?Status $status = null): void {
		$installed = $this->appConfig->getValueString(Application::APP_ID, 'installed_name', '');
		if ($installed !== '' && $installed !== $this->wanted($status)) {
			$this->install($status);
		}
	}
}
