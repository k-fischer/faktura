<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Payments received for invoices (or paid out for credit notes) and the
 * resulting payment status.
 *
 * The amount still open on an invoice is its total minus payments minus
 * finalized credit notes that correct it. Bank imports (Phase 3) record
 * payments through record() with a transaction fingerprint.
 */
class PaymentService {
	use TTransactional;

	public function __construct(
		private PaymentMapper $payments,
		private DocumentMapper $documents,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private BankAccountService $bankAccounts,
	) {
	}

	/** @return list<Payment> */
	public function list(string $userId, int $companyId, int $documentId): array {
		$this->access->requireMember($userId, $companyId);
		$this->documents->findInCompany($companyId, $documentId);
		return $this->payments->findByDocument($companyId, $documentId);
	}

	/** @param array<string, mixed> $input amount (decimal string), paidOn, method, reference, bankAccountId */
	public function add(string $userId, int $companyId, int $documentId, array $input): Payment {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$amountE6 = $v->decimalE6('amount', true);
		if ($amountE6 !== null && $amountE6 <= 0) {
			$v->addError('amount', 'Must be greater than zero');
		} elseif ($amountE6 !== null && $amountE6 % 10000 !== 0) {
			$v->addError('amount', 'At most 2 decimal places');
		}
		$paidOn = $v->string('paidOn', true, 10);
		if ($paidOn !== null && (DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn)?->format('Y-m-d') ?? '') !== $paidOn) {
			$v->addError('paidOn', 'Invalid date');
		}
		$method = (string)$v->oneOf('method', Payment::METHODS, 'transfer');
		$reference = $v->string('reference');
		$bankAccountId = $v->int('bankAccountId', 1);
		if ($bankAccountId !== null && $method === 'cash') {
			$v->addError('bankAccountId', 'Cash payments have no bank account');
		}
		$v->throwIfInvalid();
		if ($bankAccountId !== null) {
			$this->bankAccounts->activeAccount($companyId, $bankAccountId);
		}
		return $this->record($companyId, $documentId, intdiv((int)$amountE6, 10000), (string)$paidOn, $method, $reference, null, $userId, $bankAccountId);
	}

	/**
	 * Records a payment and updates the document's payment status.
	 *
	 * @param int $amount cents, positive
	 */
	public function record(int $companyId, int $documentId, int $amount, string $paidOn, string $method, ?string $reference, ?string $fingerprint, ?string $userId, ?int $bankAccountId = null): Payment {
		return $this->atomic(function () use ($companyId, $documentId, $amount, $paidOn, $method, $reference, $fingerprint, $userId, $bankAccountId): Payment {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($document->getStatus() !== 'final' || !in_array($document->getType(), ['invoice', 'credit_note'], true)) {
				throw new FinalizationException('payment', 'Payments can only be recorded for issued invoices and credit notes.');
			}
			$payment = new Payment();
			$payment->setCompanyId($companyId);
			$payment->setDocumentId($documentId);
			$payment->setAmount($amount);
			$payment->setPaidOn($paidOn);
			$payment->setMethod($method);
			$payment->setReference($reference);
			$payment->setTransactionFingerprint($fingerprint);
			$payment->setBankAccountId($bankAccountId);
			$payment->setCreatedBy($userId);
			$payment->setCreatedAt($this->time->getTime());
			$payment = $this->payments->insert($payment);
			$this->audit->record($companyId, $userId, 'document', $documentId, 'payment', [
				'payment_id' => $payment->getId(), 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $method,
			]);
			$this->recalculate($companyId, $documentId);
			return $payment;
		}, $this->db);
	}

	public function delete(string $userId, int $companyId, int $paymentId): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $paymentId): void {
			/** @var Payment $payment */
			$payment = $this->payments->findInCompany($companyId, $paymentId);
			$this->payments->delete($payment);
			$this->audit->record($companyId, $userId, 'document', $payment->getDocumentId(), 'payment_delete', [
				'payment_id' => $paymentId, 'amount' => $payment->getAmount(), 'paid_on' => substr($payment->getPaidOn(), 0, 10),
			]);
			$this->recalculate($companyId, $payment->getDocumentId());
		}, $this->db);
	}

	/**
	 * Updates paid_total and payment_status of a document. Credit notes that
	 * correct an invoice count as settled on that invoice.
	 */
	public function recalculate(int $companyId, int $documentId): Document {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		$paid = array_sum(array_map(static fn (Payment $p): int => $p->getAmount(), $this->payments->findByDocument($companyId, $documentId)));
		if ($document->getType() === 'invoice') {
			foreach ($this->documents->findCorrections($companyId, $documentId) as $credit) {
				$paid += $credit->getGrossTotal();
			}
		}
		$document->setPaidTotal($paid);
		$document->setPaymentStatus(match (true) {
			$paid >= $document->getGrossTotal() => 'paid',
			$paid > 0 => 'partial',
			default => 'open',
		});
		return $this->documents->update($document);
	}

	/** Amount still to be paid, in cents (never negative). */
	public static function openAmount(Document $document): int {
		return max(0, $document->getGrossTotal() - $document->getPaidTotal());
	}
}
