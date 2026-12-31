<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Export\EbInterface;

use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Loads a finalized document of a company and returns its ebInterface 6.1 XML.
 *
 * Nextcloud's dependency injection container builds this class automatically
 * from the constructor types ("autowiring"); no registration is needed.
 */
class EbInterfaceExporter {
	public const MIME_TYPE = 'application/xml';

	public function __construct(
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private EbInterfaceWriter $writer,
	) {
	}

	/**
	 * @throws EInvoiceException
	 * @throws DoesNotExistException if the document does not exist in this company
	 */
	public function export(int $companyId, int $documentId): string {
		$document = $this->documents->findInCompany($companyId, $documentId);
		if ($document->getExternal()) {
			throw new EInvoiceException('external', 'Faktura has no e-invoice for an invoice from another program.');
		}
		$referenced = null;
		if ($document->getReferencedDocumentId() !== null) {
			try {
				$referenced = $this->documents->findInCompany($companyId, $document->getReferencedDocumentId());
			} catch (DoesNotExistException) {
				throw new EInvoiceException('reference', 'The referenced invoice does not exist.');
			}
		}
		return $this->writer->write(
			$document,
			$this->lines->findByDocument($companyId, $documentId),
			$this->taxes->findByDocument($companyId, $documentId),
			$referenced,
		);
	}

	/** File name for the export, e.g. "RE-2026-0001.ebinterface.xml". */
	public static function fileName(string $number): string {
		return preg_replace('/[^A-Za-z0-9._-]+/', '_', $number) . '.ebinterface.xml';
	}
}
