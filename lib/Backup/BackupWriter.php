<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use LogicException;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\LockService;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\ServerVersion;
use RuntimeException;
use ZipArchive;

/**
 * Writes the backup ZIP of one company into a temporary file (format in
 * docs/backup.md):
 *
 *   manifest.json        format, versions, company, row counts, SHA-256 of every entry
 *   README.txt           what is where
 *   data/<table>.json    all rows of the company, columns as in the database
 *   csv/<table>.csv      the same rows for spreadsheets (";", UTF-8)
 *   files/…              PDFs, e-invoice XML and receipts, path as in Nextcloud
 *   files.json           which row points to which file
 *
 * Amounts stay as stored: integer cents (…_total, net_amount, …) and
 * quantities/rates/percentages ×1,000,000 (…_e6).
 */
class BackupWriter {
	use TTransactional;

	public const FORMAT = 'faktura-backup';
	public const FORMAT_VERSION = 1;

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private DocumentExportService $archive,
		private DesignService $design,
		private ITempManager $temp,
		private IAppManager $apps,
		private ServerVersion $serverVersion,
		private ITimeFactory $time,
		private LockService $locks,
	) {
	}

	/**
	 * @return array{path: string, sha256: string, size: int, rows: int, files: int, missingFiles: int}
	 */
	public function write(int $companyId, ?string $userId): array {
		$company = $this->companies->find($companyId);
		$zipPath = $this->tempFile('.zip');
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException('Cannot create the ZIP file');
		}
		$hashes = [];
		$tables = [];
		$fileRefs = [];
		$rowCount = 0;

		// Not within the snapshot: SQLite refuses a write there as soon as somebody else has written
		$this->locks->renew();
		$dumps = $this->snapshot(function () use ($companyId): array {
			$dumps = [];
			foreach (BackupTables::TABLES as $table => $entityClass) {
				$dumps[$table] = $this->dumpTable($table, $entityClass, $companyId);
			}
			return $dumps;
		});
		foreach ($dumps as $table => [$jsonPath, $csvPath, $rows, $refs]) {
			$this->locks->renew();
			$short = BackupTables::shortName($table);
			$rowCount += $rows;
			foreach ($refs as $fileId => $list) {
				$fileRefs[$fileId] = array_merge($fileRefs[$fileId] ?? [], $list);
			}
			$this->add($zip, $hashes, 'data/' . $short . '.json', $jsonPath);
			$this->add($zip, $hashes, 'csv/' . $short . '.csv', $csvPath);
			$tables[$table] = ['rows' => $rows, 'json' => 'data/' . $short . '.json', 'csv' => 'csv/' . $short . '.csv'];
		}

		[$files, $missing] = $this->addFiles($zip, $hashes, $companyId, $fileRefs, $this->attachedFiles($companyId, $fileRefs));
		$logo = $this->design->logo($companyId);
		if ($logo !== null) {
			$name = 'files/_logo/logo.' . ($logo['mime'] === 'image/png' ? 'png' : 'jpg');
			$zip->addFromString($name, $logo['content']);
			$hashes[$name] = hash('sha256', $logo['content']);
		}
		$index = json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$zip->addFromString('files.json', $index);
		$hashes['files.json'] = hash('sha256', $index);

		$readme = self::readme();
		$zip->addFromString('README.txt', $readme);
		$hashes['README.txt'] = hash('sha256', $readme);

		$redacted = [];
		foreach (BackupTables::REDACTED as $table => $columns) {
			foreach ($columns as $column) {
				$redacted[] = $table . '.' . $column;
			}
		}
		ksort($hashes);
		$manifest = [
			'format' => self::FORMAT,
			'formatVersion' => self::FORMAT_VERSION,
			'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $this->time->getTime()),
			'createdBy' => $userId,
			'app' => ['id' => Application::APP_ID, 'version' => $this->apps->getAppVersion(Application::APP_ID)],
			'nextcloud' => $this->serverVersion->getVersionString(),
			'company' => ['id' => $companyId, 'name' => $company->getName(), 'countryCode' => $company->getCountryCode()],
			'amounts' => 'Amounts in cents of the currency; columns ending in _e6 are scaled by 1,000,000.',
			'tables' => $tables,
			'files' => count($files) - $missing,
			'missingFiles' => $missing,
			'redacted' => $redacted,
			'sha256' => $hashes,
		];
		$zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		if (!$zip->close()) {
			throw new RuntimeException('Cannot write the ZIP file');
		}
		return [
			'path' => $zipPath,
			'sha256' => (string)hash_file('sha256', $zipPath),
			'size' => (int)filesize($zipPath),
			'rows' => $rowCount,
			'files' => count($files) - $missing,
			'missingFiles' => $missing,
		];
	}

	/**
	 * Runs $read on one state of the database. Otherwise an invoice finalized
	 * between two tables would be in the backup without its taxes, its audit
	 * entry or the step of the number range. A snapshot blocks nobody, unlike
	 * the company lock. Nextcloud sets READ COMMITTED for the connection,
	 * where every query sees a newer state; SQLite has one state per
	 * transaction anyway.
	 *
	 * @template T
	 * @param callable(): T $read
	 * @return T
	 */
	private function snapshot(callable $read): mixed {
		$level = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
		$provider = $this->db->getDatabaseProvider();
		if ($this->db->inTransaction()) {
			throw new LogicException('A backup needs its own transaction');
		}
		if ($provider === IDBConnection::PLATFORM_MYSQL) {
			// Applies to the next transaction only
			$this->db->executeStatement($level);
		}
		return $this->atomic(function () use ($read, $provider, $level): mixed {
			if ($provider === IDBConnection::PLATFORM_POSTGRES) {
				$this->db->executeStatement($level);
			}
			return $read();
		}, $this->db);
	}

	/**
	 * Writes the rows of one table as JSON and CSV into temporary files.
	 *
	 * @param class-string<Entity> $entityClass
	 * @return array{0: string, 1: string, 2: int, 3: array<int, list<string>>} json, csv, rows, file id => references
	 */
	private function dumpTable(string $table, string $entityClass, int $companyId): array {
		$types = [];
		$entity = new $entityClass();
		foreach ($entity->getFieldTypes() as $property => $type) {
			$types[$entity->propertyToColumn($property)] = $type;
		}
		$redacted = BackupTables::REDACTED[$table] ?? [];
		$fileColumns = BackupTables::FILE_COLUMNS[$table] ?? [];

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($table)
			->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();

		$jsonPath = $this->tempFile('.json');
		$csvPath = $this->tempFile('.csv');
		$json = fopen($jsonPath, 'w');
		$csv = fopen($csvPath, 'w');
		if ($json === false || $csv === false) {
			throw new RuntimeException('Cannot write temporary files');
		}
		fwrite($json, "[\n");
		fwrite($csv, "\u{FEFF}");
		$columns = array_keys($types);
		$rows = 0;
		$refs = [];
		while (($raw = $result->fetch()) !== false) {
			$row = [];
			foreach ($raw as $column => $value) {
				$column = strtolower((string)$column);
				$row[$column] = in_array($column, $redacted, true) ? null : self::typed($value, $types[$column] ?? null);
			}
			if ($rows === 0) {
				// Columns the entity does not know (yet) are kept too
				$columns = array_values(array_unique(array_merge($columns, array_keys($row))));
				fputcsv($csv, $columns, ';', '"', '');
			}
			foreach ($fileColumns as $column) {
				if (($row[$column] ?? null) !== null) {
					$refs[(int)$row[$column]][] = $table . '#' . $row['id'] . '.' . $column;
				}
			}
			fwrite($json, ($rows > 0 ? ",\n" : '') . json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
			fputcsv($csv, array_map(static fn (string $c) => self::csvCell($row[$c] ?? null), $columns), ';', '"', '');
			$rows++;
		}
		$result->closeCursor();
		if ($rows === 0) {
			fputcsv($csv, $columns, ';', '"', '');
		}
		fwrite($json, "\n]\n");
		fclose($json);
		fclose($csv);
		return [$jsonPath, $csvPath, $rows, $refs];
	}

	/**
	 * Originals of receipts: they are in the files of whoever attached them,
	 * who may have had them from somebody else.
	 *
	 * @param array<int, list<string>> $refs
	 * @return array<int, list<?string>> file id => users who made the expenses
	 */
	private function attachedFiles(int $companyId, array $refs): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('source_file_id', 'created_by')->from('faktura_expenses')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('source_file_id'));
		$result = $qb->executeQuery();
		$attached = [];
		while (($row = $result->fetch()) !== false) {
			$attached[(int)$row['source_file_id']][] = $row['created_by'] !== null ? (string)$row['created_by'] : null;
		}
		$result->closeCursor();
		// Archived as something else as well, like a contract: that one has to be found
		return array_filter($attached, static fn (int $id): bool => array_filter(
			$refs[$id] ?? [], static fn (string $ref): bool => !str_starts_with($ref, 'faktura_expenses#'),
		) === [], ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Copies the referenced files into the ZIP. The archive user's files keep
	 * their path; a file another member still holds (e.g. the original of a
	 * receipt draft) goes to files/_other/.
	 *
	 * @param array<string, string> $hashes
	 * @param array<int, list<string>> $refs
	 * @param array<int, list<?string>> $attached originals in the files of a user, with who made the expense
	 * @return array{0: list<array<string, mixed>>, 1: int} index, number of missing files
	 */
	private function addFiles(ZipArchive $zip, array &$hashes, int $companyId, array $refs, array $attached): array {
		ksort($refs);
		$index = [];
		$missing = 0;
		try {
			$archiveRoot = $this->archive->archiveRoot($companyId);
		} catch (\Throwable) {
			$archiveRoot = null;
		}
		foreach ($refs as $fileId => $references) {
			$this->locks->renew();
			$file = $archiveRoot?->getFirstNodeById($fileId);
			$inArchive = $file instanceof File;
			if (!$inArchive) {
				try {
					$file = array_key_exists($fileId, $attached) ? $this->archive->attachedFile($companyId, $fileId, $attached[$fileId]) : $this->archive->findFile($fileId);
				} catch (EInvoiceException) {
					// Exists, but its storage cannot be reached
					$file = null;
				}
			}
			if (!$file instanceof File) {
				$index[] = ['fileId' => $fileId, 'missing' => true, 'references' => $references];
				$missing++;
				continue;
			}
			$name = $inArchive && $archiveRoot instanceof Folder
				? 'files/' . ltrim((string)$archiveRoot->getRelativePath($file->getPath()), '/')
				: 'files/_other/' . $fileId . '-' . $file->getName();
			if (isset($hashes[$name])) {
				$name = 'files/_other/' . $fileId . '-' . $file->getName();
			}
			[$path, $sha256, $size] = $this->copyToTemp($file);
			$zip->addFile($path, $name);
			$hashes[$name] = $sha256;
			$index[] = ['fileId' => $fileId, 'path' => $name, 'size' => $size, 'sha256' => $sha256, 'mtime' => $file->getMTime(), 'references' => $references];
		}
		return [$index, $missing];
	}

	/** @return array{0: string, 1: string, 2: int} */
	private function copyToTemp(File $file): array {
		$path = $this->tempFile();
		$in = $file->fopen('r');
		$out = fopen($path, 'w');
		if ($in === false || $out === false) {
			throw new RuntimeException('Cannot read ' . $file->getName());
		}
		$ctx = hash_init('sha256');
		$size = 0;
		while (!feof($in)) {
			$chunk = fread($in, 1 << 20);
			if ($chunk === false) {
				break;
			}
			hash_update($ctx, $chunk);
			fwrite($out, $chunk);
			$size += strlen($chunk);
		}
		fclose($in);
		fclose($out);
		return [$path, hash_final($ctx), $size];
	}

	/** @param array<string, string> $hashes */
	private function add(ZipArchive $zip, array &$hashes, string $name, string $path): void {
		$zip->addFile($path, $name);
		$hashes[$name] = (string)hash_file('sha256', $path);
	}

	private function tempFile(string $suffix = ''): string {
		$path = $this->temp->getTemporaryFile($suffix);
		if ($path === false) {
			throw new RuntimeException('No temporary file');
		}
		return $path;
	}

	/** Database value in the type of the entity field (drivers return strings for numbers). */
	public static function typed(mixed $value, ?string $type): mixed {
		if ($value === null || is_resource($value)) {
			return is_resource($value) ? stream_get_contents($value) : null;
		}
		return match ($type) {
			'integer', 'int', 'bigint' => (int)$value,
			'boolean', 'bool' => in_array($value, [true, 1, '1', 't', 'true'], true),
			'float' => (float)$value,
			default => $value,
		};
	}

	/**
	 * CSV cell. Text that a spreadsheet would run as a formula (it may come
	 * from an incoming e-mail) gets a leading apostrophe; data/*.json keeps
	 * the original.
	 */
	public static function csvCell(mixed $value): string {
		if ($value === null) {
			return '';
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}
		if (is_int($value) || is_float($value)) {
			return (string)$value;
		}
		$text = (string)$value;
		if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($text)) {
			return "'" . $text;
		}
		return $text;
	}

	public static function readme(): string {
		return <<<'TXT'
			Faktura – Datensicherung / data backup
			=======================================

			Diese ZIP-Datei enthält alle Daten einer Firma aus Faktura (Nextcloud-App).
			This ZIP file holds all data of one company in Faktura (Nextcloud app).

			manifest.json      Formatversion, App- und Nextcloud-Version, Firma, Anzahl
			                   Zeilen je Tabelle und SHA-256-Prüfsumme jeder Datei
			data/*.json        alle Datensätze der Firma, Spalten wie in der Datenbank
			csv/*.csv          dieselben Datensätze für Tabellenkalkulationen
			                   (Trennzeichen ";", UTF-8; Text, der wie eine Formel
			                   beginnt, hat ein führendes Apostroph)
			files/             Rechnungen (PDF/A-3 mit ZUGFeRD-XML), E-Rechnungs-XML,
			                   Mahnungen und Belege, Pfad wie in Nextcloud
			files/_other/      Belege, die noch in den Dateien eines anderen Mitglieds liegen
			files/_logo/       Logo des Rechnungsdesigns
			files.json         welcher Datensatz auf welche Datei verweist

			Beträge: ganze Cent der Währung (z. B. gross_total 11990 = 119,90).
			Spalten mit _e6: Wert × 1.000.000 (z. B. vat_rate_e6 20000000 = 20 %).
			Datumsfelder: JJJJ-MM-TT; Zeitstempel (…_at): Sekunden seit 1970 (UTC).
			Passwörter (E-Mail-Konto, Belegeingang) sind nicht enthalten.

			Prüfen: Nextcloud > Faktura > Firmeneinstellungen > Sicherung > Prüfen,
			oder occ faktura:backup:verify <Datei>.
			Format: https://github.com/k-fischer/faktura/blob/main/docs/backup.md
			TXT;
	}
}
