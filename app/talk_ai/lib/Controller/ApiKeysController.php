<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Controller;

use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\OpenAiApi;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserManager;

/**
 * The OpenAI-compatible API's keys on the administration page, as `occ talk_ai:api-key` has
 * them: list, create (the key is in the answer once), change models and limits, revoke; and
 * the API's switch. Administrators only (the framework's default, as SettingsController).
 */
class ApiKeysController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private ApiKeys $keys,
		private OpenAiApi $api,
		private IAppConfig $appConfig,
		private IUserManager $users,
	) {
		parent::__construct($appName, $request);
	}

	/** The switch, whether the emergency stop holds it, the models there are and every key (no hashes). */
	public function index(): DataResponse {
		return new DataResponse([
			'enabled' => $this->api->enabled(),
			'stopped' => $this->api->stopped(),
			'models' => $this->api->models(),
			'keys' => $this->keys->all(),
		]);
	}

	public function enable(bool $enabled = false): DataResponse {
		$this->appConfig->setValueString(Engines::APP, OpenAiApi::ENABLED, $enabled ? 'yes' : 'no');
		return $this->index();
	}

	/** A new key: the key itself is in this answer alone. */
	public function create(string $name = '', mixed $models = [], mixed $rate = 10, mixed $daily = 500, mixed $concurrent = 2, string $user = ''): DataResponse {
		$errors = [];
		$limits = $this->limits($rate, $daily, $concurrent, $errors);
		$user = trim($user);
		if ($user !== '' && !$this->users->userExists($user)) {
			$errors['user'] = 'no such user';
		}
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_BAD_REQUEST);
		}
		try {
			[$key, $record] = $this->keys->create(trim($name), self::models($models), $limits[0], $limits[1], $limits[2], $user);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['errors' => [str_contains($e->getMessage(), 'model') ? 'models' : (str_contains($e->getMessage(), 'limit') ? 'rate' : 'name') => $e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
		unset($record['hash']);
		return new DataResponse(['key' => $key, 'record' => $record, 'keys' => $this->keys->all()]);
	}

	/** Models and all three limits, each required: a limit left out would otherwise mean none. */
	public function update(string $id, mixed $models = null, mixed $rate = null, mixed $daily = null, mixed $concurrent = null): DataResponse {
		$errors = [];
		$limits = $this->limits($rate, $daily, $concurrent, $errors);
		if ($errors !== []) {
			return new DataResponse(['errors' => $errors], Http::STATUS_BAD_REQUEST);
		}
		try {
			$record = $this->keys->update($id, self::models($models), $limits[0], $limits[1], $limits[2]);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['errors' => [str_contains($e->getMessage(), 'model') ? 'models' : 'rate' => $e->getMessage()]], Http::STATUS_BAD_REQUEST);
		}
		if ($record === null) {
			return new DataResponse(['errors' => ['id' => 'no such key']], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['record' => $record, 'keys' => $this->keys->all()]);
	}

	public function revoke(string $id): DataResponse {
		// By id alone: a name could be another key's id.
		if (preg_match('/^[a-f0-9]{12}$/', $id) !== 1 || !$this->keys->revoke($id)) {
			return new DataResponse(['errors' => ['id' => 'no such key']], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['keys' => $this->keys->all()]);
	}

	/**
	 * The models as a list, from a list of texts or a comma-separated text.
	 *
	 * @return list<string>
	 * @throws \InvalidArgumentException for anything else (ApiKeys says what is a model)
	 */
	private static function models(mixed $models): array {
		$list = is_array($models) ? $models : explode(',', is_string($models) ? $models : '');
		foreach ($list as $model) {
			if (!is_string($model)) {
				throw new \InvalidArgumentException('the models are a list of model ids');
			}
		}
		return array_values(array_filter(array_map('trim', $list), 'strlen'));
	}

	/**
	 * The three limits as whole numbers; what is not one goes into $errors.
	 *
	 * @param array<string, string> $errors
	 * @return array{int, int, int}
	 */
	private function limits(mixed $rate, mixed $daily, mixed $concurrent, array &$errors): array {
		$out = [];
		foreach (['rate' => $rate, 'daily' => $daily, 'concurrent' => $concurrent] as $field => $value) {
			$text = is_int($value) ? (string)$value : (is_string($value) ? trim($value) : '');
			if (preg_match('/^\d{1,9}$/', $text) !== 1) {
				$errors[$field] = 'a whole number, 0 for no limit';
			}
			$out[] = (int)$text;
		}
		return [$out[0], $out[1], $out[2]];
	}
}
