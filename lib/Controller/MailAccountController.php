<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\MailAccountService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** The company's own sender account (SMTP + "Sent" folder). */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class MailAccountController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private MailAccountService $accounts,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/mail-account')]
	public function get(int $companyId): Response {
		return $this->handle(fn () => $this->accounts->get($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/mail-account')]
	public function save(int $companyId): Response {
		return $this->handle(fn () => $this->accounts->save($this->userId(), $companyId, $this->request->getParams()));
	}

	/** Checks the (unsaved) settings and sends a test e-mail. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/mail-account/test')]
	public function test(int $companyId): Response {
		return $this->handle(fn () => $this->accounts->test($this->userId(), $companyId, $this->request->getParams()));
	}
}
