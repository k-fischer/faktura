<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Export\Ubl;

use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\UblXmlBuilder;
use OCA\Faktura\Exception\EInvoiceException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Returns the UBL XML (Peppol BIS Billing 3.0 or XRechnung UBL) of a
 * finalized invoice or correction, generated on demand from the frozen
 * document data. Not archived: the archived e-invoice stays the ZUGFeRD PDF
 * (and the XRechnung CII for public sector buyers).
 */
class UblExporter {
	public const MIME_TYPE = 'application/xml';

	public function __construct(
		private DocumentMapper $documents,
		private InvoiceDataFactory $dataFactory,
		private UblXmlBuilder $builder,
	) {
	}

	/**
	 * @throws EInvoiceException
	 * @throws DoesNotExistException if the document does not exist in this company
	 */
	public function export(int $companyId, int $documentId, string $profile = UblXmlBuilder::PROFILE_PEPPOL): string {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		if (!in_array($document->getType(), ['invoice', 'credit_note'], true)) {
			throw new EInvoiceException('not_invoice', 'Only invoices and corrections can be exported as e-invoice.');
		}
		if ($document->getExternal()) {
			throw new EInvoiceException('external', 'Faktura has no e-invoice for an invoice from another program.');
		}
		return $this->builder->toXml($this->dataFactory->fromDocument($document), $profile);
	}

	/** File name for the export, e.g. "RE-2026-0001.peppol.xml". */
	public static function fileName(string $number, string $profile = UblXmlBuilder::PROFILE_PEPPOL): string {
		return preg_replace('/[^A-Za-z0-9._-]+/', '_', $number) . ($profile === UblXmlBuilder::PROFILE_XRECHNUNG ? '.xrechnung-ubl.xml' : '.peppol.xml');
	}
}
