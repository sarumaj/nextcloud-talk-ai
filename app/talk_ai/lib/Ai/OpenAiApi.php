<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

use OCA\TalkAi\Service\Bots;
use OCP\IAppConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The OpenAI-compatible API (docs/admin.md, "OpenAI-compatible API"): other apps send chat
 * completions with a key of ApiKeys and get the answer of one of the app's bots or engines,
 * whichever provider is behind it. The models:
 *
 *     talk-ai         the bot: the chosen engine and its fallback chain
 *     bot/<id>        a further bot: its engine, model and fallback
 *     engine/<name>   one engine alone (anthropic, claude-cli, …), without a fallback
 *
 * A request is one question without tools: the messages (text, and images where the engine
 * takes them), the client's system messages as the system prompt, nothing of the bot's own
 * prompt or tools. A JSON answer (response_format) goes to the engine as Request::$answerSchema
 * (natively where it has structured output, else asked for in the prompt), is checked against
 * the schema and asked for once more when it does not fit (Loop). The controller turns the
 * results and ApiErrors into HTTP.
 */
class OpenAiApi {
	/** The app config switch ("yes"); off: the routes answer 404. */
	public const ENABLED = 'openai_api';
	public const MAIN = 'talk-ai';
	/** The longest a request's slot holds when its worker dies without releasing it (seconds). */
	public const LEASE = 3600;
	/** How long a request waits for a place among the server's questions at once (seconds). */
	public const WAIT = 20;
	private const MAX_TOKENS = 128000;

	public function __construct(
		private Engines $engines,
		private Config $config,
		private Bots $bots,
		private IAppConfig $appConfig,
		private ?Limits $limits = null,
		private ?Counters $counters = null,
		private ?ApiUsage $usage = null,
		private ?LoggerInterface $logger = null,
		private ?IUserManager $users = null,
	) {
	}

	public function enabled(): bool {
		return $this->appConfig->getValueString(Engines::APP, self::ENABLED, 'no') === 'yes';
	}

	/** Whether the bot's emergency stop for everyone is on (occ talk_ai:stop all): the API answers 503 meanwhile. */
	public function stopped(): bool {
		return $this->appConfig->getValueString(Engines::APP, 'bot_enabled', 'yes') === 'no';
	}

	/** @return list<string> the model ids there are now */
	public function models(): array {
		$out = [];
		// The administrator's choice itself: Engines::chosen() would give a steered bot's.
		if ($this->appConfig->getValueString(Engines::APP, 'ai_engine', '') !== '') {
			$out[] = self::MAIN;
		}
		foreach (array_keys($this->bots->all()) as $id) {
			$out[] = 'bot/' . $id;
		}
		foreach (Engines::NAMES as $name) {
			if ($this->engineExists($name)) {
				$out[] = 'engine/' . $name;
			}
		}
		return $out;
	}

	/** GET /v1/models: the models the key may use. */
	public function listFor(array $key): array {
		$data = [];
		foreach ($this->models() as $id) {
			if ($this->may($key, $id)) {
				$data[] = ['id' => $id, 'object' => 'model', 'created' => 0, 'owned_by' => 'talk_ai'];
			}
		}
		return ['object' => 'list', 'data' => $data];
	}

