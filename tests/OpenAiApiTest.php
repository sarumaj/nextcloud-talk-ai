<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\ApiError;
use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\Config;
use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\OpenAiApi;
use OCA\TalkAi\Ai\PersonalCredentials;
use OCA\TalkAi\Ai\Request;
use OCA\TalkAi\Ai\Schema;
use OCA\TalkAi\Ai\Status;
use OCA\TalkAi\Ai\Turn;
use OCA\TalkAi\Ai\Usage;
use OCA\TalkAi\Ai\Waiting;
use OCA\TalkAi\Controller\EventStreamResponse;
use OCA\TalkAi\Controller\OpenAiController;
use OCA\TalkAi\Service\Bots;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IConfig;
use OCP\IRequest;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

/** The controller with a body of the test's instead of php://input. */
class TestOpenAiController extends OpenAiController {
	public string $raw = '';

	protected function body(): string {
		return $this->raw;
	}
}

/** A scripted engine that streams its text. */
class StreamingScriptEngine extends ScriptEngine {
	public function status(): Status {
		return new Status(true, '', 'test', 'm1', true, 4, streaming: true, engine: 'script');
	}
}

/** The OpenAI-compatible API: keys, auth, limits, the request's mapping, JSON answers, streaming and errors. */
class OpenAiApiTest extends TestCase {
	use MemoryConfig;

	private MemoryLimits $limits;
	private ScriptEngine $engine;

	protected function setUp(): void {
		$this->values = ['openai_api' => 'yes', 'ai_engine' => 'anthropic', 'ai_concurrent' => '4',
			'bots' => json_encode(['gemini' => ['name' => 'Gemini', 'engine' => 'gemini']])];
		$this->limits = new MemoryLimits($this->memoryConfig());
		$this->limits->pause = function () {
		};
		$this->engine = new ScriptEngine([]);
	}

	protected function tearDown(): void {
		Engines::steer(null);
		Engines::personalCredentials(null);
	}

	private function keys(): ApiKeys {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(fn (int $n) => substr(str_repeat(bin2hex(random_bytes(32)), 2), 0, $n));
		return new ApiKeys($this->memoryConfig(), $config, $random);
	}

	private function api(): OpenAiApi {
		$appConfig = $this->memoryConfig();
		$engines = new Engines($appConfig);
		$engines->fix($this->engine);
		$crypto = $this->createStub(ICrypto::class);
		return new OpenAiApi($engines, new Config($appConfig, $crypto), new Bots($appConfig), $appConfig, $this->limits, new MemoryCounters());
	}

