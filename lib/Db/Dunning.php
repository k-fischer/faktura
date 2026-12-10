<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_dunnings: an issued payment reminder. Not changed after
 * creation except for the archived file and the time it was sent.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method int getDocumentId()
 * @method void setDocumentId(int $documentId)
 * @method int getLevel()
 * @method void setLevel(int $level)
 * @method string getIssueDate()
 * @method void setIssueDate(string $issueDate)
 * @method string getDeadline()
 * @method void setDeadline(string $deadline)
 * @method int getOpenAmount()
 * @method void setOpenAmount(int $openAmount)
 * @method int getFee()
 * @method void setFee(int $fee)
 * @method int getInterest()
 * @method void setInterest(int $interest)
 * @method int getInterestRateE6()
 * @method void setInterestRateE6(int $interestRateE6)
 * @method string getSnapshot() JSON with everything printed on the letter
 * @method void setSnapshot(string $snapshot)
 * @method ?int getPdfFileId()
 * @method void setPdfFileId(?int $pdfFileId)
 * @method ?int getSentAt()
 * @method void setSentAt(?int $sentAt)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Dunning extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected int $documentId = 0;
	protected int $level = 0;
	protected string $issueDate = '';
	protected string $deadline = '';
	protected int $openAmount = 0;
	protected int $fee = 0;
	protected int $interest = 0;
	protected int $interestRateE6 = 0;
	protected string $snapshot = '';
	protected ?int $pdfFileId = null;
	protected ?int $sentAt = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;

	public function __construct() {
		foreach (['companyId', 'documentId', 'level', 'openAmount', 'fee', 'interest', 'interestRateE6', 'pdfFileId', 'sentAt', 'createdAt'] as $f) {
			$this->addType($f, 'integer');
		}
		foreach (['issueDate', 'deadline', 'snapshot', 'createdBy'] as $f) {
			$this->addType($f, 'string');
		}
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(), 'documentId' => $this->documentId, 'level' => $this->level,
			'issueDate' => substr($this->issueDate, 0, 10), 'deadline' => substr($this->deadline, 0, 10),
			'openAmount' => $this->openAmount, 'fee' => $this->fee, 'interest' => $this->interest,
			'total' => $this->openAmount + $this->fee + $this->interest,
			'pdfFileId' => $this->pdfFileId, 'sentAt' => $this->sentAt, 'createdAt' => $this->createdAt,
		];
	}
}
