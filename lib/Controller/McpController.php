<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * HTTP endpoint of the MCP server (Streamable HTTP transport):
 * https://<nextcloud>/index.php/apps/faktura/mcp
 *
 * Authentication is Nextcloud's own: the client sends an app password
 * (Settings → Security → Devices & sessions) as "Authorization: Bearer
 * <app password>" or HTTP Basic. Nextcloud logs the user in before the
 * request reaches the app, so the tools run with that user's permissions.
 *
 * The route is a "public page" only so that a missing or wrong login gets
 * an MCP-style 401 instead of Nextcloud's login redirect. A browser session
 * cookie alone is not accepted: without CSRF protection that would let any
 * website call the tools on behalf of a logged-in user.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class McpController extends Controller {
	public function __construct(
		IRequest $request,
		private McpServer $server,
		private McpSettings $settings,
		private IUserSession $session,
		private IAppManager $apps,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'POST', url: '/mcp')]
	public function post(): Response {
		$denied = $this->deny();
		if ($denied !== null) {
			return $denied;
		}
		$raw = $this->rawBody();
		try {
			$payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return self::rpcError(-32700, 'Parse error', Http::STATUS_BAD_REQUEST);
		}
		$result = $this->server->handle($payload, (string)$this->session->getUser()?->getUID());
		if ($result['body'] === null) {
			$response = new Response();
			$response->setStatus(Http::STATUS_ACCEPTED);
			return $response;
		}
		return new JSONResponse($result['body'], $result['status']);
	}

	/** No server-initiated streams: this server only answers POST requests. */
	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/mcp')]
	public function get(): Response {
		return self::methodNotAllowed();
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/mcp')]
	public function delete(): Response {
		return self::methodNotAllowed();
	}

	private function deny(): ?Response {
		if (!$this->settings->isEnabled()) {
			return self::rpcError(-32001, 'The Faktura MCP server is disabled. An administrator can enable it under Administration settings → Faktura.', Http::STATUS_FORBIDDEN);
		}
		// MCP clients are not browsers; a foreign Origin means a website is calling
		$origin = $this->request->getHeader('Origin');
		if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== $this->request->getServerHost()
			&& parse_url($origin, PHP_URL_HOST) . ':' . parse_url($origin, PHP_URL_PORT) !== $this->request->getServerHost()) {
			return self::rpcError(-32001, 'Origin not allowed', Http::STATUS_FORBIDDEN);
		}
		$authorization = $this->request->getHeader('Authorization');
		$user = $this->session->getUser();
		if ($user === null || !preg_match('/^(Basic|Bearer) /i', $authorization)) {
			$response = self::rpcError(-32001, 'Authentication required: send a Nextcloud app password as Bearer token or with HTTP Basic auth', Http::STATUS_UNAUTHORIZED);
			$response->addHeader('WWW-Authenticate', 'Bearer realm="Faktura MCP", Basic realm="Faktura MCP"');
			return $response;
		}
		// Nextcloud does not check this for public pages
		if (!$this->apps->isEnabledForUser(Application::APP_ID, $user)) {
			return self::rpcError(-32001, 'Faktura is not available for this account', Http::STATUS_FORBIDDEN);
		}
		return null;
	}

	protected function rawBody(): string {
		return (string)file_get_contents('php://input');
	}

	private static function methodNotAllowed(): Response {
		$response = self::rpcError(-32000, 'Method not allowed: send JSON-RPC messages with POST', Http::STATUS_METHOD_NOT_ALLOWED);
		$response->addHeader('Allow', 'POST');
		return $response;
	}

	private static function rpcError(int $code, string $message, int $status): JSONResponse {
		return new JSONResponse(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]], $status);
	}
}
