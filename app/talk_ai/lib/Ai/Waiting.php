<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/**
 * A callback for the time an engine waits for its provider (a CLI thinking, an HTTP
 * request that has not answered yet): the OpenAI-compatible API sends keep-alive
 * comments meanwhile, so that a proxy does not end a silent stream. The engines call
 * tick() from their waiting loops (often: the callback decides how often it acts);
 * without a callback it does nothing.
 */
final class Waiting {
	/** @var ?callable(): void */
	private static $tick = null;

	/**
	 * What $work gives, with $tick called while an engine waits.
	 *
	 * @template T
	 * @param callable(): void $tick
	 * @param callable(): T $work
	 * @return T
	 */
	public static function during(callable $tick, callable $work): mixed {
		$previous = self::$tick;
		self::$tick = $tick;
		try {
			return $work();
		} finally {
			self::$tick = $previous;
		}
	}

	public static function active(): bool {
		return self::$tick !== null;
	}

	public static function tick(): void {
		if (self::$tick !== null) {
			(self::$tick)();
		}
	}
}
