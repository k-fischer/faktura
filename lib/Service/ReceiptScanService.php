<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Expense\ReceiptTextParser;
use OCA\Faktura\Expense\SupplierMemory;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\ImageToTextOpticalCharacterRecognition;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Suggestions for an expense draft from its receipt file, best source first:
 *
 * 1. structured e-invoice (ZUGFeRD/Factur-X, XRechnung CII/UBL): exact
 * 2. text layer of a PDF: heuristic
 * 3. OCR of a scan or photo through Nextcloud's task processing
 *    ("core:image2text:ocr"), only if an OCR provider app is installed;
 *    runs asynchronously, the editor polls scanResult()
 *
 * Nothing is stored; the suggestion only prefills the editor.
 */
class ReceiptScanService {
	private const OCR_TYPE = ImageToTextOpticalCharacterRecognition::ID;
	private const OCR_MIME = ['image/png', 'image/jpeg', 'image/webp', 'image/tiff', 'application/pdf'];
	/** Below this, a PDF's text layer is treated as missing (scanned PDF) */
	private const MIN_TEXT = 30;

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CountryRegistry $countries,
		private IRootFolder $rootFolder,
		private InboundInvoiceReader $einvoices,
		private ReceiptTextParser $textParser,
		private IManager $taskProcessing,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{status: 'done'|'pending'|'none', suggestion?: array<string, mixed>, taskId?: int, ocrAvailable?: bool}
	 */
	public function scan(string $userId, int $companyId, string $path): array {
		$this->access->requireEditor($userId, $companyId);
		$file = $this->file($userId, $path);
		if ($file->getSize() > InboundInvoiceReader::MAX_BYTES) {
			return ['status' => 'none', 'ocrAvailable' => false];
		}
		$suggestion = $this->suggest($companyId, $file);
		if ($suggestion !== null) {
			unset($suggestion['text']);
			return ['status' => 'done', 'suggestion' => $suggestion];
		}

		$ocr = $this->ocrAvailable($userId);
		if ($ocr && in_array($file->getMimetype(), self::OCR_MIME, true)) {
			try {
				$task = new Task(self::OCR_TYPE, ['input' => [$file->getId()]], Application::APP_ID, $userId, self::customId($companyId));
				$this->taskProcessing->scheduleTask($task);
				return ['status' => 'pending', 'taskId' => (int)$task->getId()];
			} catch (Throwable $e) {
				$this->logger->warning('Could not schedule OCR for a receipt', ['exception' => $e]);
			}
		}
		return ['status' => 'none', 'ocrAvailable' => $ocr];
	}

	/**
	 * Synchronous part of scan(): e-invoice data or the text layer of a PDF.
	 *
	 * @return array<string, mixed>|null
	 */
	public function suggest(int $companyId, File $file): ?array {
		if ($file->getSize() > InboundInvoiceReader::MAX_BYTES) {
			return null;
		}
		$content = $file->getContent();
		$invoice = $this->einvoices->read($content);
		if ($invoice !== null) {
			return $this->checkOwn($companyId, $invoice);
		}
		if (str_starts_with($content, '%PDF')) {
			$text = $this->pdfText($content);
			if (mb_strlen(trim($text)) >= self::MIN_TEXT) {
				$suggestion = $this->parseText($companyId, $text, 'pdf_text');
				// For recognising fixed costs by a text anywhere on the receipt
				return $suggestion !== null ? $suggestion + ['text' => mb_substr($text, 0, 20000)] : null;
			}
		}
		return null;
	}

	/**
	 * State of an OCR task started by scan().
	 *
	 * @return array{status: 'done'|'pending'|'failed'|'none', suggestion?: array<string, mixed>}
	 */
	public function result(string $userId, int $companyId, int $taskId): array {
		$this->access->requireEditor($userId, $companyId);
		try {
			$task = $this->taskProcessing->getTask($taskId);
		} catch (Throwable) {
			throw new DoesNotExistException('Task not found');
		}
		// Only the user's own receipt tasks of this company
		if ($task->getUserId() !== $userId || $task->getAppId() !== Application::APP_ID || $task->getCustomId() !== self::customId($companyId)) {
			throw new DoesNotExistException('Task not found');
		}
		return match ($task->getStatus()) {
			Task::STATUS_SUCCESSFUL => $this->ocrResult($companyId, $task),
			Task::STATUS_FAILED, Task::STATUS_CANCELLED => ['status' => 'failed'],
			default => ['status' => 'pending'],
		};
	}

