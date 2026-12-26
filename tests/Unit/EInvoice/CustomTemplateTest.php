<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\Country\CountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Vendor\Dompdf\Exception as DompdfException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomTemplateTest extends TestCase {
	private InvoicePdfRenderer $renderer;

	protected function setUp(): void {
		$this->renderer = new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries());
	}

	public function testExtendsBaseAndOverridesBlocks(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}h1 { color: #ff0000; }{% endblock %}"
			. '{% block logo %}<div class="my-head">{{ seller.name|upper }}</div>{% endblock %}';
		$this->assertNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
		$html = $this->renderer->renderHtml(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => $template]);
		$this->assertStringContainsString('h1 { color: #ff0000; }', $html);
		$this->assertStringContainsString('<div class="my-head">', $html);
		// Mandatory content of the base template is still there
		$this->assertStringContainsString(InvoiceFixtures::invoice()->number, $html);
	}

	public function testDunningUsesCustomTemplate(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}.custom-marker {}{% endblock %}";
		$this->assertNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
	}

	/** @return array<string, array{string}> */
	public static function forbidden(): array {
		return [
			'raw filter' => ['{{ seller.name|raw }}'],
			'include' => ["{% include '_base.html.twig' %}"],
			'source function' => ["{{ source('_base.html.twig') }}"],
			'range' => ['{% for i in 1..1000000000 %}x{% endfor %}'],
			'template source not visible' => ['{{ design.customTemplate }}'],
			'syntax error' => ['{% if %}'],
		];
	}

	#[DataProvider('forbidden')]
	public function testSandboxRejects(string $template): void {
		$this->assertNotNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
	}

	public function testSizeLimit(): void {
		$this->assertNotNull($this->renderer->checkCustomTemplate(str_repeat('x', InvoicePdfRenderer::MAX_CUSTOM_TEMPLATE + 1), InvoiceFixtures::invoice()));
	}

	/** All companies share the font cache; a template's own fonts must not end up in it. */
	public function testFontsOfATemplateStayInItsOwnPdf(): void {
		$font = base64_encode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/fonts/Lato-Regular.ttf'));
		$template = '<html><head><style>@font-face { font-family: "DejaVu Sans"; font-weight: normal; font-style: normal;'
			. ' src: url("data:font/ttf;base64,' . $font . '"); }</style></head><body style="font-family: \'DejaVu Sans\'">x</body></html>';
		$cache = sys_get_temp_dir() . '/faktura-test-fonts-' . bin2hex(random_bytes(4));
		$renderer = new InvoicePdfRenderer($cache, InvoiceFixtures::countries());

		$own = $renderer->render(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => $template]);
		$this->assertStringContainsString('Lato-Regular', $own);
		$this->assertSame([], glob($cache . '/*', GLOB_ONLYDIR), 'temporary folder is removed');

		$other = (new InvoicePdfRenderer($cache, InvoiceFixtures::countries()))->render(InvoiceFixtures::invoice(), ['layout' => 'classic', 'font' => 'dejavu']);
		$this->assertMatchesRegularExpression('#/BaseFont /\w+\+DejaVuSans\b#', $other);
		$this->assertStringNotContainsString('Lato', $other);
	}

	/** Recurring invoices and reminders create many PDFs in one process. */
	public function testFontOfATemplateIsThereInEveryPdf(): void {
		$font = base64_encode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/fonts/Lato-Regular.ttf'));
		$template = '<html><head><style>@font-face { font-family: "Own"; src: url("data:font/ttf;base64,' . $font . '"); }</style></head>'
			. '<body style="font-family: Own">x <b>y</b></body></html>';
		foreach ([1, 2] as $_) {
			$this->assertStringContainsString('Lato-Regular', $this->renderer->render(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => $template]));
		}
	}

	/** The lock and the "ready" mark are about the shared font files only, those must not be deleted either. */
	public function testAnOwnTemplateLeavesTheSharedFontsAlone(): void {
		$cache = sys_get_temp_dir() . '/faktura-test-fonts-' . bin2hex(random_bytes(4));
		mkdir($cache);
		file_put_contents($cache . '/installed-fonts.json', '{}');
		$design = ['layout' => 'custom', 'font' => 'lato', 'customTemplate' => "{% extends '_base.html.twig' %}"];
		$this->assertStringContainsString('Lato-Regular', (new InvoicePdfRenderer($cache, InvoiceFixtures::countries()))->render(InvoiceFixtures::invoice(), $design));
		$this->assertSame([$cache . '/installed-fonts.json'], glob($cache . '/*'));
		$this->assertSame('{}', file_get_contents($cache . '/installed-fonts.json'));
	}

	/** dompdf remembers where it has put an image; after an error that directory is gone. */
	public function testAFailedPdfDoesNotCostTheNextOneItsLogo(): void {
		$image = imagecreatetruecolor(40, 20);
		ob_start();
		imagepng($image);
		$logo = 'data:image/png;base64,' . base64_encode((string)ob_get_clean());
		$design = ['layout' => 'classic', 'logo' => $logo];
		$expected = substr_count($this->renderer->render(InvoiceFixtures::invoice(), $design), '/Subtype /Image');
		$this->assertGreaterThan(0, $expected);
		$this->assertLessThan($expected, substr_count($this->renderer->render(InvoiceFixtures::invoice(), ['layout' => 'classic']), '/Subtype /Image'));

		$broken = '<html><body><img src="{{ design.logo }}"><table><tr style="display: inline-block"><td>x</td></tr></table></body></html>';
		try {
			$this->renderer->render(InvoiceFixtures::invoice(), ['layout' => 'custom', 'logo' => $logo, 'customTemplate' => $broken]);
			$this->fail('The template has to fail for this test');
		} catch (DompdfException) {
		}
		$this->assertSame($expected, substr_count($this->renderer->render(InvoiceFixtures::invoice(), $design), '/Subtype /Image'));
	}

	public function testDirectoriesOfProcessesThatWereEndedAreRemoved(): void {
		$cache = sys_get_temp_dir() . '/faktura-test-fonts-' . bin2hex(random_bytes(4));
		foreach (['old' => time() - 90000, 'new' => time() - 60] as $name => $time) {
			mkdir($cache . '/' . $name, 0770, true);
			file_put_contents($cache . '/' . $name . '/font.ttf', 'x');
			touch($cache . '/' . $name, $time);
		}
		(new InvoicePdfRenderer($cache, InvoiceFixtures::countries()))->render(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => '<html><body>x</body></html>']);
		$this->assertSame([$cache . '/new'], glob($cache . '/*'));
	}

	/** Nested loops in a template could keep PHP busy for hours. */
	public function testCustomTemplatesHaveATimeLimit(): void {
		$limits = [];
		// Asked for the label of the VAT ID while an invoice is rendered
		$modules = (function () use (&$limits): iterable {
			$module = $this->createMock(CountryModule::class);
			$module->method('getCode')->willReturn('AT');
			$module->method('getVatIdLabel')->willReturnCallback(static function () use (&$limits): string {
				$limits[] = (int)ini_get('max_execution_time');
				return 'UID';
			});
			yield $module;
		})->call($this);
		$renderer = new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', new CountryRegistry($modules));
		$custom = "{% extends '_base.html.twig' %}";
		$before = (int)ini_get('max_execution_time');
		$renderer->render(InvoiceFixtures::invoice(), ['layout' => 'klar']);
		$renderer->render(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => $custom]);
		$renderer->checkCustomTemplate($custom, InvoiceFixtures::invoice());
		$this->assertSame([$before, InvoicePdfRenderer::MAX_CUSTOM_SECONDS, InvoicePdfRenderer::MAX_CUSTOM_SECONDS], $limits);
		$this->assertSame($before, (int)ini_get('max_execution_time'));
	}

	public function testEmptyCustomFallsBackToClassic(): void {
		$html = $this->renderer->renderHtml(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => '  ']);
		$this->assertStringContainsString(InvoiceFixtures::invoice()->number, $html);
	}
}
