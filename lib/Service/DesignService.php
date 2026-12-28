<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceLine;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\VatBreakdown;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;

/**
 * Invoice design of a company: layout, accent colour, logo and footer text.
 *
 * Nextcloud concept: IAppData is a storage area that belongs to the app, not
 * to a user. The logo lives there so that every member of the company can
 * render invoices with it, independent of whose files it came from.
 *
 * Finalized documents are not affected by later changes: their archived PDF
 * is kept as issued.
 */
class DesignService {
	use TTransactional;

	public const MAX_LOGO_BYTES = 1024 * 1024;
	private const LOGO_TYPES = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg'];

	private IAppData $appData;

	public function __construct(
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private InvoicePdfRenderer $renderer,
		private IRootFolder $rootFolder,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		IAppDataFactory $appDataFactory,
	) {
		$this->appData = $appDataFactory->get(Application::APP_ID);
	}

	/** @return array<string, mixed> design settings plus hasLogo, layouts and fonts */
	public function get(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		return self::settings($company) + [
			'hasLogo' => $this->logo($companyId) !== null,
			'layouts' => [...InvoicePdfRenderer::LAYOUTS, InvoicePdfRenderer::CUSTOM],
			'fonts' => InvoicePdfRenderer::FONTS,
		];
	}

	/** @param array<string, mixed> $input */
	public function update(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$settings = self::validate($input);
		$this->checkTemplate($this->companies->find($companyId), $settings);
		$this->atomic(function () use ($userId, $companyId, $settings): void {
			$company = $this->companies->find($companyId);
			$old = self::settings($company);
			$company->setPdfDesign(json_encode($settings, JSON_THROW_ON_ERROR));
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			// The template source can be long; the audit log keeps its hash
			$hash = static fn (array $x): array => ['customTemplate' => $x['customTemplate'] !== null ? hash('sha256', $x['customTemplate']) : null] + $x;
			$changes = AuditDiff::changes($hash($old), $hash($settings));
			if ($changes !== []) {
				$this->audit->record($companyId, $userId, 'company', $companyId, 'design', $changes);
			}
		}, $this->db);
		return $this->get($userId, $companyId);
	}

	/**
	 * Copies an image from the user's files into the app data.
	 *
	 * @param string $path path in the user's files, as returned by the file picker
	 */
	public function setLogoFromFile(string $userId, int $companyId, string $path): void {
		$this->access->requireOwner($userId, $companyId);
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (NotFoundException) {
			throw new ValidationException(['logo' => 'File not found']);
		}
		if (!$node instanceof File) {
			throw new ValidationException(['logo' => 'File not found']);
		}
		if ($node->getSize() > self::MAX_LOGO_BYTES) {
			throw new ValidationException(['logo' => 'The image must not be larger than 1 MB']);
		}
		$content = $node->getContent();
		$info = @getimagesizefromstring($content);
		if ($info === false || !isset(self::LOGO_TYPES[$info[2]])) {
			throw new ValidationException(['logo' => 'Only PNG and JPEG images are supported']);
		}
		$this->logoFolder()->newFile($this->logoName($companyId), $content);
		$this->atomic(fn () => $this->audit->record($companyId, $userId, 'company', $companyId, 'logo', [
			'sha256' => hash('sha256', $content), 'source' => $path,
		]), $this->db);
	}

	/**
	 * Logo of a company restored from a backup (BackupRestorer; access is
	 * checked there: the restoring user owns the new company).
	 *
	 * @param array{content: string, mime: string} $logo
	 */
	public function restoreLogo(int $companyId, array $logo): void {
		$info = @getimagesizefromstring($logo['content']);
		if ($info === false || !isset(self::LOGO_TYPES[$info[2]]) || strlen($logo['content']) > self::MAX_LOGO_BYTES) {
			throw new ValidationException(['logo' => 'Only PNG and JPEG images are supported']);
		}
		$this->logoFolder()->newFile($this->logoName($companyId), $logo['content']);
	}

