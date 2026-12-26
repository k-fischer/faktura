<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Controller;

use OCA\Faktura\Controller\McpController;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class McpControllerTest extends TestCase {
	/** The route is public for Nextcloud, so the app checks its own limit to groups. */
	public function testAppLimitedToGroups(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn (string $name): string => $name === 'Authorization' ? 'Bearer x' : '');
		$user = $this->createMock(IUser::class);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willReturn(true);
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::exactly(2))->method('isEnabledForUser')->with('faktura', $user)->willReturnOnConsecutiveCalls(false, true);
		// An empty body: with access the answer is a parse error
		$controller = new McpController($request, (new \ReflectionClass(McpServer::class))->newInstanceWithoutConstructor(), new McpSettings($config), $session, $apps);
		self::assertSame(403, $controller->post()->getStatus());
		self::assertSame(400, $controller->post()->getStatus());
	}
}
