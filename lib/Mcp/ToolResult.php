<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

/**
 * Tool output with extra content blocks, e.g. a PDF as embedded resource.
 * Plain arrays returned by handlers become a JSON text block instead.
 */
final class ToolResult {
	/**
	 * @param mixed $data JSON part (shown as text and as structuredContent)
	 * @param list<array<string, mixed>> $content additional MCP content blocks
	 */
	public function __construct(
		public readonly mixed $data,
		public readonly array $content = [],
	) {
	}

	/** A file as embedded resource (base64 blob). */
	public static function file(string $uri, string $mimeType, string $bytes, mixed $data): self {
		return new self($data, [[
			'type' => 'resource',
			'resource' => ['uri' => $uri, 'mimeType' => $mimeType, 'blob' => base64_encode($bytes)],
		]]);
	}

	/** A text file (XML, CSV) as embedded resource. */
	public static function textFile(string $uri, string $mimeType, string $text, mixed $data): self {
		return new self($data, [[
			'type' => 'resource',
			'resource' => ['uri' => $uri, 'mimeType' => $mimeType, 'text' => $text],
		]]);
	}
}