	public function removeLogo(string $userId, int $companyId): void {
		$this->access->requireOwner($userId, $companyId);
		try {
			$this->logoFolder()->getFile($this->logoName($companyId))->delete();
		} catch (NotFoundException) {
			return;
		}
		$this->atomic(fn () => $this->audit->record($companyId, $userId, 'company', $companyId, 'logo', ['removed' => true]), $this->db);
	}

	/** The logo of a company that was deleted. */
	public function forgetLogo(int $companyId): void {
		try {
			$this->logoFolder()->getFile($this->logoName($companyId))->delete();
		} catch (NotFoundException) {
			// has none
		}
	}

	/** @return array{content: string, mime: string}|null */
	public function logo(int $companyId): ?array {
		try {
			$content = $this->logoFolder()->getFile($this->logoName($companyId))->getContent();
		} catch (NotFoundException) {
			return null;
		}
		$info = @getimagesizefromstring($content);
		if ($info === false || !isset(self::LOGO_TYPES[$info[2]])) {
			return null;
		}
		return ['content' => $content, 'mime' => self::LOGO_TYPES[$info[2]]];
	}

	/** Design options for InvoicePdfRenderer, logo embedded as data URI. */
	public function renderOptions(int $companyId, ?array $settings = null): array {
		$settings ??= self::settings($this->companies->find($companyId));
		$logo = $this->logo($companyId);
		return $settings + [
			'logo' => $logo !== null ? 'data:' . $logo['mime'] . ';base64,' . base64_encode($logo['content']) : null,
		];
	}

	/** PDF of a sample invoice with the given (unsaved) settings. */
	public function preview(string $userId, int $companyId, array $input): string {
		$this->access->requireMember($userId, $companyId);
		$settings = self::validate($input);
		$company = $this->companies->find($companyId);
		// A template is a program that can run for a long time; others than the owners only get the saved one
		if ($settings['customTemplate'] !== null && $settings['customTemplate'] !== self::settings($company)['customTemplate']) {
			$this->access->requireOwner($userId, $companyId);
		}
		$this->checkTemplate($company, $settings);
		return $this->renderer->render($this->sampleInvoice($company), $this->renderOptions($companyId, $settings));
	}

	/** @return array{layout: string, accent: string, logoPosition: string, footerText: ?string, customTemplate: ?string, font: string, tagline: ?string, qrCode: bool, foldMarks: bool} */
	public static function settings(Company $company): array {
		$stored = json_decode((string)$company->getPdfDesign(), true);
		$defaults = InvoicePdfRenderer::defaultDesign();
		$base = [
			'layout' => $defaults['layout'],
			'accent' => $defaults['accent'],
			'logoPosition' => $defaults['logoPosition'],
			'footerText' => null,
			'customTemplate' => null,
			'font' => $defaults['font'],
			'tagline' => null,
			'qrCode' => $defaults['qrCode'],
			'foldMarks' => $defaults['foldMarks'],
		];
		return is_array($stored) ? array_intersect_key($stored, $base) + $base : $base;
	}

