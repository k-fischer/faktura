<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Multi-tenancy guard. Every request that touches company data goes through
 * here first; mappers then filter by company_id.
 *
 * Roles: "owner" may change company settings and members, "member" may work
 * with documents and master data, "viewer" (e.g. the tax advisor) may only
 * read: lists, documents, PDFs, payments and reminders.
 */
class CompanyAccess {
	public const ROLE_OWNER = 'owner';
	public const ROLE_MEMBER = 'member';
	public const ROLE_VIEWER = 'viewer';

	public function __construct(
		private CompanyUserMapper $memberships,
	) {
	}

	/** @throws ForbiddenException */
	public function requireMember(string $userId, int $companyId): CompanyUser {
		try {
			return $this->memberships->findMembership($companyId, $userId);
		} catch (DoesNotExistException) {
			// Same answer for "does not exist" and "not yours": no id probing
			throw new ForbiddenException('No access to this company');
		}
	}

	/**
	 * Owners and members; everything that creates or changes data.
	 *
	 * @throws ForbiddenException
	 */
	public function requireEditor(string $userId, int $companyId): CompanyUser {
		$membership = $this->requireMember($userId, $companyId);
		// An unknown role, like one from a restored backup, may only read
		if (!in_array($membership->getRole(), [self::ROLE_OWNER, self::ROLE_MEMBER], true)) {
			throw new ForbiddenException('Read-only access');
		}
		return $membership;
	}

	/** @throws ForbiddenException */
	public function requireOwner(string $userId, int $companyId): CompanyUser {
		$membership = $this->requireMember($userId, $companyId);
		if ($membership->getRole() !== self::ROLE_OWNER) {
			throw new ForbiddenException('Only owners may change company settings');
		}
		return $membership;
	}
}
