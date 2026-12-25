<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Listener;

use OCA\TalkAi\Ai\PersonalLogins;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * A deleted user's own sign-ins go with them: any sign-in in progress is stopped and every
 * home of theirs (PersonalHomes) removed.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private PersonalLogins $logins,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		try {
			$this->logins->removePerson($event->getUser()->getUID());
		} catch (\Throwable $e) {
			// The deletion goes on; occ talk_ai:personal-login remove takes what is left.
			$this->logger->error('AI bot: the personal sign-ins of a deleted user could not be removed', ['app' => 'talk_ai', 'exception' => $e]);
		}
	}
}
