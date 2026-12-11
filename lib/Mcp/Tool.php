<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

use Closure;

/**
 * One MCP tool: name, JSON schema of its arguments and the handler.
 *
 * The handler gets the validated arguments and the Nextcloud user the
 * request is authenticated as. It calls the same services as the web UI,
 * so every permission check (company membership, role) applies unchanged.
 */
final class Tool {
	/**
	 * @param array<string, mixed> $inputSchema JSON schema (type object)
	 * @param Closure(Args, string): mixed $handler returns JSON-serialisable data or a ToolResult
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $group,
		public readonly string $title,
		public readonly string $description,
		public readonly array $inputSchema,
		public readonly Closure $handler,
		public readonly bool $readOnly = false,
		public readonly bool $destructive = false,
		public readonly bool $idempotent = false,
	) {
	}

	/** @return array<string, mixed> entry of tools/list */
	public function describe(): array {
		return [
			'name' => $this->name,
			'title' => $this->title,
			'description' => $this->description,
			'inputSchema' => $this->inputSchema,
			'annotations' => [
				'title' => $this->title,
				'readOnlyHint' => $this->readOnly,
				'destructiveHint' => $this->destructive,
				'idempotentHint' => $this->idempotent,
				// Faktura talks to the user's own Nextcloud only; sending mail is
				// the one exception and is marked in its description
				'openWorldHint' => false,
			],
		];
	}
}