	/**
	 * A request body checked and turned into what run() needs.
	 *
	 * @return array{model: string, request: Request, stream: bool, usage: bool, schema: ?array, streaming: bool, engine: string}
	 * @throws ApiError
	 */
	public function prepare(array $key, mixed $body): array {
		if (!is_array($body) || ($body !== [] && array_is_list($body))) {
			throw ApiError::bad('The body must be a JSON object.');
		}
		$model = $body['model'] ?? null;
		if (!is_string($model) || $model === '' || strlen($model) > 100) {
			throw ApiError::bad('model is required (an id of GET /v1/models).', 'missing_model', 'model');
		}
		if (!$this->exists($model)) {
			throw new ApiError(404, 'The model does not exist.', 'invalid_request_error', 'model_not_found', 0, 'model');
		}
		if (!$this->may($key, $model)) {
			throw new ApiError(403, 'This key may not use the model ' . $model . '.', 'permission_error', 'model_not_allowed', 0, 'model');
		}
		$user = (string)($key['user'] ?? '');
		if (!empty($body['tools']) || !empty($body['functions']) || !in_array($body['tool_choice'] ?? 'none', ['none', null], true)) {
			throw ApiError::bad('Tool calling is not supported by this server.', 'tools_not_supported', 'tools');
		}
		if (isset($body['n']) && $body['n'] !== 1) {
			throw ApiError::bad('Only n = 1 is supported.', 'unsupported_parameter', 'n');
		}
		if (isset($body['stream']) && !is_bool($body['stream'])) {
			throw ApiError::bad('stream must be a boolean.', 'invalid_type', 'stream');
		}
		$temperature = $body['temperature'] ?? null;
		if ($temperature !== null && (!(is_int($temperature) || is_float($temperature)) || $temperature < 0 || $temperature > 2)) {
			throw ApiError::bad('temperature must be a number from 0 to 2.', 'invalid_value', 'temperature');
		}
		$maxTokens = $body['max_completion_tokens'] ?? $body['max_tokens'] ?? null;
		if ($maxTokens !== null && (!is_int($maxTokens) || $maxTokens < 1)) {
			throw ApiError::bad('max_tokens must be a positive integer.', 'invalid_value', 'max_tokens');
		}
		$schema = self::schema($body['response_format'] ?? null);
		$status = $this->withModel($model, $user, fn (Engine $engine) => $engine->status())
			->capped((int)$this->engines->setting('ai_max_images', '0'));
		if (!$status->ready && $status->reason === Errors::SIGN_IN_FIRST) {
			throw self::engineError(Errors::SIGN_IN_FIRST);
		}
		if (!$status->ready) {
			// The error word only: a provider's own message stays on the server.
			$reason = $status->reason === '' || str_starts_with($status->reason, 'provider:') ? Errors::NOT_READY : $status->reason;
			throw new ApiError(503, 'The model ' . $model . ' is not ready (' . $reason . ').', 'server_error', 'engine_unavailable', 60);
		}
		[$system, $messages] = self::messages($body['messages'] ?? null, $status);
		$stream = $body['stream'] ?? false;
		if (isset($body['stream_options']) && (!is_array($body['stream_options']) || !is_bool($body['stream_options']['include_usage'] ?? false))) {
			throw ApiError::bad('stream_options.include_usage must be a boolean.', 'invalid_type', 'stream_options');
		}
		return [
			'model' => $model,
			'request' => new Request(
				system: $system,
				messages: $messages,
				answerSchema: $schema,
				maxOutputTokens: $maxTokens !== null ? min(self::MAX_TOKENS, $maxTokens) : 8192,
				temperature: $temperature !== null ? (float)$temperature : null,
			),
			'stream' => $stream,
			'usage' => $stream && (bool)($body['stream_options']['include_usage'] ?? false),
			'schema' => $schema,
			// Text as it comes only without a JSON answer: a repaired answer would come twice.
			'streaming' => $stream && $schema === null && $status->streaming,
			'engine' => $status->engine,
		];
	}

	/**
	 * A slot within the key's limits and the server's questions at once.
	 *
	 * @return int the slot, for release()
	 * @throws ApiError
	 */
	public function acquire(array $key): int {
		if ($this->limits === null) {
			return 0;
		}
		$slot = $this->limits->acquireKey('api:' . $key['id'], (int)$key['rate'], (int)$key['daily'], (int)$key['concurrent'], self::WAIT, self::LEASE);
		if (isset($slot['id'])) {
			return $slot['id'];
		}
		$retry = (int)($slot['retry'] ?? 60);
		throw match ($slot['error'] ?? '') {
			Errors::RATE_LIMITED => new ApiError(429, 'This key\'s requests per minute are used up.', 'rate_limit_error', 'rate_limit_exceeded', $retry),
			'daily-limit' => new ApiError(429, 'This key\'s requests per day are used up.', 'rate_limit_error', 'daily_limit_exceeded', $retry),
			'concurrent' => new ApiError(429, 'This key has as many requests running as it may.', 'rate_limit_error', 'concurrency_limit_exceeded', $retry),
			default => new ApiError(503, 'The server is busy; try again shortly.', 'server_error', 'server_busy', $retry),
		};
	}

	public function release(int $slot): void {
		if ($slot > 0) {
			$this->limits?->release($slot);
		}
	}

