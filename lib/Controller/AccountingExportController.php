<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\AccountingExportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Booking export for the tax advisor (DATEV, RZL) and its account settings. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class AccountingExportController extends Controller {
	use ApiErrors;
	use CurrentUser;

	private const PERIOD = '(0[1-9]|1[0-2]|Q[1-4]|year)';

	public function __construct(
		IRequest $request,
		private AccountingExportService $export,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/accounting-settings')]
	public function settings(int $companyId): Response {
		return $this->handle(fn () => $this->export->settings($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/accounting-settings')]
	public function updateSettings(int $companyId): Response {
		$input = $this->request->getParams();
		unset($input['companyId'], $input['_route']);
		return $this->handle(fn () => $this->export->updateSettings($this->userId(), $companyId, $input));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/accounting-creditors')]
	public function creditors(int $companyId): Response {
		return $this->handle(fn () => $this->export->listCreditors($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/accounting-creditors/{id}')]
	public function updateCreditor(int $companyId, int $id, string $account = ''): Response {
		return $this->handle(fn () => $this->export->updateCreditor($this->userId(), $companyId, $id, $account));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/accounting-export/{format}/{year}/{period}/preview', requirements: ['year' => '\d{4}', 'period' => self::PERIOD])]
	public function preview(int $companyId, string $format, int $year, string $period): Response {
		return $this->handle(fn () => $this->export->preview($this->userId(), $companyId, $format, $year, $period));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/accounting-export/{format}/{year}/{period}', requirements: ['year' => '\d{4}', 'period' => self::PERIOD])]
	public function download(int $companyId, string $format, int $year, string $period, bool $receipts = false): Response {
		return $this->handle(function () use ($companyId, $format, $year, $period, $receipts) {
			$result = $this->export->export($this->userId(), $companyId, $format, $year, $period, $receipts);
			$mime = str_ends_with($result['name'], '.zip') ? 'application/zip' : 'text/plain; charset=windows-1252';
			return new DataDownloadResponse($result['content'], $result['name'], $mime);
		});
	}
}
