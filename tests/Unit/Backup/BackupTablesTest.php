<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Backup;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Backup\BackupWriter;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\TestCase;

final class BackupTablesTest extends TestCase {
	/** A table added by a migration must be in the backup, or data would be lost. */
	public function testEveryTableOfTheAppIsBackedUp(): void {
		$tables = [];
		foreach (glob(__DIR__ . '/../../../lib/Migration/*.php') ?: [] as $file) {
			preg_match_all("/createTable\\('([a-z_]+)'\\)/", (string)file_get_contents($file), $m);
			array_push($tables, ...$m[1]);
		}
		$tables = array_values(array_unique($tables));
		sort($tables);
		$backedUp = array_keys(BackupTables::TABLES);
		sort($backedUp);
		self::assertNotEmpty($tables);
		self::assertSame($tables, $backedUp);
	}

	public function testEntitiesKnowTheSpecialColumns(): void {
		foreach (BackupTables::TABLES as $table => $class) {
			self::assertTrue(is_subclass_of($class, Entity::class), $class);
			$entity = new $class();
			$columns = array_map(static fn (string $p) => $entity->propertyToColumn($p), array_keys($entity->getFieldTypes()));
			foreach ([...(BackupTables::REDACTED[$table] ?? []), ...(BackupTables::FILE_COLUMNS[$table] ?? [])] as $column) {
				self::assertContains($column, $columns, $table . '.' . $column);
			}
		}
	}

	public function testTypedValues(): void {
		self::assertSame(42, BackupWriter::typed('42', 'integer'));
		self::assertTrue(BackupWriter::typed('1', 'boolean'));
		self::assertTrue(BackupWriter::typed(true, 'boolean'));
		self::assertFalse(BackupWriter::typed('0', 'boolean'));
		self::assertFalse(BackupWriter::typed('f', 'boolean'));
		self::assertSame('1010', BackupWriter::typed('1010', 'string'));
		self::assertNull(BackupWriter::typed(null, 'integer'));
	}

	public function testCsvCellsDoNotRunAsFormulas(): void {
		self::assertSame("'=HYPERLINK(\"x\")", BackupWriter::csvCell('=HYPERLINK("x")'));
		self::assertSame("'@SUM(A1)", BackupWriter::csvCell('@SUM(A1)'));
		self::assertSame('-12', BackupWriter::csvCell('-12'));
		self::assertSame('-5', BackupWriter::csvCell(-5));
		self::assertSame('1', BackupWriter::csvCell(true));
		self::assertSame('', BackupWriter::csvCell(null));
		self::assertSame('Wien', BackupWriter::csvCell('Wien'));
	}
}
