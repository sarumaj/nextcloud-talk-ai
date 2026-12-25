<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Controller;

use OCA\TalkAi\Ai\ApiError;
use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\OpenAiApi;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The OpenAI-compatible API at /index.php/apps/talk_ai/v1/ (Ai\OpenAiApi): GET models and POST
 * chat/completions, with a key of ApiKeys as the bearer token, no Nextcloud login and no CSRF
 * token. Off (the app config openai_api not "yes"): 404; while the bot's emergency stop is on
 * (occ talk_ai:stop all): 503. A wrong key counts against the
 * caller's address as a wrong password does. Errors in OpenAI's form.
 */
class OpenAiController extends Controller {
	/** Seconds between keep-alive comments while a streamed answer waits for its engine. */
	private const KEEP_ALIVE = 15;
	/** The largest request body (bytes): a few images and a long conversation. */
	private const MAX_BODY = 32 * 1024 * 1024;

	public function __construct(
		string $appName,
		IRequest $request,
		private OpenAiApi $api,
		private ApiKeys $keys,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'talk_ai_openai')]
	public function models(): Response {
		try {
			return new JSONResponse($this->api->listFor($this->key()));
		} catch (ApiError $e) {
			return $this->error($e);
		} catch (\Throwable $e) {
			return $this->unexpected($e);
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'talk_ai_openai')]
	public function completions(): Response {
		try {
			$key = $this->key();
			$raw = $this->body();
			if (strlen($raw) > self::MAX_BODY) {
				throw new ApiError(413, 'The request is larger than ' . (self::MAX_BODY >> 20) . ' MB.', 'invalid_request_error', 'request_too_large');
			}
			$body = json_decode($raw, true, 128);
			if ($body === null) {
				throw ApiError::bad('The body is not JSON.');
			}
			$prepared = $this->api->prepare($key, $body);
			$slot = $this->api->acquire($key);
		} catch (ApiError $e) {
			return $this->error($e);
		} catch (\Throwable $e) {
			return $this->unexpected($e);
		}
		// A slot is released once, however the request ends: also when PHP stops at a client gone away.
		$released = false;
		$release = function () use ($slot, &$released): void {
			if (!$released) {
				$released = true;
				$this->api->release($slot);
			}
		};
		register_shutdown_function($release);
		// The engines' own timeouts end a turn; PHP's would cut a CLI that thinks for minutes.
		set_time_limit(0);
		$this->keys->touch($key);
		$id = 'chatcmpl-' . bin2hex(random_bytes(12));
		if (!$prepared['stream']) {
			try {
				return new JSONResponse(OpenAiApi::completion($id, $prepared['model'], $this->api->run($key, $prepared, slot: $slot)));
			} catch (ApiError $e) {
				return $this->error($e);
			} catch (\Throwable $e) {
				return $this->unexpected($e);
			} finally {
				$release();
			}
		}
		return new EventStreamResponse(function (callable $send) use ($key, $prepared, $id, $slot, $release): void {
			$model = $prepared['model'];
			$last = microtime(true);
			$sent = false;
			try {
				$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, ['role' => 'assistant', 'content' => ''])));
				$answer = $this->api->run($key, $prepared,
					function (string $text) use ($send, $id, $model, &$sent, &$last): void {
						if ($text !== '') {
							$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, ['content' => $text])));
							$sent = true;
							$last = microtime(true);
						}
					},
					function () use ($send, &$last): void {
						if (microtime(true) - $last >= self::KEEP_ALIVE) {
							$send(": keep-alive\n\n");
							$last = microtime(true);
						}
					}, $slot);
				if (!$sent && $answer['content'] !== '') {
					$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, ['content' => $answer['content']])));
				}
				$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, null)));
				if ($prepared['usage']) {
					$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, null, $answer['usage'])));
				}
			} catch (ApiError $e) {
				// The status went out with the first chunk: the error comes as an event.
				$send(OpenAiApi::event($e->body()));
			} finally {
				$release();
			}
			$send(OpenAiApi::event('[DONE]'));
		});
	}

	/**
	 * The key of the request's bearer token.
	 *
	 * @throws ApiError 404 when the API is off, 401 for a missing or wrong key, 503 while the bot's
	 *                  emergency stop is on (after the key: a wrong key is still throttled)
	 */
	private function key(): array {
		if (!$this->api->enabled()) {
			throw new ApiError(404, 'Not found.', 'invalid_request_error', 'not_found');
		}
		$given = preg_match('/^Bearer\s+(\S+)$/i', $this->request->getHeader('Authorization'), $m) === 1 ? $m[1] : '';
		$key = $given !== '' ? $this->keys->find($given) : null;
		if ($key === null) {
			throw new ApiError(401, 'Invalid API key.', 'invalid_request_error', 'invalid_api_key');
		}
		if ($this->api->stopped()) {
			throw new ApiError(503, 'The AI is stopped on this server for now.', 'server_error', 'service_unavailable', 300);
		}
		return $key;
	}

	/** The request's body as it came (Nextcloud's parsed parameters lose JSON's types). */
	protected function body(): string {
		return (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
	}

	/** Anything else as OpenAI's 500, its message in the server's log only. */
	private function unexpected(\Throwable $e): JSONResponse {
		$this->logger->error('AI bot: the OpenAI-compatible API failed unexpectedly', ['app' => $this->appName, 'exception' => $e]);
		return $this->error(new ApiError(500, 'The server failed (see its log).', 'server_error', 'internal_error'));
	}

	private function error(ApiError $e): JSONResponse {
		$response = new JSONResponse($e->body(), $e->status);
		if ($e->retryAfter > 0) {
			$response->addHeader('Retry-After', (string)$e->retryAfter);
		}
		if ($e->status === Http::STATUS_UNAUTHORIZED) {
			$response->addHeader('WWW-Authenticate', 'Bearer');
			$response->throttle(['action' => 'talk_ai_openai']);
		}
		return $response;
	}
}
