<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\EInvoice\PdfTexts;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * PDF of a document for viewing in the browser.
 *
 * Drafts and quotes are rendered on the fly from current master data, with
 * "DRAFT" instead of a number. Finalized documents are rendered from their
 * frozen data; the archived file is the one written by DocumentExportService.
 * Invoices from another program show their original PDF.
 */
class DocumentPreviewService {
	public function __construct(
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private InvoiceDataFactory $dataFactory,
		private InvoicePdfRenderer $renderer,
		private DesignService $design,
		private ExternalInvoices $external,
	) {
	}

	/** @return array{pdf: string, filename: string} */
	public function pdf(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $id);
		if ($document->getExternal()) {
			$original = $this->external->original($document);
			return ['pdf' => $original->getContent(), 'filename' => $original->getName()];
		}
		$language = $document->getLanguage() ?: 'de';

		if ($document->getStatus() === 'final') {
			$data = $this->dataFactory->fromDocument($document);
		} else {
			$company = $this->companies->find($companyId);
			$customer = null;
			if ($document->getCustomerId() !== null) {
				try {
					$customer = $this->customers->findInCompany($companyId, $document->getCustomerId());
				} catch (DoesNotExistException) {
				}
			}
			$data = $this->dataFactory->fromDraft($document, $company, $customer, PdfTexts::texts($language)['draft']);
		}
		return [
			'pdf' => $this->renderer->render($data, $this->design->renderOptions($companyId)),
			'filename' => DocumentExportService::fileBase($data->number) . '.pdf',
		];
	}
}
