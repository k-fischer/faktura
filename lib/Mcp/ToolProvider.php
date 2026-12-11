<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp;

/** A set of MCP tools, usually one per area of the app. */
interface ToolProvider {
	/** @return list<Tool> */
	public function tools(): array;
}
