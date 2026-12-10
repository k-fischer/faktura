<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\DirectDebitService;
use OCA\Faktura\Service\SepaMandateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * SEPA mandates and direct debit files (pain.008).
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class SepaController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private SepaMandateService $mandates,
		private DirectDebitService $directDebits,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/sepa/mandates')]
	public function mandates(int $companyId, ?int $customerId = null): Response {
		return $this->handle(fn () => $this->mandates->list($this->userId(), $companyId, $customerId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/sepa/mandates')]
	public function createMandate(int $companyId): Response {
		return $this->handle(fn () => $this->mandates->toJson(
			$this->mandates->create($this->userId(), $companyId, $this->request->getParams()),
		), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/sepa/mandates/{id}')]
	public function updateMandate(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->mandates->toJson(
			$this->mandates->update($this->userId(), $companyId, $id, $this->request->getParams()),
		));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/sepa/mandates/{id}/revoke')]
	public function revokeMandate(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->mandates->toJson($this->mandates->revoke($this->userId(), $companyId, $id)));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/sepa/mandates/{id}')]
	public function deleteMandate(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->mandates->delete($this->userId(), $companyId, $id);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/sepa/candidates')]
	public function candidates(int $companyId, ?string $collectionDate = null): Response {
		return $this->handle(fn () => $this->directDebits->candidates($this->userId(), $companyId, $collectionDate));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/sepa/runs')]
	public function runs(int $companyId): Response {
		return $this->handle(fn () => $this->directDebits->runs($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/sepa/runs')]
	public function createRun(int $companyId): Response {
		return $this->handle(fn () => $this->directDebits->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/sepa/runs/{id}/xml')]
	public function runXml(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): Response {
			$file = $this->directDebits->xml($this->userId(), $companyId, $id);
			return new DataDownloadResponse($file['xml'], $file['filename'], 'application/xml');
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/sepa/runs/{id}/cancel')]
	public function cancelRun(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->directDebits->cancel($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/sepa/runs/{id}/paid')]
	public function markRunPaid(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->directDebits->markPaid($this->userId(), $companyId, $id, $this->request->getParams()));
	}
}
