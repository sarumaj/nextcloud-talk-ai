<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Listener;

use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\PersonalLogins;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * What was a deleted user's goes with them: the API keys bound to them are revoked (a new user
 * of the same id must not inherit them), any sign-in in progress is stopped and every home of
 * theirs (PersonalHomes) removed. Each apart: one failing does not keep the other.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private PersonalLogins $logins,
		private ApiKeys $keys,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		try {
			$this->keys->revokeForUser($uid);
		} catch (\Throwable $e) {
			$this->logger->error('AI bot: the API keys of a deleted user could not be revoked', ['app' => 'talk_ai', 'exception' => $e]);
		}
		try {
			$this->logins->removePerson($uid);
		} catch (\Throwable $e) {
			// The deletion goes on; occ talk_ai:personal-login remove takes what is left.
			$this->logger->error('AI bot: the personal sign-ins of a deleted user could not be removed', ['app' => 'talk_ai', 'exception' => $e]);
		}
	}
}
