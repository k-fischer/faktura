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

	/** Many objects in one compressed stream. */
	public static function objectStream(int $count, string $object, string $type = 'ObjStm'): string {
		$index = '';
		for ($i = 0; $i < $count; $i++) {
			$index .= ($i + 10) . ' ' . $i * strlen($object) . ' ';
		}
		return self::build(['<< /Type /Catalog >>', self::stream("/Type /$type /N $count /First " . strlen($index) . ' /Filter /FlateDecode', (string)gzcompress($index . str_repeat($object, $count)))]);
	}

	/** One object with a list of numbers. */
	public static function values(int $count): string {
		return self::build(['<< /Type /Catalog >>', '[' . str_repeat('0 ', $count) . ']']);
	}

	/** Compressed list of objects ("cross-reference stream") with one byte for each. */
	public static function objectList(int $count): string {
		$pdf = "%PDF-1.5\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
		return $pdf . "2 0 obj\n" . self::stream("/Type /XRef /W [0 1 0] /Size $count /Root 1 0 R /Filter /FlateDecode", (string)gzcompress(str_repeat("\2", $count)))
			. "\nendobj\nstartxref\n" . strlen($pdf) . "\n%%EOF";
	}

	/** Table of objects that are not in the file. */
	public static function objectTable(int $count): string {
		$pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
		return $pdf . "xref\n0 $count\n" . str_repeat("9 0 n\n", $count) . "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF";
	}

	/** A table for every change of the file, each naming the one before. */
	public static function changes(int $count): string {
		$pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
		$previous = 0;
		for ($i = 0; $i < $count; $i++) {
			$at = strlen($pdf);
			$pdf .= "xref\n1 1\n0000000009 00000 n \ntrailer\n<< /Size 2 /Root 1 0 R" . ($previous > 0 ? " /Prev $previous" : '') . " >>\n";
			$previous = $at;
		}
		return $pdf . "startxref\n$previous\n%%EOF";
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
