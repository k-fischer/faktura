<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\MemberService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Members of a company (Nextcloud users with a role). */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class MemberController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private MemberService $members,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/members')]
	public function index(int $companyId): Response {
		return $this->handle(fn () => $this->members->list($this->userId(), $companyId));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/members')]
	public function create(int $companyId, string $userId = '', string $role = 'member'): Response {
		return $this->handle(fn () => $this->members->add($this->userId(), $companyId, $userId, $role), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/members/{memberId}')]
	public function update(int $companyId, string $memberId, string $role = '', bool $archive = false): Response {
		return $this->handle(fn () => $archive
			? $this->members->setArchiveUser($this->userId(), $companyId, $memberId)
			: $this->members->setRole($this->userId(), $companyId, $memberId, $role));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/members/{memberId}')]
	public function destroy(int $companyId, string $memberId): Response {
		return $this->handle(function () use ($companyId, $memberId): array {
			$this->members->remove($this->userId(), $companyId, $memberId);
			return ['removed' => $memberId];
		});
	}
}
