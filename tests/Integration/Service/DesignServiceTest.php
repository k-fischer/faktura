<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\MemberService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class DesignServiceTest extends TestCase {
	private const USER = 'faktura-design-test';
	/** 2x2 red PNG */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMDAAAANHQEDasKb6QAAAABJRU5ErkJggg==';

	private DesignService $design;
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->design = Server::get(DesignService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
	}

	protected function tearDown(): void {
		$this->design->removeLogo(self::USER, $this->companyId);
		$db = Server::get(IDBConnection::class);
		foreach (['faktura_audit_log', 'faktura_company_users', 'faktura_number_ranges'] as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		foreach (['logo.png', 'not-an-image.png'] as $name) {
			if ($folder->nodeExists($name)) {
				$folder->get($name)->delete();
			}
		}
	}

	public function testDefaultsAndUpdate(): void {
		$settings = $this->design->get(self::USER, $this->companyId);
		self::assertSame('klar', $settings['layout']);
		self::assertSame('lato', $settings['font']);
		self::assertTrue($settings['qrCode']);
		self::assertTrue($settings['foldMarks']);
		self::assertFalse($settings['hasLogo']);

		$saved = $this->design->update(self::USER, $this->companyId, [
			'layout' => 'modern', 'accent' => '#0F7B6C', 'logoPosition' => 'left', 'footerText' => 'Geschäftsführer: Max Muster',
		]);
		self::assertSame('modern', $saved['layout']);
		self::assertSame('#0f7b6c', $saved['accent']);
		self::assertSame('Geschäftsführer: Max Muster', $saved['footerText']);

		$saved = $this->design->update(self::USER, $this->companyId, [
			'layout' => 'akzent', 'accent' => '#0f7b6c', 'font' => 'dejavu', 'tagline' => 'IT-Beratung', 'qrCode' => 'false', 'foldMarks' => false,
		]);
		self::assertSame(['akzent', 'dejavu', 'IT-Beratung', false, false], [$saved['layout'], $saved['font'], $saved['tagline'], $saved['qrCode'], $saved['foldMarks']]);
		$pdf = $this->design->preview(self::USER, $this->companyId, ['layout' => 'akzent', 'accent' => '#0f7b6c', 'font' => 'lato']);
		self::assertStringContainsString('Lato', $pdf);
	}

	public function testInvalidValuesAreRejected(): void {
		try {
			$this->design->update(self::USER, $this->companyId, ['layout' => 'fancy', 'accent' => 'red', 'logoPosition' => 'center', 'font' => 'comic']);
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['layout', 'logoPosition', 'font', 'accent'], array_keys($e->errors));
		}
	}

	public function testCustomTemplate(): void {
		try {
			$this->design->update(self::USER, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => '{{ seller.name|raw }}']);
			$this->fail('Expected sandbox error');
		} catch (ValidationException $e) {
			$this->assertStringContainsString('raw', $e->errors['customTemplate']);
		}
		$template = "{% extends '_base.html.twig' %}{% block styles %}h1 { color: {{ design.accent }}; }{% endblock %}";
		$saved = $this->design->update(self::USER, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => $template]);
		$this->assertSame('custom', $saved['layout']);
		$this->assertSame($template, $saved['customTemplate']);
		$pdf = $this->design->preview(self::USER, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => $template]);
		$this->assertStringStartsWith('%PDF', $pdf);

		$this->expectException(ValidationException::class);
		$this->design->update(self::USER, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => '']);
	}

	/** A template costs computing time and is the owner's business; others preview with the saved one. */
	public function testOnlyOwnerPreviewsNewTemplate(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}h1 { color: #112233; }{% endblock %}";
		$this->design->update(self::USER, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => $template]);
		$viewer = 'faktura-design-viewer';
		$users = Server::get(IUserManager::class);
		if (!$users->userExists($viewer)) {
			$users->createUser($viewer, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		Server::get(MemberService::class)->add(self::USER, $this->companyId, $viewer, 'viewer');

		self::assertStringStartsWith('%PDF', $this->design->preview($viewer, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => $template]));
		self::assertStringStartsWith('%PDF', $this->design->preview($viewer, $this->companyId, ['layout' => 'klar', 'accent' => '#112233']));
		$this->expectException(ForbiddenException::class);
		$this->design->preview($viewer, $this->companyId, ['layout' => 'custom', 'accent' => '#112233', 'customTemplate' => $template . '<p>x</p>']);
	}

	public function testOnlyOwnerChangesDesign(): void {
		$this->expectException(ForbiddenException::class);
		$this->design->update('someone-else', $this->companyId, ['accent' => '#000000']);
	}

	public function testLogoFromUserFilesIsUsedInPreview(): void {
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$folder->newFile('logo.png', base64_decode(self::PNG));
		$folder->newFile('not-an-image.png', 'hello');

		try {
			$this->design->setLogoFromFile(self::USER, $this->companyId, 'not-an-image.png');
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('logo', $e->errors);
		}

		$this->design->setLogoFromFile(self::USER, $this->companyId, '/logo.png');
		self::assertTrue($this->design->get(self::USER, $this->companyId)['hasLogo']);
		self::assertSame('image/png', $this->design->logo($this->companyId)['mime']);
		self::assertStringStartsWith('data:image/png;base64,', (string)$this->design->renderOptions($this->companyId)['logo']);

		$pdf = $this->design->preview(self::USER, $this->companyId, ['layout' => 'compact', 'accent' => '#123456']);
		self::assertStringStartsWith('%PDF-', $pdf);
		self::assertStringContainsString('/Subtype /Image', $pdf);
	}
}
