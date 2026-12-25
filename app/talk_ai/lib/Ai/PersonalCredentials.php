<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/**
 * The seam for a person's own sign-in to an engine (planned: a per-person home of a CLI such as
 * antigravity-cli, signed in by that person in their personal settings), so that a personal
 * subscription answers only its owner. Engines asks it when a request runs for a person
 * (Engines::person()); what it gives replaces the engine's settings for that request (e.g.
 * ['home' => '/var/lib/talk-ai/homes/<uid>/antigravity']). Nothing implements it yet: every
 * request uses the engine's shared settings.
 */
interface PersonalCredentials {
	/** @return ?array<string, mixed> settings that replace the engine's for this person; null: the shared ones */
	public function settings(string $engine, string $userId): ?array;
}
