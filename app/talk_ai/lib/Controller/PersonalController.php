<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Controller;

use OCA\TalkAi\Ai\PersonalHomes;
use OCA\TalkAi\Ai\PersonalLogins;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * The personal settings page's sign-ins (Personal settings → AI in Talk): each person starts,
 * answers, watches and ends their own sign-in to an engine, always the signed-in person's (no
 * request names a user), with Nextcloud's CSRF token. Starts and codes are rate-limited per person.
 */
class PersonalController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private PersonalHomes $homes,
		private PersonalLogins $logins,
		private IUserSession $session,
		private LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/** The person's sign-in to each engine where personal sign-ins are offered. */
	#[NoAdminRequired]
	public function index(): DataResponse {
		$uid = $this->uid();
		return new DataResponse(['engines' => array_map(fn (string $engine) => $this->logins->status($uid, $engine), $this->homes->offeredEngines())]);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	public function start(string $engine): DataResponse {
		return $this->run($engine, fn (string $uid) => $this->logins->start($uid, $engine));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 600)]
	public function submit(string $engine, string $code = ''): DataResponse {
		return $this->run($engine, fn (string $uid) => $this->logins->submit($uid, $engine, $code));
	}

	#[NoAdminRequired]
	public function cancel(string $engine): DataResponse {
		return $this->run($engine, function (string $uid) use ($engine): array {
			$this->logins->cancel($uid);
			return $this->logins->status($uid, $engine);
		});
	}

	/** Signs out: the person's home for the engine, with its sign-in, is removed. */
	#[NoAdminRequired]
	public function signOut(string $engine): DataResponse {
		return $this->run($engine, function (string $uid) use ($engine): array {
			$this->logins->signOut($uid, $engine);
			return $this->logins->status($uid, $engine);
		});
	}

	/** @param callable(string): array $work */
	private function run(string $engine, callable $work): DataResponse {
		if (!$this->homes->offered($engine)) {
			return new DataResponse(['error' => 'not-offered'], Http::STATUS_NOT_FOUND);
		}
		try {
			return new DataResponse($work($this->uid()));
		} catch (\DomainException $e) {
			$status = in_array($e->getMessage(), ['busy', 'signed-in', 'not-waiting'], true) ? Http::STATUS_CONFLICT : Http::STATUS_BAD_REQUEST;
			return new DataResponse(['error' => $e->getMessage()], $status);
		} catch (\RuntimeException $e) {
			// The directory or the process: the server's to fix; the log says what, the person sees that it failed.
			$this->logger->error('AI bot: a personal sign-in failed', ['app' => $this->appName, 'engine' => $engine, 'exception' => $e]);
			return new DataResponse(['error' => 'failed'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function uid(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			// NoAdminRequired still needs a signed-in person; this is never reached through the router.
			throw new \RuntimeException('no user');
		}
		return $user->getUID();
	}
}
