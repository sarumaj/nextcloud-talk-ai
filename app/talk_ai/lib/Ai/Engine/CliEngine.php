<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai\Engine;

use OCA\TalkAi\Ai\Engine;

/** An engine that runs a command line model on the server (Claude Code, Antigravity): what occ talk_ai:check shows of it. */
interface CliEngine extends Engine {
	/** @return list<string> the flags the engine would use that the installed CLI lacks */
	public function missingFlags(): array;

	/** Whether tools go to the model as real tool calls (MCP), not as text. */
	public function mcpOn(): bool;
}
