<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Service;

use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Service\CompanyAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CompanyAccessTest extends TestCase {
	#[DataProvider('roles')]
	public function testOnlyKnownRolesMayWrite(string $role, bool $mayWrite): void {
		$membership = new CompanyUser();
		$membership->setRole($role);
		$memberships = $this->createMock(CompanyUserMapper::class);
		$memberships->method('findMembership')->willReturn($membership);
		$access = new CompanyAccess($memberships);
		self::assertSame($membership, $access->requireMember('anna', 1));
		if (!$mayWrite) {
			$this->expectException(ForbiddenException::class);
		}
		self::assertSame($membership, $access->requireEditor('anna', 1));
	}

	/** @return array<string, array{string, bool}> */
	public static function roles(): array {
		return ['owner' => ['owner', true], 'member' => ['member', true], 'viewer' => ['viewer', false], 'unknown' => ['Viewer', false], 'empty' => ['', false]];
	}
}
