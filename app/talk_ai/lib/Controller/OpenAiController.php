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

/**
 * The OpenAI-compatible API at /index.php/apps/talk_ai/v1/ (Ai\OpenAiApi): GET models and POST
 * chat/completions, with a key of ApiKeys as the bearer token, no Nextcloud login and no CSRF
 * token. Off (the app config openai_api not "yes"): 404. A wrong key counts against the
 * caller's address as a wrong password does. Errors in OpenAI's form.
 */
class OpenAiController extends Controller {
	/** Seconds between keep-alive comments while a streamed answer waits for its engine. */
	private const KEEP_ALIVE = 15;

	public function __construct(
		string $appName,
		IRequest $request,
		private OpenAiApi $api,
		private ApiKeys $keys,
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
		}
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'talk_ai_openai')]
	public function completions(): Response {
		try {
			$key = $this->key();
			$body = json_decode($this->body(), true);
			if ($body === null) {
				throw ApiError::bad('The body is not JSON.');
			}
			$prepared = $this->api->prepare($key, $body);
			$slot = $this->api->acquire($key);
		} catch (ApiError $e) {
			return $this->error($e);
		}
		// A slot is released however the request ends: also when PHP stops at a client gone away.
		register_shutdown_function(fn () => $this->api->release($slot));
		// The engines' own timeouts end a turn; PHP's would cut a CLI that thinks for minutes.
		set_time_limit(0);
		$this->keys->touch($key);
		$id = 'chatcmpl-' . bin2hex(random_bytes(12));
		if (!$prepared['stream']) {
			try {
				return new JSONResponse(OpenAiApi::completion($id, $prepared['model'], $this->api->run($key, $prepared)));
			} catch (ApiError $e) {
				return $this->error($e);
			} finally {
				$this->api->release($slot);
			}
		}
		return new EventStreamResponse(function (callable $send) use ($key, $prepared, $id, $slot): void {
			$model = $prepared['model'];
			$last = microtime(true);
			$send(OpenAiApi::event(OpenAiApi::chunk($id, $model, ['role' => 'assistant', 'content' => ''])));
			$sent = false;
			try {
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
					});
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
				$this->api->release($slot);
			}
			$send(OpenAiApi::event('[DONE]'));
		});
	}

	/**
	 * The key of the request's bearer token.
	 *
	 * @throws ApiError 404 when the API is off, 401 for a missing or wrong key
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
		return $key;
	}

	/** The request's body as it came (Nextcloud's parsed parameters lose JSON's types). */
	protected function body(): string {
		return (string)file_get_contents('php://input');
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
