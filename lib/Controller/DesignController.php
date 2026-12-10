<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\DesignService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;

/** Invoice design: layout, colour, logo, footer, live preview. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DesignController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private DesignService $design,
		private CompanyAccess $access,
		private IUserSession $session,
		private ISession $phpSession,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/design')]
	public function show(int $companyId): Response {
		return $this->handle(fn () => $this->design->get($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/design')]
	public function update(int $companyId): Response {
		return $this->handle(fn () => $this->design->update($this->userId(), $companyId, $this->request->getParams()));
	}

	/**
	 * Sample invoice with the submitted, not yet saved settings. A GET with
	 * query parameters, so the browser can show it in an iframe (Nextcloud's
	 * content security policy only allows frames from the same origin).
	 */
	/**
	 * Keeps unsaved settings (with a custom template) in the session for
	 * the preview frame; renders once to report template errors.
	 */
	#[NoAdminRequired]
	#[UseSession]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/design/preview')]
	public function storePreview(int $companyId): Response {
		return $this->handle(function () use ($companyId): array {
			$params = array_intersect_key($this->request->getParams(), array_flip(['layout', 'accent', 'logoPosition', 'footerText', 'customTemplate']));
			$this->design->preview($this->userId(), $companyId, $params);
			$this->phpSession->set(self::previewKey($companyId), json_encode($params, JSON_THROW_ON_ERROR));
			return [];
		});
	}

	private static function previewKey(int $companyId): string {
		return 'faktura_design_preview_' . $companyId;
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/design/preview')]
	public function preview(int $companyId, bool $stored = false): Response {
		return $this->handle(function () use ($companyId, $stored): Response {
			$params = $this->request->getParams();
			if ($stored) {
				// Settings with a custom template are too long for a URL
				$params = json_decode((string)$this->phpSession->get(self::previewKey($companyId)), true) ?: [];
			}
			$pdf = $this->design->preview($this->userId(), $companyId, $params);
			$response = new DataDisplayResponse($pdf, Http::STATUS_OK, ['Content-Type' => 'application/pdf']);
			// Allow the settings page (same origin) to show it in a frame
			$csp = new ContentSecurityPolicy();
			$csp->addAllowedFrameAncestorDomain("'self'");
			$response->setContentSecurityPolicy($csp);
			return $response;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/design/logo')]
	public function logo(int $companyId): Response {
		return $this->handle(function () use ($companyId): Response {
			$this->access->requireMember($this->userId(), $companyId);
			$logo = $this->design->logo($companyId);
			if ($logo === null) {
				return new JSONResponse(['error' => 'not_found', 'message' => 'No logo'], Http::STATUS_NOT_FOUND);
			}
			return new DataDisplayResponse($logo['content'], Http::STATUS_OK, ['Content-Type' => $logo['mime'], 'Cache-Control' => 'no-cache']);
		});
	}

	/** @param string $path file in the user's files, chosen with the file picker */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/design/logo')]
	public function setLogo(int $companyId, string $path = ''): Response {
		return $this->handle(function () use ($companyId, $path): array {
			$this->design->setLogoFromFile($this->userId(), $companyId, $path);
			return $this->design->get($this->userId(), $companyId);
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/design/logo')]
	public function removeLogo(int $companyId): Response {
		return $this->handle(function () use ($companyId): array {
			$this->design->removeLogo($this->userId(), $companyId);
			return $this->design->get($this->userId(), $companyId);
		});
	}
}
