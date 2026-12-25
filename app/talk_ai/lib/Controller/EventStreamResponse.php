<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * A response of server-sent events, written while the work goes on: $produce gets a
 * function that sends a piece of the stream at once (past PHP's and Nextcloud's output
 * buffers; X-Accel-Buffering asks nginx not to hold it either). A client that went away
 * ends the work: the next piece throws.
 *
 * @template-extends Response<Http::STATUS_*, array<string, mixed>>
 */
class EventStreamResponse extends Response implements ICallbackResponse {
	/** @param callable(callable(string): void): void $produce */
	public function __construct(
		private $produce,
	) {
		parent::__construct(Http::STATUS_OK);
		$this->addHeader('Content-Type', 'text/event-stream; charset=utf-8');
		$this->addHeader('Cache-Control', 'no-cache, no-store');
		$this->addHeader('X-Accel-Buffering', 'no');
	}

	public function callback(IOutput $output): void {
		while (ob_get_level() > 0) {
			ob_end_flush();
		}
		$this->produce(static function (string $piece): void {
			if (connection_aborted() === 1) {
				throw new \RuntimeException('the client went away');
			}
			echo $piece;
			flush();
		});
	}

	/** @param callable(string): void $send where the pieces go (the client; a test's buffer) */
	public function produce(callable $send): void {
		($this->produce)($send);
	}
}
