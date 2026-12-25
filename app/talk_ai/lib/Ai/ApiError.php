<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai;

/** An answer of the OpenAI-compatible API that is an error: its HTTP status and OpenAI's error object. */
final class ApiError extends \RuntimeException {
	public function __construct(
		public readonly int $status,
		string $message,
		public readonly string $type,
		public readonly string $errorCode,
		/** Seconds for Retry-After; 0: none. */
		public readonly int $retryAfter = 0,
		public readonly ?string $param = null,
	) {
		parent::__construct($message);
	}

	/** @return array{error: array{message: string, type: string, code: string, param: ?string}} */
	public function body(): array {
		return ['error' => ['message' => $this->getMessage(), 'type' => $this->type, 'code' => $this->errorCode, 'param' => $this->param]];
	}

	public static function bad(string $message, string $code = 'invalid_request', ?string $param = null): self {
		return new self(400, $message, 'invalid_request_error', $code, 0, $param);
	}
}
