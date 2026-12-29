<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/**
 * What a program printed on a terminal, as plain text: the targets of terminal hyperlinks
 * (OSC 8) on lines of their own, a move along the line as a blank, every other escape sequence
 * (colours, other cursor moves, queries) and carriage returns taken out. Needs nothing else:
 * Bridge/login.php loads it by itself.
 */
final class TerminalText {
	public static function plain(string $raw): string {
		// A hyperlink's target, closed by BEL or ST, or (as a screen redrawn in parts may leave it) by the next escape.
		$raw = (string)preg_replace('/\x1b\]8;[^;\x07\x1b]*;([^\x07\x1b\s]*)(?:\x07|\x1b\\\\)?/', "\n$1\n", $raw);
		// A move along the line (to a column, or forward) stands for the blanks it skips: Claude Code
		// (2.1.358) places each word of a line so, with no space between them.
		$raw = (string)preg_replace('/\x1b\[[0-9]*[CG]/', ' ', $raw);
		$raw = (string)preg_replace('/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)|\x1b\[[0-?]*[ -\/]*[@-~]|\x1b[@-Z\\\\-_]|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $raw);
		return str_replace("\r", "\n", $raw);
	}
}
