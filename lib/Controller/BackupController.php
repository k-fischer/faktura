<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\BackupService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Backup export of a company: settings, "back up now", download, check (owners only); restore as a new company. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class BackupController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private BackupService $backups,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/backup')]
	public function get(int $companyId): Response {
		return $this->handle(fn () => $this->backups->get($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/backup')]
	public function save(int $companyId): Response {
		$input = $this->request->getParams();
		unset($input['companyId'], $input['_route']);
		return $this->handle(fn () => $this->backups->save($this->userId(), $companyId, $input));
	}

	/** Writes a backup into the target folder now. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/backup/run')]
	public function run(int $companyId): Response {
		return $this->handle(fn () => $this->backups->runNow($this->userId(), $companyId));
	}

	/** A fresh backup as download, not stored in Nextcloud. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/backup/download')]
	public function download(int $companyId): Response {
		return $this->handle(function () use ($companyId) {
			$result = $this->backups->download($this->userId(), $companyId);
			$response = new StreamResponse($result['path']);
			$response->addHeader('Content-Type', 'application/zip');
			$response->addHeader('Content-Length', (string)$result['size']);
			$response->addHeader('Content-Disposition', 'attachment; filename="' . $result['name'] . '"');
			return $response;
		});
	}

	/** Checks a stored backup against its checksums. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/backup/{fileId}/verify', requirements: ['fileId' => '\d+'])]
	public function verify(int $companyId, int $fileId): Response {
		return $this->handle(fn () => $this->backups->verify($this->userId(), $companyId, $fileId));
	}

	/** What restoring the chosen backup (path in the user's files) would do. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore/check')]
	public function inspectRestore(string $path = ''): Response {
		return $this->handle(fn () => $this->backups->inspectRestore($this->userId(), $path));
	}

	/** Restores the chosen backup as a new company of the user. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore')]
	public function restore(string $path = ''): Response {
		return $this->handle(fn () => $this->backups->restore($this->userId(), $path));
	}
}
