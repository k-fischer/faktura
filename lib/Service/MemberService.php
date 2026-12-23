<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;

/**
 * Members of a company: existing Nextcloud users with the role "owner" or
 * "member". Owners manage members; every member can leave. A company always
 * keeps at least one owner, and the user holding the file archive stays an
 * owner until the archive is handed to someone else.
 */
class MemberService {
	use TTransactional;

	public const ROLES = [CompanyAccess::ROLE_OWNER, CompanyAccess::ROLE_MEMBER, CompanyAccess::ROLE_VIEWER];

	public function __construct(
		private CompanyUserMapper $memberships,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private IUserManager $users,
		private IGroupManager $groups,
		private INotificationManager $notifications,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/** @return list<array{userId: string, displayName: string, role: string, archive: bool, createdAt: int}> */
	public function list(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$archiveUser = $this->companies->find($companyId)->getArchiveUserId();
		return array_map(fn (CompanyUser $m): array => [
			'userId' => $m->getUserId(),
			'displayName' => $this->users->getDisplayName($m->getUserId()) ?? $m->getUserId(),
			'role' => $m->getRole(),
			'archive' => $m->getUserId() === $archiveUser,
			'createdAt' => $m->getCreatedAt(),
		], $this->memberships->findByCompany($companyId));
	}

	public function add(string $userId, int $companyId, string $memberId, string $role): array {
		$this->access->requireOwner($userId, $companyId);
		self::checkRole($role);
		if (!$this->users->userExists($memberId)) {
			throw new ValidationException(['userId' => 'Unknown user']);
		}
		$this->atomic(function () use ($userId, $companyId, $memberId, $role): void {
			try {
				$this->memberships->findMembership($companyId, $memberId);
				throw new ValidationException(['userId' => 'Already a member']);
			} catch (DoesNotExistException) {
			}
			$membership = new CompanyUser();
			$membership->setCompanyId($companyId);
			$membership->setUserId($memberId);
			$membership->setRole($role);
			$membership->setCreatedAt($this->time->getTime());
			$this->memberships->insert($membership);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'member_add', ['user' => $memberId, 'role' => $role]);
		}, $this->db);
		$this->notify($userId, $companyId, $memberId);
		return $this->list($userId, $companyId);
	}