	private function controller(string $authorization, string $body = ''): TestOpenAiController {
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $h) => $h === 'Authorization' ? $authorization : '');
		$controller = new TestOpenAiController('talk_ai', $request, $this->api(), $this->keys(), $this->createStub(\Psr\Log\LoggerInterface::class));
		$controller->raw = $body;
		return $controller;
	}

	private function key(array $models = ['*'], int $rate = 10, int $daily = 100, int $concurrent = 2): array {
		return $this->keys()->create('opengym', $models, $rate, $daily, $concurrent);
	}

	public function testAKeyIsShownOnceKeptAsAnHmacAndFoundOnlyWhole(): void {
		[$key, $record] = $this->key(['engine/anthropic']);
		$this->assertMatchesRegularExpression('/^tai_[a-f0-9]{12}_[A-Za-z0-9]{40}$/', $key);
		$stored = (string)$this->values['api_key_' . $record['id']];
		$this->assertStringNotContainsString(substr($key, 17), $stored);
		$this->assertSame(hash_hmac('sha256', $key, 'instance-secret'), json_decode($stored, true)['hash']);
		$keys = $this->keys();
		$this->assertSame('opengym', $keys->find($key)['name']);
		$this->assertNull($keys->find($key . 'x'));
		$this->assertNull($keys->find(substr($key, 0, -1) . (substr($key, -1) === 'a' ? 'b' : 'a')));
		$this->assertArrayNotHasKey('hash', $keys->all()[0]);
		$this->assertTrue(ApiKeys::allows($record, 'engine/anthropic'));
		$this->assertFalse(ApiKeys::allows($record, 'talk-ai'));
		$this->assertTrue($keys->revoke('opengym'));
		$this->assertNull($keys->find($key));
	}

	public function testNamesLikeAnIdAndNegativeLimitsAreRefused(): void {
		foreach ([['abcdef012345', 1], ['ok', -1]] as [$name, $rate]) {
			try {
				$this->keys()->create($name, ['*'], $rate, 0, 0);
				$this->fail($name);
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testARevokedKeyStaysRevokedWhenARunningRequestTouchesIt(): void {
		[$key, $record] = $this->key();
		$keys = $this->keys();
		$found = $keys->find($key);
		$keys->revoke('opengym');
		$keys->touch($found);
		$this->assertNull($keys->find($key));
		$this->assertSame([], $keys->all());
		$this->assertNotNull($record);
	}

	public function testTheFallbackStopsOnceTextWasStreamed(): void {
		$first = new StreamingScriptEngine([function (Request $r): Turn {
			($r->onDelta)('Half an ans');
			return Turn::failed(Errors::BUSY);
		}]);
		$second = new StreamingScriptEngine([new Turn('Another answer')]);
		$chain = new \OCA\TalkAi\Ai\Engine\Fallback(['a' => $first, 'b' => $second]);
		$turn = $chain->turn(new Request('', [Request::message('user', [Request::text('hi')])], onDelta: function (): void {
		}));
		$this->assertSame(Errors::BUSY, $turn->error);
		$this->assertSame([], $second->requests);
		// Without text streamed the next engine answers, as before.
		$first->turns = [Turn::failed(Errors::BUSY)];
		$this->assertSame('Another answer', $chain->turn(new Request('', [Request::message('user', [Request::text('hi')])]))->text);
	}

	public function testKeyNamesAreCheckedAndUnique(): void {
		$this->key();
		$this->expectException(\InvalidArgumentException::class);
		$this->key();
	}

	public function testAKeyCanBeBoundToAUserWhoMustBeAllowedTheBot(): void {
		[$key] = $this->keys()->create('coach-anna', ['*'], 10, 100, 2, 'anna');
		$this->assertSame('anna', $this->keys()->find($key)['user']);
		$this->values['bots'] = json_encode(['gemini' => ['name' => 'Gemini', 'engine' => 'gemini', 'users' => ['ben']]]);
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'bot/gemini', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertSame(403, $response->getStatus());
	}

	public function testOffIs404AndAWrongKeyIs401AndThrottled(): void {
		[$key] = $this->key();
		$this->values['openai_api'] = 'no';
		$this->assertSame(404, $this->controller('Bearer ' . $key)->models()->getStatus());
		$this->values['openai_api'] = 'yes';
		$wrong = $this->controller('Bearer tai_000000000000_' . str_repeat('a', 40))->models();
		$this->assertSame(401, $wrong->getStatus());
		$this->assertSame('invalid_api_key', $wrong->getData()['error']['code']);
		$this->assertTrue($wrong->isThrottled());
		$this->assertSame(401, $this->controller('')->models()->getStatus());
	}

	public function testTheEmergencyStopIs503ForEveryKeyAndAWrongKeyStays401(): void {
		[$key] = $this->key();
		$this->values['bot_enabled'] = 'no';
		$models = $this->controller('Bearer ' . $key)->models();
		$this->assertSame(503, $models->getStatus());
		$this->assertSame('service_unavailable', $models->getData()['error']['code']);
		$this->assertSame('300', $this->headers($models)['Retry-After'] ?? null);
		$completion = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertSame(503, $completion->getStatus());
		$this->assertSame([], $this->engine->requests, 'no engine is asked while stopped');
		$this->assertSame(401, $this->controller('Bearer tai_000000000000_' . str_repeat('a', 40))->models()->getStatus());
		$this->values['bot_enabled'] = 'yes';
		$this->assertSame(200, $this->controller('Bearer ' . $key)->models()->getStatus());
	}

	public function testTheModelsListShowsOnlyWhatTheKeyMayUse(): void {
		[$all] = $this->key();
		/** @var JSONResponse $response */
		$response = $this->controller('Bearer ' . $all)->models();
		$ids = array_column($response->getData()['data'], 'id');
		$this->assertContains('talk-ai', $ids);
		$this->assertContains('bot/gemini', $ids);
		[$some] = $this->keys()->create('other', ['bot/gemini'], 10, 100, 2);
		$this->assertSame(['bot/gemini'], array_column($this->controller('Bearer ' . $some)->models()->getData()['data'], 'id'));
	}

	public function testUnknownAndForbiddenModels(): void {
		[$key] = $this->key(['bot/gemini']);
		$unknown = $this->controller('Bearer ' . $key, json_encode(['model' => 'gpt-4', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertSame(404, $unknown->getStatus());
		$forbidden = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertSame(403, $forbidden->getStatus());
		$this->assertSame('model_not_allowed', $forbidden->getData()['error']['code']);
	}

	public function testAnAnswerInOpenAisFormWithReportedUsage(): void {
		[$key] = $this->key();
		$this->engine->turns = [new Turn('Hello!', usage: new Usage(12, 3, reported: true))];
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'max_tokens' => 50, 'temperature' => 0.2,
			'messages' => [['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi']]]]]))->completions();
		$this->assertSame(200, $response->getStatus());
		$data = $response->getData();
		$this->assertSame('chat.completion', $data['object']);
		$this->assertSame('talk-ai', $data['model']);
		$this->assertSame(['role' => 'assistant', 'content' => 'Hello!'], $data['choices'][0]['message']);
		$this->assertSame(['prompt_tokens' => 12, 'completion_tokens' => 3, 'total_tokens' => 15], $data['usage']);
		$request = $this->engine->requests[0];
		$this->assertSame('Be brief.', $request->system);
		$this->assertSame(50, $request->maxOutputTokens);
		$this->assertSame(0.2, $request->temperature);
		$this->assertSame([], $request->tools);
	}

	public function testEstimatedUsageIsGivenAsZeros(): void {
		[$key] = $this->key();
		$this->engine->turns = [new Turn('ok')];
		$data = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions()->getData();
		$this->assertSame(0, $data['usage']['total_tokens']);
	}

	public function testMessagesMapToTurnsAndBadOnesAre400(): void {
		$status = new Status(true, '', 'p', 'm', true, 2);
		[$system, $messages] = OpenAiApi::messages([
			['role' => 'developer', 'content' => 'A'], ['role' => 'system', 'content' => 'B'],
			['role' => 'user', 'content' => 'one'], ['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,UE5H']]]],
			['role' => 'assistant', 'content' => 'two'], ['role' => 'user', 'content' => 'three'],
		], $status);
		$this->assertSame("A\n\nB", $system);
		$this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
		$this->assertSame(Request::image('image/png', 'UE5H'), $messages[0]['parts'][1]);

		$bad = [
			'tools' => [['role' => 'tool', 'content' => 'x'], ['role' => 'user', 'content' => 'y']],
			'last' => [['role' => 'user', 'content' => 'x'], ['role' => 'assistant', 'content' => 'y']],
			'remote image' => [['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'http://10.0.0.1/x.png']]]]],
			'audio' => [['role' => 'user', 'content' => [['type' => 'input_audio']]]],
			'empty' => [],
		];
		foreach ($bad as $why => $messages) {
			try {
				OpenAiApi::messages($messages, $status);
				$this->fail($why);
			} catch (ApiError $e) {
				$this->assertSame(400, $e->status, $why);
			}
		}
		try {
			OpenAiApi::messages([['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,UE5H']]]]],
				new Status(true, '', 'p', 'm', false));
			$this->fail('no images');
		} catch (ApiError $e) {
			$this->assertSame('images_not_supported', $e->errorCode);
		}
	}

	public function testToolsAndBadParametersAre400(): void {
		[$key] = $this->key();
		foreach ([
			['tools' => [['type' => 'function', 'function' => ['name' => 'f']]]],
			['n' => 2],
			['temperature' => 3],
			['max_tokens' => 0],
			['response_format' => ['type' => 'xml']],
			['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'x']]],
		] as $extra) {
			$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]] + $extra))->completions();
			$this->assertSame(400, $response->getStatus(), json_encode($extra));
			$this->assertSame('invalid_request_error', $response->getData()['error']['type']);
		}
		$this->assertSame(400, $this->controller('Bearer ' . $key, 'not json')->completions()->getStatus());
	}

	public function testAJsonSchemaAnswerIsCheckedAndRepairedOnce(): void {
		[$key] = $this->key();
		$schema = ['type' => 'object', 'properties' => ['reps' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['reps'], 'additionalProperties' => false];
		// Plain JSON without the answer block, out of bounds, then fitting.
		$this->engine->turns = [new Turn('{"reps": 0}'), new Turn('', answer: ['reps' => 8])];
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'plan']],
			'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'plan', 'schema' => $schema]]]))->completions();
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('{"reps":8}', $response->getData()['choices'][0]['message']['content']);
		$this->assertSame($schema, $this->engine->requests[0]->answerSchema);
		$repair = $this->engine->requests[1]->messages;
		$this->assertStringContainsString('$.reps should be at least 1', Request::textOf(end($repair)));

		$this->engine->turns = [new Turn('nope'), new Turn('still nope')];
		$failed = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'plan']],
			'response_format' => ['type' => 'json_object']]))->completions();
		$this->assertSame(502, $failed->getStatus());
		$this->assertSame('invalid_model_output', $failed->getData()['error']['code']);
	}

	public function testTheFullSchemaCheck(): void {
		$schema = ['$defs' => ['set' => ['type' => 'object', 'properties' => ['kg' => ['type' => 'number', 'maximum' => 500]]]],
			'type' => 'object', 'properties' => ['sets' => ['type' => 'array', 'minItems' => 1, 'items' => ['$ref' => '#/$defs/set']],
				'kind' => ['anyOf' => [['const' => 'push'], ['const' => 'pull']]], 'note' => ['type' => 'string', 'maxLength' => 3]]];
		$this->assertSame('', Schema::check(['sets' => [['kg' => 80]], 'kind' => 'pull', 'note' => 'ok'], $schema, full: true));
		$this->assertSame('$.sets[0].kg should be at most 500', Schema::check(['sets' => [['kg' => 900]]], $schema, full: true));
		$this->assertSame('$.sets should have at least 1 items', Schema::check(['sets' => []], $schema, full: true));
		$this->assertStringStartsWith('$.kind fits none', Schema::check(['sets' => [['kg' => 1]], 'kind' => 'legs'], $schema, full: true));
		$this->assertSame('$.note should have at most 3 characters', Schema::check(['sets' => [['kg' => 1]], 'note' => 'long'], $schema, full: true));
		// A schema that refers to itself without end is refused, not followed forever.
		$loop = ['$defs' => ['a' => ['$ref' => '#/$defs/b'], 'b' => ['$ref' => '#/$defs/a']], '$ref' => '#/$defs/a'];
		$this->assertStringContainsString('nests deeper', Schema::check(['x' => 1], $loop, full: true));
		$this->assertStringContainsString('more than one', Schema::check(5, ['oneOf' => [['type' => 'integer'], ['type' => 'number']]], full: true));
		// The basic check (tools' arguments) stays as it was.
		$this->assertSame('', Schema::check(['sets' => [['kg' => 900]]], $schema));
	}

	public function testTheKeysLimitsAnswer429WithRetryAfter(): void {
		[$key] = $this->key(rate: 1);
		$body = json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]]);
		$this->assertSame(200, $this->controller('Bearer ' . $key, $body)->completions()->getStatus());
		$limited = $this->controller('Bearer ' . $key, $body)->completions();
		$this->assertSame(429, $limited->getStatus());
		$this->assertSame('rate_limit_exceeded', $limited->getData()['error']['code']);
		$this->assertGreaterThan(0, (int)$this->headers($limited)['Retry-After']);

		[$daily] = $this->keys()->create('daily', ['*'], 0, 1, 0);
		$this->assertSame(200, $this->controller('Bearer ' . $daily, $body)->completions()->getStatus());
		$this->assertSame('daily_limit_exceeded', $this->controller('Bearer ' . $daily, $body)->completions()->getData()['error']['code']);
	}

	public function testRequestsAtOncePerKeyAndOnTheServer(): void {
		$record = $this->key(concurrent: 1)[1];
		$api = $this->api();
		$slot = $api->acquire($record);
		try {
			$api->acquire($record);
			$this->fail('a second at once');
		} catch (ApiError $e) {
			$this->assertSame('concurrency_limit_exceeded', $e->errorCode);
		}
		$api->release($slot);
		$api->acquire($record);
		$this->values['ai_concurrent'] = '1';
		$other = $this->keys()->create('other', ['*'], 0, 0, 0)[1];
		try {
			$api->acquire($other);
			$this->fail('the server is full');
		} catch (ApiError $e) {
			$this->assertSame(503, $e->status);
			$this->assertSame('server_busy', $e->errorCode);
		}
	}

	public function testEngineErrorsMapToStatuses(): void {
		$this->assertSame(504, OpenAiApi::engineError(Errors::TIMEOUT)->status);
		$this->assertSame(503, OpenAiApi::engineError(Errors::NO_KEY)->status);
		$this->assertSame(429, OpenAiApi::engineError(Errors::RATE_LIMITED)->status);
		$failed = OpenAiApi::engineError(Errors::provider('stderr of /var/lib/talk-ai/claude: boom'));
		$this->assertSame(502, $failed->status);
		$this->assertStringNotContainsString('/var/lib', $failed->getMessage());

		[$key] = $this->key();
		$this->engine->turns = [Turn::failed(Errors::TIMEOUT)];
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertSame(504, $response->getStatus());
		$this->assertSame(['message', 'type', 'code', 'param'], array_keys($response->getData()['error']));
		// The slot is free again.
		$this->assertSame(0, $this->limits->running());
	}

	public function testAStreamInOpenAisChunksWithUsageAndDone(): void {
		[$key] = $this->key();
		$this->engine = new StreamingScriptEngine([]);
		$this->engine->turns = [function (Request $request): Turn {
			Waiting::tick();
			($request->onDelta)('Hel');
			($request->onDelta)('lo');
			return new Turn('Hello', usage: new Usage(5, 2, reported: true));
		}];
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'stream' => true, 'stream_options' => ['include_usage' => true],
			'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$this->assertInstanceOf(EventStreamResponse::class, $response);
		$this->assertSame('text/event-stream; charset=utf-8', $this->headers($response)['Content-Type']);
		$events = $this->events($response);
		$this->assertSame('[DONE]', array_pop($events));
		$chunks = array_map(fn (string $e) => json_decode($e, true), $events);
		$this->assertSame(['role' => 'assistant', 'content' => ''], $chunks[0]['choices'][0]['delta']);
		$this->assertSame('Hello', implode('', array_map(fn ($c) => $c['choices'][0]['delta']['content'] ?? '', $chunks)));
		$this->assertSame('stop', $chunks[3]['choices'][0]['finish_reason']);
		$this->assertSame([], $chunks[4]['choices']);
		$this->assertSame(7, $chunks[4]['usage']['total_tokens']);
		$this->assertSame('chat.completion.chunk', $chunks[1]['object']);
		$this->assertSame(0, $this->limits->running());
	}

	public function testAStreamedJsonAnswerComesWholeAndAnErrorAsAnEvent(): void {
		[$key] = $this->key();
		$this->engine->turns = [new Turn('', answer: ['ok' => true])];
		$response = $this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'stream' => true, 'response_format' => ['type' => 'json_object'],
			'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions();
		$events = $this->events($response);
		$this->assertSame('{"ok":true}', json_decode($events[1], true)['choices'][0]['delta']['content']);
		$this->assertNull($this->engine->requests[0]->onDelta);

		$this->engine->turns = [Turn::failed(Errors::BUSY)];
		$events = $this->events($this->controller('Bearer ' . $key, json_encode(['model' => 'talk-ai', 'stream' => true,
			'messages' => [['role' => 'user', 'content' => 'hi']]]))->completions());
		$this->assertSame('engine_busy', json_decode($events[1], true)['error']['code']);
		$this->assertSame('[DONE]', end($events));
	}

	public function testAKeysUserReachesThePersonalCredentialsSeam(): void {
		$seen = [];
		Engines::personalCredentials(new class($seen) implements PersonalCredentials {
			public function __construct(
				private array &$seen,
			) {
			}

			public function settings(string $engine, string $userId): ?array {
				$this->seen[] = [$engine, $userId];
				return null;
			}

			public function shared(string $engine, string $userId, bool $bound): bool {
				return true;
			}
		});
		$appConfig = $this->memoryConfig();
		$engines = new Engines($appConfig, new Config($appConfig, $this->createStub(ICrypto::class)));
		Engines::person('anna');
		$engines->get('vibe-cli')->status();
		Engines::person(null);
		$engines->get('codex-cli')->status();
		$this->assertSame([['vibe-cli', 'anna']], $seen);
	}

	/** A response's own headers (getHeaders() adds Nextcloud's, which need a server). */
	private function headers(object $response): array {
		return (new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers'))->getValue($response);
	}

	/** @return list<string> the data of each event; comments left out */
	private function events(mixed $response): array {
		$this->assertInstanceOf(EventStreamResponse::class, $response);
		$raw = '';
		$response->produce(function (string $piece) use (&$raw): void {
			$raw .= $piece;
		});
		$out = [];
		foreach (explode("\n\n", trim($raw)) as $event) {
			if (str_starts_with($event, 'data: ')) {
				$out[] = substr($event, 6);
			}
		}
		return $out;
	}
}
