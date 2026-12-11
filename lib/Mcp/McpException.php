<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use RuntimeException;

/** A JSON-RPC protocol error (unknown method, invalid params, …). */
final class McpException extends RuntimeException {
	public const PARSE_ERROR = -32700;
	public const INVALID_REQUEST = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS = -32602;
	public const INTERNAL_ERROR = -32603;
	public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

	public function __construct(
		int $code,
		string $message,
		public readonly mixed $data = null,
		public readonly int $httpStatus = 200,
	) {
		parent::__construct($message, $code);
	}
}
