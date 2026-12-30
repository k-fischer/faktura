<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Invoices that were issued with another program and are entered here, so
 * that payments, open items and reports are complete.
 *
 * They keep their number, and the PDF the customer received is the original:
 * Faktura creates neither a PDF nor an e-invoice for them. While the invoice
 * is a draft, the uploaded PDF waits in <root>/Rechnungen/Entwürfe;
 * DocumentExportService files it under the number afterwards.
 */
class ExternalInvoices {
	use TTransactional;

	private const DRAFT_FOLDER = 'Entwürfe';

	public function __construct(
		private IDBConnection $db,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private DocumentExportService $archive,
		private NumberRangeService $numbers,
		private AuditLogService $audit,
		private StorableText $storable,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Stores the original PDF of a draft, instead of one uploaded before.
	 *
	 * @throws ValidationException field "file"
	 * @throws FinalizationException reason "changed" for another revision, "immutable" for issued invoices
	 */
	public function upload(string $userId, int $companyId, int $id, string $name, string $content, ?string $revision): void {
		$this->access->requireEditor($userId, $companyId);
		$this->assertDraft($this->documents->findInCompany($companyId, $id));
		if ($content === '' || strlen($content) > InboundInvoiceReader::MAX_BYTES) {
			throw new ValidationException(['file' => 'Invalid file size']);
		}
		// Some programs write a few bytes before the header, which readers accept
		if (!str_contains(substr($content, 0, 1024), '%PDF-')) {
			throw new ValidationException(['file' => 'Please choose a PDF file']);
		}
		$name = $this->storable->of(self::safeName($name));
		$file = $this->archive->storeNew($companyId, 'Rechnungen', self::DRAFT_FOLDER, $name, $content);
		try {
			$old = $this->link($userId, $companyId, $id, $revision, $file->getId(), $name, hash('sha256', $content));
		} catch (\Throwable $e) {
			$this->deleteFile($file);
			throw $e;
		}
		$this->discard($companyId, $old);
	}

	/** Takes the uploaded PDF off the draft again. */
	public function remove(string $userId, int $companyId, int $id, ?string $revision): void {
		$this->access->requireEditor($userId, $companyId);
		$this->discard($companyId, $this->link($userId, $companyId, $id, $revision, null, null, null));
	}

	/** @return ?int id of the file that was linked before */
	private function link(string $userId, int $companyId, int $id, ?string $revision, ?int $fileId, ?string $name, ?string $sha256): ?int {
		return $this->atomic(function () use ($userId, $companyId, $id, $revision, $fileId, $name, $sha256): ?int {
			$this->audit->lock($companyId);
			$document = $this->documents->findInCompany($companyId, $id);
			$this->assertDraft($document);
			DocumentFinalizer::assertRevision($document, $this->lines->findByDocument($companyId, $id), $revision);
			$old = $document->getExternalFileId();
			$document->setExternalFileId($fileId);
			$document->setExternalFileName($name);
			$document->setExternalSha256($sha256);
			$document->setUpdatedAt($this->time->getTime());
			$this->documents->update($document);
			$this->audit->record($companyId, $userId, 'document', $id, 'external_file', ['name' => $name, 'sha256' => $sha256]);
			return $old;
		}, $this->db);
	}

	/** Deletes the PDF of a draft that is not needed any more. */
	public function discard(int $companyId, ?int $fileId): void {
		if ($fileId === null || $this->documents->hasFile($fileId)) {
			return;
		}
		try {
			$file = $this->archive->archivedFile($companyId, $fileId);
		} catch (\Exception) {
			return;
		}
		if ($file !== null) {
			$this->deleteFile($file);
		}
	}

	private function deleteFile(File $file): void {
		try {
			$file->delete();
		} catch (\Exception $e) {
			// Only a file too many
			$this->logger->warning('The PDF of a draft could not be deleted', ['exception' => $e]);
		}
	}

	/**
	 * The PDF the customer received.
	 *
	 * @throws EInvoiceException if there is none or it was changed
	 */
	public function original(Document $document): File {
		$companyId = $document->getCompanyId();
		if ($document->getPdfFileId() !== null) {
			$file = $this->archive->archivedFile($companyId, $document->getPdfFileId());
			if ($file !== null) {
				return $file;
			}
		}
		return $this->archive->uploadedOriginal($document);
	}

	/**
	 * What only the user can tell about an invoice from another program.
	 *
	 * @return list<string> missing fields
	 */
	public static function missing(Document $document): array {
		return array_keys(array_filter([
			'document.external_number' => ($document->getExternalNumber() ?? '') === '',
			'document.issue_date' => ($document->getIssueDate() ?? '') === '',
			'document.external_file' => $document->getExternalFileId() === null || $document->getExternalSha256() === null,
		]));
	}

	/**
	 * Also called with the lock of the company, right before the number is set.
	 *
	 * @throws FinalizationException reason "missing_data" or "number_used"
	 */
	public static function assertComplete(Document $document, DocumentMapper $documents): void {
		$missing = self::missing($document);
		if ($missing !== []) {
			throw new FinalizationException('missing_data', 'Missing data: ' . implode(', ', $missing), $missing);
		}
		if ($documents->isNumberUsed($document->getCompanyId(), $document->getType(), (string)$document->getExternalNumber())) {
			throw new FinalizationException('number_used', 'There is already an invoice with this number.');
		}
	}

	/**
	 * What the user should know while entering the invoice:
	 * - vatMonth: a past month, whose VAT return may have been filed already;
	 *   vatWhenPaid: the VAT belongs to the months of the payments instead
	 * - nextNumber: the number looks like one of the company's own, but those
	 *   continue below it, so numbers could be issued twice
	 *
	 * @return ?array{vatMonth: ?string, vatWhenPaid: bool, nextNumber: ?string}
	 */
	public function notes(Document $document): ?array {
		if (!$document->getExternal() || $document->getStatus() !== 'draft') {
			return null;
		}
		$month = null;
		$whenPaid = false;
		$date = substr((string)$document->getIssueDate(), 0, 10);
		if ($date !== '' && !$document->getSmallBusiness() && substr($date, 0, 7) < substr(LocalDate::today($this->time), 0, 7)) {
			$month = substr($date, 0, 7);
			// As in DocumentMapper::findSupplyDays()
			$supplied = min($date, substr($document->getServiceDateTo() ?? $document->getServiceDateFrom() ?? $date, 0, 10));
			$whenPaid = $document->getPrepayment() || TaxHistory::cashBasisOn($this->companies->find($document->getCompanyId()), $supplied);
		}
		$number = (string)$document->getExternalNumber();
		return [
			'vatMonth' => $month,
			'vatWhenPaid' => $whenPaid,
			'nextNumber' => $number === '' ? null : $this->numbers->unstartedBelow($document->getCompanyId(), $document->getType(), $number,
				new DateTimeImmutable(LocalDate::today($this->time))),
		];
	}

	private function assertDraft(Document $document): void {
		if ($document->getStatus() !== 'draft') {
			throw new FinalizationException('immutable', 'Finalized documents cannot be changed. Create a credit note to correct an invoice.');
		}
		if ($document->getType() !== 'invoice') {
			throw new FinalizationException('type', 'Only invoices can be taken over from another program.');
		}
	}

	private static function safeName(string $name): string {
		$name = basename(str_replace('\\', '/', mb_scrub($name, 'UTF-8')));
		$name = trim((string)preg_replace('/[\x00-\x1F\x7F\/:*?"<>|]/u', '_', $name), ' .');
		$name = mb_substr((string)preg_replace('/\.pdf$/i', '', $name), 0, 150);
		return ($name !== '' ? $name : 'Rechnung') . '.pdf';
	}
}
