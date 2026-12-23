<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\InboxService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Receipt inbox: mailboxes and folders checked for incoming invoices. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class InboxController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private InboxService $inbox,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/inbox-sources')]
	public function index(int $companyId): Response {
		return $this->handle(fn () => $this->inbox->list($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/inbox-defaults/{type}')]
	public function defaults(int $companyId, string $type): Response {
		return $this->handle(fn () => $this->inbox->defaults($this->userId(), $companyId, $type));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/inbox-sources')]
	public function create(int $companyId): Response {
		return $this->handle(fn () => $this->inbox->create($this->userId(), $companyId, $this->request->getParams()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/inbox-sources/{id}')]
	public function update(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->inbox->update($this->userId(), $companyId, $id, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/inbox-sources/{id}')]
	public function destroy(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->inbox->delete($this->userId(), $companyId, $id);
			return [];
		});
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/inbox-sources/{id}/run')]
	public function run(int $companyId, int $id, bool $rescan = false): Response {
		return $this->handle(fn () => $this->inbox->runNow($this->userId(), $companyId, $id, $rescan));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/inbox-sources/{id}/items')]
	public function items(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->inbox->items($this->userId(), $companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/inbox-test')]
	public function test(int $companyId, array $settings = [], #[\SensitiveParameter] string $password = '', ?int $id = null): Response {
		return $this->handle(fn () => $this->inbox->testMailbox($this->userId(), $companyId, $settings, $password, $id ?: null));
	}
}