	/** @param array<string, mixed> $input */
	private static function validate(array $input): array {
		$v = new Validator($input);
		$settings = [
			'layout' => (string)$v->oneOf('layout', [...InvoicePdfRenderer::LAYOUTS, InvoicePdfRenderer::CUSTOM], InvoicePdfRenderer::defaultDesign()['layout']),
			'accent' => (string)$v->string('accent', true, 7),
			'logoPosition' => (string)$v->oneOf('logoPosition', ['left', 'right'], 'right'),
			'footerText' => $v->string('footerText', false, 300),
			'customTemplate' => $v->string('customTemplate', false, InvoicePdfRenderer::MAX_CUSTOM_TEMPLATE),
			'font' => (string)$v->oneOf('font', InvoicePdfRenderer::FONTS, InvoicePdfRenderer::defaultDesign()['font']),
			'tagline' => $v->string('tagline', false, 100),
			'qrCode' => $v->bool('qrCode', true),
			'foldMarks' => $v->bool('foldMarks', true),
		];
		if ($settings['layout'] === InvoicePdfRenderer::CUSTOM && trim((string)$settings['customTemplate']) === '') {
			$v->addError('customTemplate', 'Enter a template or choose another layout');
		}
		if ($settings['accent'] !== '' && !InvoicePdfRenderer::isColor($settings['accent'])) {
			$v->addError('accent', 'Invalid colour');
		}
		$v->throwIfInvalid();
		$settings['accent'] = strtolower($settings['accent']);
		return $settings;
	}

	/**
	 * Renders the sample invoice with a custom template, so syntax and
	 * sandbox errors show up when saving.
	 *
	 * @param array<string, mixed> $settings validated
	 */
	private function checkTemplate(Company $company, array $settings): void {
		if ($settings['customTemplate'] !== null && trim($settings['customTemplate']) !== '') {
			$error = $this->renderer->checkCustomTemplate($settings['customTemplate'], $this->sampleInvoice($company));
			if ($error !== null) {
				throw new ValidationException(['customTemplate' => $error]);
			}
		}
	}

	private function sampleInvoice(Company $company): InvoiceData {
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		$currency = $company->getCurrency() ?: 'EUR';
		$small = (bool)$company->getSmallBusiness();
		$rate = '20';
		if (!$small && $this->countries->has($company->getCountryCode())) {
			$rate = $this->countries->get($company->getCountryCode())->getVatRates($today)[0]->rate;
		}
		[$category, $rate] = $small ? ['E', '0'] : ['S', $rate];
		$lines = [
			new InvoiceLine(1, 'Beratung', 'Konzeption und Abstimmung', '6', 'HUR', '95', '0', $category, $rate, Money::of('570.00', $currency)),
			new InvoiceLine(2, 'Umsetzung', null, '1', 'C62', '1200', '10', $category, $rate, Money::of('1080.00', $currency)),
		];
		$vat = new VatBreakdown($currency);
		foreach ($lines as $line) {
			$vat->addLine($line->vatCategory, $line->vatRate, $line->netAmount);
		}
		$note = $small && $this->countries->has($company->getCountryCode())
			? $this->countries->get($company->getCountryCode())->getSmallBusinessNote('de') : null;
		$taxes = array_map(static fn (array $g): array => $g + ['exemption' => $g['category'] === 'E' ? $note : null], $vat->getGroups());
		return new InvoiceData(
			type: 'invoice',
			number: 'RE-' . $today->format('Y') . '-0001',
			issueDate: $today,
			currency: $currency,
			language: 'de',
			seller: DocumentFinalizer::companySnapshot($company),
			buyer: ['name' => 'Beispiel GmbH', 'customer_number' => 'K-00001', 'street' => 'Musterstraße 1',
				'postal_code' => '1010', 'city' => 'Wien', 'country_code' => $company->getCountryCode() ?: 'AT'],
			lines: $lines,
			taxes: $taxes,
			netTotal: $vat->getNetTotal(),
			taxTotal: $vat->getTaxTotal(),
			grossTotal: $vat->getGrossTotal(),
			smallBusiness: $small,
			smallBusinessNote: $note,
			serviceDateFrom: $today,
			serviceDateTo: $today,
			dueDate: $today->modify('+14 days'),
			introText: 'Vielen Dank für Ihren Auftrag.',
		);
	}

	private function logoFolder(): ISimpleFolder {
		try {
			return $this->appData->getFolder('logos');
		} catch (NotFoundException) {
			return $this->appData->newFolder('logos');
		}
	}

	private function logoName(int $companyId): string {
		return 'company-' . $companyId;
	}
}
