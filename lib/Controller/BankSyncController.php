<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\PsuContext;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\BankSyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/** Automatic bank sync: settings, bank connections, "fetch now". */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class BankSyncController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private BankSyncService $sync,
		private IUserSession $session,
		private IURLGenerator $urls,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank-sync')]
	public function index(int $companyId): Response {
		return $this->handle(fn () => $this->sync->view($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/bank-sync/settings')]
	public function saveSettings(int $companyId): Response {
		return $this->handle(fn () => $this->sync->saveSettings($this->userId(), $companyId, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank-sync/test')]
	public function test(int $companyId): Response {
		return $this->handle(fn () => $this->sync->test($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/bank-sync/institutions')]
	public function institutions(int $companyId, string $country = 'DE'): Response {
		return $this->providerErrors(fn () => $this->sync->institutions($this->userId(), $companyId, $country));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank-sync/connections')]
	public function connect(int $companyId, string $institution = '', string $country = '', string $psuType = 'business'): Response {
		return $this->providerErrors(fn () => $this->sync->connect($this->userId(), $companyId, $institution, $country, $psuType), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank-sync/connections/{id}/reconnect')]
	public function reconnect(int $companyId, int $id): Response {
		return $this->providerErrors(fn () => $this->sync->reconnect($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/bank-sync/connections/{id}/accounts')]
	public function accounts(int $companyId, int $id, array $accounts = []): Response {
		return $this->handle(fn () => $this->sync->assignAccounts($this->userId(), $companyId, $id, $accounts));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank-sync/connections/{id}/sync')]
	public function syncOne(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->sync->syncNow($this->userId(), $companyId, $id, $this->psu()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/bank-sync/sync')]
	public function syncAll(int $companyId): Response {
		return $this->handle(fn () => $this->sync->syncNow($this->userId(), $companyId, null, $this->psu()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/bank-sync/connections/{id}')]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->sync->delete($this->userId(), $companyId, $id);
			return [];
		});
	}

	/**
	 * The bank sends the browser back here after login and consent
	 * (redirect URL registered at the provider). A normal page visit of the
	 * logged-in user, hence no CSRF token; the random state ties it to the
	 * authorization the same user started.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/bank-sync/callback')]
	public function callback(string $state = '', ?string $code = null, ?string $error = null, ?string $error_description = null): Response {
		$page = $this->urls->linkToRoute(Application::APP_ID . '.page.index');
		try {
			$this->sync->complete($this->userId(), $state, $code, $error, $error_description, $this->psu());
		} catch (ForbiddenException|ValidationException) {
			// shown as the state of the connection; nothing to add here
		}
		return new RedirectResponse($page . '#/settings/banksync');
	}

	private function psu(): ?PsuContext {
		$ip = $this->request->getRemoteAddress();
		$agent = $this->request->getHeader('User-Agent');
		return $ip !== '' && $agent !== '' ? new PsuContext($ip, $agent) : null;
	}

	/** Like handle(), with provider errors as 502 and their kind. */
	private function providerErrors(callable $fn, int $status = Http::STATUS_OK): Response {
		try {
			return $this->handle($fn, $status);
		} catch (BankSyncException $e) {
			return new JSONResponse(['error' => 'bank_sync', 'kind' => $e->kind, 'message' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		}
	}
}
