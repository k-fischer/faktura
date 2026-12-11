<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Mcp\McpSettings;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The MCP server used to be on by default. It is now off until an admin
 * switches it on, and this step switches it off once on existing
 * installations too, even where an admin had saved it as on: only whoever
 * really wants AI access should turn it on again. The tool group selection
 * is kept.
 */
class Version001130Date20261211160000 extends SimpleMigrationStep {
	public function __construct(
		private IAppConfig $config,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->config->setValueBool(Application::APP_ID, McpSettings::KEY_ENABLED, false);
		$output->info('Faktura: the MCP server is off; an admin can enable it under Administration settings → Faktura');
	}
}