	/**
	 * Asks the model and waits for its answer.
	 *
	 * @param ?callable(string): void $onDelta the answer's text as it comes (prepared 'streaming' only)
	 * @param ?callable(): void $tick called while the engine waits (keep-alive)
	 * @param int $slot the request's slot (acquire()), renewed while the engine works
	 * @return array{content: string, usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
	 * @throws ApiError
	 */
	public function run(array $key, array $prepared, ?callable $onDelta = null, ?callable $tick = null, int $slot = 0): array {
		$started = microtime(true);
		$renewed = $started;
		$waiting = function () use ($tick, $slot, &$renewed): void {
			// A slot whose worker died runs out after its lease; one that works on is renewed.
			if ($slot > 0 && microtime(true) - $renewed > 60) {
				$this->limits?->renew($slot);
				$renewed = microtime(true);
			}
			if ($tick !== null) {
				$tick();
			}
		};
		/** @var Request $request */
		$request = $prepared['request'];
		if ($onDelta !== null && $prepared['streaming']) {
			$request = new Request($request->system, $request->messages, [], false, $request->answerSchema, false, $request->maxOutputTokens,
				$onDelta, true, null, $request->temperature);
		}
		$user = (string)($key['user'] ?? '');
		$work = fn () => $this->withModel($prepared['model'], $user, fn (Engine $engine) => (new Loop($engine))->run($user, $request, [],
			// Not again on a busy provider: text already streamed would come twice; the client may ask again.
			['maxTools' => 0, 'retries' => 0]));
		try {
			$result = Waiting::during($waiting, $work);
		} catch (ApiError $e) {
			throw $e;
		} catch (\Throwable $e) {
			$result = ['state' => 'error', 'error' => Errors::provider($e->getMessage()), 'usage' => new Usage(), 'text' => '', 'answer' => null];
		}
		$ok = $result['state'] === 'done';
		/** @var Usage $used */
		$used = $result['usage'];
		try {
			$this->counters?->add($prepared['engine'], $ok, $used->toArray());
			$this->usage?->add((string)$key['name'], $prepared['model'], $ok, microtime(true) - $started);
		} catch (\Throwable) {
			// The statistics never cost a client its answer.
		}
		if (!$ok) {
			// The error word and who asked; never the messages, the key or a provider's own words (which may
			// repeat the question: the engine's last error is on the administration page and in the metrics).
			$error = (string)$result['error'];
			$this->logger?->warning('AI bot: the OpenAI-compatible API failed', ['app' => Engines::APP, 'key' => $key['name'],
				'model' => $prepared['model'], 'error' => str_starts_with($error, 'provider:') ? 'provider' : $error]);
			throw self::engineError($error);
		}
		$content = $prepared['schema'] !== null ? self::json($result['answer'], $prepared['schema']) : (string)$result['text'];
		// Estimated numbers (a provider that reports none) are not given as the provider's.
		[$in, $out] = $used->reported ? [$used->in, $used->out] : [0, 0];
		return ['content' => $content, 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out, 'total_tokens' => $in + $out]];
	}

	/** The non-streamed answer. */
	public static function completion(string $id, string $model, array $answer): array {
		return ['id' => $id, 'object' => 'chat.completion', 'created' => time(), 'model' => $model,
			'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer['content']], 'finish_reason' => 'stop']],
			'usage' => $answer['usage']];
	}

	/** One server-sent event of a streamed answer: a chunk, or [DONE]. */
	public static function event(array|string $data): string {
		return 'data: ' . (is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n\n";
	}

	/** A chunk of a streamed answer: the delta, or (null) the end with its finish reason. */
	public static function chunk(string $id, string $model, ?array $delta, ?array $usage = null): array {
		$choices = $usage !== null ? [] : [['index' => 0, 'delta' => $delta ?? (object)[], 'finish_reason' => $delta === null ? 'stop' : null]];
		return ['id' => $id, 'object' => 'chat.completion.chunk', 'created' => time(), 'model' => $model, 'choices' => $choices]
			+ ($usage !== null ? ['usage' => $usage] : []);
	}

	/** An engine's error word as the client's error: the word itself only where it says nothing of the server. */
	public static function engineError(string $error): ApiError {
		return match (true) {
			$error === Errors::RATE_LIMITED => new ApiError(429, 'The engine\'s provider is rate-limited; try again later.', 'rate_limit_error', 'engine_rate_limited', 60),
			$error === Errors::BUSY => new ApiError(503, 'The engine is busy; try again shortly.', 'server_error', 'engine_busy', 30),
			$error === Errors::TIMEOUT => new ApiError(504, 'The engine took too long.', 'server_error', 'engine_timeout'),
			$error === Errors::SIGN_IN_FIRST => new ApiError(503, 'The key\'s person has not signed in to this engine with their own account '
				. '(Nextcloud: Personal settings → AI in Talk).', 'server_error', 'personal_sign_in_required'),
			in_array($error, [Errors::NOT_READY, Errors::NO_KEY, Errors::NO_CLI, Errors::NO_MODEL], true)
				=> new ApiError(503, 'The engine is not ready (' . $error . ').', 'server_error', 'engine_unavailable', 60),
			$error === Errors::BAD_ANSWER => new ApiError(502, 'The model\'s answer did not fit the JSON schema, also when asked again.', 'server_error', 'invalid_model_output'),
			$error === Errors::EMPTY => ApiError::bad('The request has nothing to answer.', 'empty_request', 'messages'),
			default => new ApiError(502, 'The engine failed (see the server\'s log).', 'server_error', 'engine_error'),
		};
	}

	/** The schema the answer must fit: null for text. */
	public static function schema(mixed $format): ?array {
		if ($format === null) {
			return null;
		}
		$type = is_array($format) ? ($format['type'] ?? null) : null;
		return match ($type) {
			'text' => null,
			'json_object' => ['type' => 'object'],
			'json_schema' => is_array($format['json_schema']['schema'] ?? null) && $format['json_schema']['schema'] !== []
				? $format['json_schema']['schema']
				: throw ApiError::bad('response_format.json_schema.schema must be a JSON schema object.', 'invalid_value', 'response_format'),
			default => throw ApiError::bad('response_format.type must be text, json_object or json_schema.', 'invalid_value', 'response_format'),
		};
	}

	/**
	 * OpenAI's messages as the system prompt and Request messages, the question last.
	 *
	 * @return array{0: string, 1: list<array{role: string, parts: list<array>}>}
	 * @throws ApiError
	 */
	public static function messages(mixed $messages, Status $status): array {
		if (!is_array($messages) || $messages === [] || !array_is_list($messages)) {
			throw ApiError::bad('messages must be a non-empty array.', 'invalid_value', 'messages');
		}
		$system = [];
		/** @var list<array{role: string, parts: list<array>}> $out */
		$out = [];
		$images = 0;
		foreach ($messages as $i => $message) {
			$at = 'messages[' . $i . ']';
			$role = is_array($message) ? ($message['role'] ?? null) : null;
			if ($role === 'tool' || $role === 'function' || !empty($message['tool_calls']) || !empty($message['function_call'])) {
				throw ApiError::bad('Tool calling is not supported by this server.', 'tools_not_supported', $at);
			}
			if (!in_array($role, ['system', 'developer', 'user', 'assistant'], true)) {
				throw ApiError::bad($at . '.role must be system, developer, user or assistant.', 'invalid_value', $at . '.role');
			}
			$parts = self::parts($message['content'] ?? null, $at, $role === 'user');
			if ($role === 'system' || $role === 'developer') {
				$system[] = Request::textOf(['parts' => $parts]);
				continue;
			}
			$images += count(Request::parts(['parts' => $parts], 'image'));
			if ($parts === []) {
				continue;
			}
			// One message per turn: some providers refuse two of the same role in a row.
			$last = count($out) - 1;
			if ($last >= 0 && $out[$last]['role'] === $role) {
				$out[$last] = ['role' => $role, 'parts' => array_merge($out[$last]['parts'], $parts)];
			} else {
				$out[] = ['role' => $role, 'parts' => $parts];
			}
		}
		if ($images > 0 && !$status->images) {
			throw ApiError::bad('This model takes no images.', 'images_not_supported', 'messages');
		}
		if ($images > max(1, $status->maxImages)) {
			throw ApiError::bad('This model takes at most ' . $status->maxImages . ' images.', 'too_many_images', 'messages');
		}
		if ($out === [] || end($out)['role'] !== 'user') {
			throw ApiError::bad('The last message must be the user\'s.', 'invalid_value', 'messages');
		}
		return [trim(implode("\n\n", array_filter($system, fn (string $s) => trim($s) !== ''))), $out];
	}

	/**
	 * @return list<array> a message's content as Request parts
	 * @throws ApiError
	 */
	private static function parts(mixed $content, string $at, bool $images): array {
		if ($content === null || $content === '') {
			return [];
		}
		if (is_string($content)) {
			return [Request::text($content)];
		}
		if (!is_array($content) || !array_is_list($content)) {
			throw ApiError::bad($at . '.content must be a string or an array of parts.', 'invalid_value', $at . '.content');
		}
		$parts = [];
		foreach ($content as $j => $part) {
			$type = is_array($part) ? ($part['type'] ?? null) : null;
			if ($type === 'text' && is_string($part['text'] ?? null)) {
				$parts[] = Request::text($part['text']);
			} elseif ($type === 'image_url' && $images) {
				$parts[] = self::image($part['image_url'] ?? null, $at . '.content[' . $j . ']');
			} else {
				throw ApiError::bad($at . '.content[' . $j . ']: only text parts' . ($images ? ' and images' : '') . ' are supported.', 'unsupported_content',
					$at . '.content[' . $j . ']');
			}
		}
		return $parts;
	}

	/** An image part from a data: URL; the server fetches no address a client names. */
	private static function image(mixed $image, string $at): array {
		$url = is_array($image) ? ($image['url'] ?? null) : $image;
		if (!is_string($url) || preg_match('#^data:(image/(?:png|jpeg|gif|webp));base64,([A-Za-z0-9+/=\s]+)$#', $url, $m) !== 1) {
			throw ApiError::bad($at . ': images must be data: URLs (PNG, JPEG, GIF or WebP, base64); the server fetches no URLs.', 'invalid_image', $at);
		}
		$data = (string)preg_replace('/\s+/', '', $m[2]);
		if (intdiv(strlen($data) * 3, 4) > Hub::MAX_IMAGE_BYTES || base64_decode($data, true) === false) {
			throw ApiError::bad($at . ': the image is larger than ' . (Hub::MAX_IMAGE_BYTES >> 20) . ' MB or not base64.', 'invalid_image', $at);
		}
		return Request::image($m[1], $data);
	}

	/** The structured answer as the message's content: JSON, an empty object as {}. */
	private static function json(mixed $answer, array $schema): string {
		if ($answer === [] && (($schema['type'] ?? null) === 'object' || isset($schema['properties']))) {
			return '{}';
		}
		return (string)json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
	}

	/**
	 * Whether the key may use the model: its list names it, its person exists and may sign in,
	 * and a further bot limited to people answers that person (a subscription is one person's).
	 */
	private function may(array $key, string $model): bool {
		if (!ApiKeys::allows($key, $model)) {
			return false;
		}
		$user = (string)($key['user'] ?? '');
		if ($user === '') {
			return true;
		}
		if ($this->users !== null && $this->users->get($user)?->isEnabled() !== true) {
			return false;
		}
		return !str_starts_with($model, 'bot/') || $this->bots->mayUse(substr($model, 4), $user);
	}

	private function exists(string $model): bool {
		return in_array($model, $this->models(), true);
	}

	private function engineExists(string $name): bool {
		if ($this->config->engine($name) !== []) {
			return true;
		}
		try {
			return $this->engines->get($name)->status()->ready;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * What $work gives with the model's engine, as the key's person where it has one.
	 *
	 * @template T
	 * @param callable(Engine): T $work
	 * @return T
	 */
	private function withModel(string $model, string $user, callable $work): mixed {
		$previous = Bots::current();
		$person = Engines::currentPerson();
		Engines::person($user !== '' ? $user : null, true);
		try {
			if (str_starts_with($model, 'bot/')) {
				$this->bots->use(substr($model, 4));
				return $work($this->engines->get());
			}
			$this->bots->use('');
			return $work(str_starts_with($model, 'engine/') ? $this->engines->get(substr($model, 7)) : $this->engines->get());
		} finally {
			$this->bots->use($previous);
			Engines::person(...$person);
		}
	}
}
