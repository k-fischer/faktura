<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Mcp\McpSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Saves the MCP admin settings. Without #[NoAdminRequired]: admins only. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class McpSettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private McpSettings $settings,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** @param list<string> $groups */
	#[FrontpageRoute(verb: 'PUT', url: '/api/admin/mcp')]
	public function update(bool $enabled = false, array $groups = []): JSONResponse {
		$this->settings->save($enabled, array_values(array_filter($groups, 'is_string')));
		return new JSONResponse(['enabled' => $this->settings->isEnabled(), 'groups' => $this->settings->enabledGroups()]);
	}
}