	/** @return array{status: 'done'|'none', suggestion?: array<string, mixed>} */
	private function ocrResult(int $companyId, Task $task): array {
		$texts = $task->getOutput()['output'] ?? [];
		$text = is_array($texts) ? implode("\n", array_filter($texts, 'is_string')) : '';
		$suggestion = $this->parseText($companyId, $text, 'ocr');
		return $suggestion !== null ? ['status' => 'done', 'suggestion' => $suggestion] : ['status' => 'none'];
	}

	private function ocrAvailable(string $userId): bool {
		try {
			return in_array(self::OCR_TYPE, $this->taskProcessing->getAvailableTaskTypeIds(false, $userId), true);
		} catch (Throwable) {
			return false;
		}
	}

	private function file(string $userId, string $path): File {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (NotFoundException) {
			throw new ValidationException(['filePath' => 'File not found']);
		}
		if (!$node instanceof File) {
			throw new ValidationException(['filePath' => 'Not a file']);
		}
		return $node;
	}

	private function pdfText(string $content): string {
		try {
			return (new Parser())->parseContent($content)->getText();
		} catch (Throwable) {
			return '';
		}
	}

	/** @return array<string, mixed>|null */
	private function parseText(int $companyId, string $text, string $format): ?array {
		$company = $this->companies->find($companyId);
		$rates = [];
		foreach ($this->countries->get($company->getCountryCode())->getVatRates(new DateTimeImmutable()) as $rate) {
			$rates[] = str_contains($rate->rate, '.') ? rtrim(rtrim($rate->rate, '0'), '.') : $rate->rate;
		}
		$suggestion = $this->textParser->parse($text, array_values(array_unique($rates)), $company->getVatId(), $format, [$company->getName()]);
		return $suggestion !== null ? $this->checkOwn($companyId, $suggestion) : null;
	}

	/**
	 * Adds warnings that need the company's data: own invoice, duplicate.
	 *
	 * @param array<string, mixed> $suggestion
	 * @return array<string, mixed>
	 */
	private function checkOwn(int $companyId, array $suggestion): array {
		$suggestion = $this->learn($companyId, $suggestion);
		$vatId = $suggestion['supplierVatId'] ?? null;
		$number = $suggestion['invoiceNumber'] ?? null;
		if (is_string($number) && $this->expenses->existsReceipt($companyId, $number, is_string($vatId) ? $vatId : null, $suggestion['supplierName'] ?? null)) {
			$suggestion['warnings'][] = 'duplicate';
		}
		$own = $this->companies->find($companyId)->getVatId();
		if (is_string($vatId) && $own !== null && strcasecmp((string)preg_replace('/\s+/', '', $own), $vatId) === 0) {
			// The company is the seller: an outgoing invoice, not a receipt
			$suggestion['warnings'][] = 'own_invoice';
		}
		return $suggestion;
	}

	/**
	 * Takes over name, category, VAT rate and split of the supplier's last
	 * checked expense (see SupplierMemory).
	 *
	 * @param array<string, mixed> $suggestion
	 * @return array<string, mixed>
	 */
	private function learn(int $companyId, array $suggestion): array {
		$vatId = is_string($suggestion['supplierVatId'] ?? null) ? $suggestion['supplierVatId'] : null;
		$name = is_string($suggestion['supplierName'] ?? null) ? $suggestion['supplierName'] : null;
		try {
			$checked = $this->expenses->findLatestChecked($companyId, $vatId, $vatId === null ? $name : null);
			if ($checked === null) {
				return $suggestion;
			}
			return SupplierMemory::apply($suggestion, $checked, $this->lines->findByExpense($companyId, (int)$checked->getId()));
		} catch (Throwable $e) {
			$this->logger->warning('Receipt scan: cannot apply the supplier\'s last expense', ['exception' => $e]);
			return $suggestion;
		}
	}

	private static function customId(int $companyId): string {
		return 'receipt:' . $companyId;
	}
}