	public function setRole(string $userId, int $companyId, string $memberId, string $role): array {
		$this->access->requireOwner($userId, $companyId);
		self::checkRole($role);
		$this->atomic(function () use ($userId, $companyId, $memberId, $role): void {
			$membership = $this->find($companyId, $memberId);
			if ($membership->getRole() === $role) {
				return;
			}
			if ($role !== CompanyAccess::ROLE_OWNER) {
				$this->requireOtherOwner($companyId, $memberId);
			}
			$membership->setRole($role);
			$this->memberships->update($membership);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'member_role', ['user' => $memberId, 'role' => $role]);
		}, $this->db);
		return $this->list($userId, $companyId);
	}

	/** Removes a member; members may remove themselves. */
	public function remove(string $userId, int $companyId, string $memberId): void {
		if ($memberId === $userId) {
			$this->access->requireMember($userId, $companyId);
		} else {
			$this->access->requireOwner($userId, $companyId);
		}
		$this->atomic(function () use ($userId, $companyId, $memberId): void {
			$membership = $this->find($companyId, $memberId);
			if ($membership->getRole() === CompanyAccess::ROLE_OWNER) {
				$this->requireOtherOwner($companyId, $memberId);
			}
			$this->memberships->delete($membership);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'member_remove', ['user' => $memberId]);
		}, $this->db);
	}

	/**
	 * Takes over the file archive. Files already archived stay where they
	 * are (and keep their links); new files go to the new holder. Owners can
	 * only take it over themselves: it fills that person's files and quota.
	 */
	public function setArchiveUser(string $userId, int $companyId, string $memberId): array {
		$this->access->requireOwner($userId, $companyId);
		if ($memberId !== $userId) {
			throw new ForbiddenException('Only the person themselves can take over the file archive');
		}
		$this->atomic(function () use ($userId, $companyId): void {
			$this->moveArchive($companyId, $userId, $userId);
		}, $this->db);
		return $this->list($userId, $companyId);
	}

	/**
	 * occ faktura:archive-user: gives the archive to a user and makes them an
	 * owner if they are not. For administrators, e.g. when the account of the
	 * only owner was deleted.
	 */
	public function appointArchiveUser(int $companyId, string $memberId): void {
		$this->atomic(function () use ($companyId, $memberId): void {
			$this->audit->lock($companyId);
			try {
				$membership = $this->memberships->findMembership($companyId, $memberId);
			} catch (DoesNotExistException) {
				$membership = new CompanyUser();
				$membership->setCompanyId($companyId);
				$membership->setUserId($memberId);
				$membership->setCreatedAt($this->time->getTime());
			}
			if ($membership->getRole() !== CompanyAccess::ROLE_OWNER) {
				$isNew = $membership->getId() === null;
				$membership->setRole(CompanyAccess::ROLE_OWNER);
				$isNew ? $this->memberships->insert($membership) : $this->memberships->update($membership);
				$this->audit->record($companyId, null, 'company', $companyId, $isNew ? 'member_add' : 'member_role', ['user' => $memberId, 'role' => CompanyAccess::ROLE_OWNER, 'by' => 'occ']);
			}
			$this->moveArchive($companyId, $memberId, null);
		}, $this->db);
	}

	private function moveArchive(int $companyId, string $memberId, ?string $actor): void {
		$company = $this->companies->find($companyId);
		$previous = $company->getArchiveUserId();
		$company->setArchiveUserId($memberId);
		$company->setUpdatedAt($this->time->getTime());
		$this->companies->update($company);
		$this->audit->record($companyId, $actor, 'company', $companyId, 'archive_user', ['from' => $previous, 'to' => $memberId]);
	}

	/**
	 * Who has to know when the archive or the backup has a problem: its
	 * holder; without one the other owners; without owners the administrators.
	 *
	 * @return list<string>
	 */
	public function responsibleUsers(Company $company): array {
		$holder = (string)$company->getArchiveUserId();
		if ($holder !== '' && $this->users->userExists($holder)) {
			return [$holder];
		}
		$owners = [];
		foreach ($this->memberships->findByCompany((int)$company->getId()) as $m) {
			if ($m->getRole() === CompanyAccess::ROLE_OWNER && $m->getUserId() !== $holder) {
				$owners[] = $m->getUserId();
			}
		}
		return $owners !== [] ? $owners
			: array_map(static fn (IUser $u): string => $u->getUID(), array_values($this->groups->get('admin')?->getUsers() ?? []));
	}

	/**
	 * Called when a Nextcloud user is deleted: drops the memberships. The
	 * company data stays; files in the deleted user's folder are gone, which
	 * is why the archive user cannot leave a company (see docs). If it was
	 * the archive user, someone has to take over: the deleted account itself
	 * can no longer be told.
	 */
	public function removeDeletedUser(string $deletedUserId): void {
		$memberships = $this->memberships->findByUser($deletedUserId);
		$this->atomic(function () use ($deletedUserId, $memberships): void {
			foreach ($memberships as $membership) {
				$this->memberships->delete($membership);
				$this->audit->record($membership->getCompanyId(), null, 'company', $membership->getCompanyId(), 'member_remove', ['user' => $deletedUserId, 'reason' => 'user_deleted']);
			}
		}, $this->db);
		foreach ($memberships as $membership) {
			$company = $this->companies->find($membership->getCompanyId());
			if ($company->getArchiveUserId() !== $deletedUserId) {
				continue;
			}
			$owners = array_map(static fn (CompanyUser $m): string => $m->getUserId(), array_filter(
				$this->memberships->findByCompany($company->getId()), static fn (CompanyUser $m): bool => $m->getRole() === CompanyAccess::ROLE_OWNER,
			));
			foreach ($this->responsibleUsers($company) as $userId) {
				$this->send($userId, $company->getId(), 'archive_user_deleted', [
					'company' => $company->getName(), 'id' => $company->getId(), 'user' => $deletedUserId, 'owner' => in_array($userId, $owners, true),
				]);
			}
		}
	}

	private function find(int $companyId, string $memberId): CompanyUser {
		try {
			return $this->memberships->findMembership($companyId, $memberId);
		} catch (DoesNotExistException) {
			throw new ValidationException(['userId' => 'Not a member']);
		}
	}

	private function requireOtherOwner(int $companyId, string $memberId): void {
		if ($this->companies->find($companyId)->getArchiveUserId() === $memberId) {
			throw new FinalizationException('archive', 'This user holds the file archive. Another owner has to take it over under Members first.');
		}
		foreach ($this->memberships->findByCompany($companyId) as $other) {
			if ($other->getUserId() !== $memberId && $other->getRole() === CompanyAccess::ROLE_OWNER) {
				return;
			}
		}
		throw new FinalizationException('owner', 'A company needs at least one owner.');
	}

	private static function checkRole(string $role): void {
		if (!in_array($role, self::ROLES, true)) {
			throw new ValidationException(['role' => 'Invalid value']);
		}
	}

	private function notify(string $byUserId, int $companyId, string $memberId): void {
		$this->send($memberId, $companyId, 'member_added', ['company' => $this->companies->find($companyId)->getName(), 'by' => $byUserId]);
	}

	/** @param array<string, mixed> $parameters */
	private function send(string $userId, int $companyId, string $subject, array $parameters): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($userId)
			->setDateTime(new \DateTime('@' . $this->time->getTime()))
			->setObject('company', (string)$companyId)
			->setSubject($subject, $parameters);
		$this->notifications->notify($notification);
	}
}
