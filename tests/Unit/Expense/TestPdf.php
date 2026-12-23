<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Expense;

/** PDFs that need more room when they are unpacked. */
final class TestPdf {
	/** Compressed stream of a repeated text. */
	public static function bomb(string $unit, int $megabytes): string {
		$deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
		$stream = '';
		for ($i = 0; $i < $megabytes; $i++) {
			$stream .= deflate_add($deflate, str_repeat($unit, intdiv(1 << 20, strlen($unit))), ZLIB_NO_FLUSH);
		}
		return $stream . deflate_add($deflate, '', ZLIB_FINISH);
	}

	/**
	 * One page.
	 *
	 * @param list<string> $streams compressed page contents
	 */
	public static function page(array $streams, int $repeat = 1): string {
		$parts = implode(' ', array_map(static fn (int $i): string => ($i + 4) . ' 0 R', array_keys($streams))) . ' ';
		return self::build([
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Contents [' . str_repeat($parts, $repeat) . '] >>',
			...array_map(static fn (string $s): string => self::stream('/Filter /FlateDecode', $s), $streams),
		]);
	}

	/**
	 * Pages scanned with 300 dpi in colour (A4: 2480 x 3508), with recognised text and an e-invoice.
	 *
	 * @param string $type "/Type /XObject" or nothing, it is optional
	 */
	public static function scan(int $pages, string $type, string $xml): string {
		$image = self::stream($type . ' /Subtype /Image /Width 2480 /Height 3508 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode', self::bomb("\xff", 25));
		$objects = [
			'<< /Type /Catalog /Pages 2 0 R /Names << /EmbeddedFiles << /Names [(factur-x.xml) 3 0 R] >> >> >>',
			'',
			'<< /Type /Filespec /F (factur-x.xml) /EF << /F 4 0 R >> >>',
			'',
		];
		$kids = [];
		for ($i = 1; $i <= $pages; $i++) {
			$n = count($objects);
			array_push($objects, $image, self::stream('', "/Im$i Do BT /F1 12 Tf (Seite $i) Tj ET"),
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im' . $i . ' ' . ($n + 1) . ' 0 R >> >> /Contents ' . ($n + 2) . ' 0 R >>');
			$kids[] = ($n + 3) . ' 0 R';
		}
		$objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $pages >>";
		// Read after the images, like in files where the e-invoice was added later
		$objects[] = self::stream('/Type /EmbeddedFile /Filter /FlateDecode', (string)gzcompress($xml));
		$objects[2] = str_replace('4 0 R', count($objects) . ' 0 R', $objects[2]);
		$objects[3] = '<< >>';
		return self::build($objects);
	}

	private static function stream(string $dictionary, string $content): string {
		return '<< ' . $dictionary . ' /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
	}

	/** @param list<string> $objects the catalog first */
	private static function build(array $objects): string {
		$pdf = "%PDF-1.4\n";
		$xref = "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
		foreach ($objects as $i => $object) {
			$xref .= sprintf("%010d 00000 n \n", strlen($pdf));
			$pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
		}
		return $pdf . $xref . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF";
	}
}
