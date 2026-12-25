<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/**
 * A person's own sign-in to an engine, so that a personal subscription answers only its owner
 * (PersonalHomes: a per-person home of a CLI such as antigravity-cli, signed in by that person in
 * their personal settings). Engines asks it when a request runs for a person (Engines::person()):
 * what settings() gives replaces the engine's settings for that request (['home' => …]); when it
 * gives none, shared() says whether the engine's shared sign-in may answer that person instead,
 * else the engine is not ready for them (Errors::SIGN_IN_FIRST).
 */
interface PersonalCredentials {
	/** @return ?array<string, mixed> settings that replace the engine's for this person; null: they have none */
	public function settings(string $engine, string $userId): ?array;

	/**
	 * Whether the engine's shared sign-in answers a person who has no sign-in of their own.
	 *
	 * @param bool $bound the request comes with an API key bound to the person (else: Talk and the app's other ways in)
	 */
	public function shared(string $engine, string $userId, bool $bound): bool;
}
