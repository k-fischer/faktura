<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCA\Faktura\Payment\Import\ImportMessage;
use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_bank_imports: one uploaded statement file.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getSource() camt053 | csv | paypal
 * @method void setSource(string $source)
 * @method string getFilename()
 * @method void setFilename(string $filename)
 * @method ?string getAccountIban()
 * @method void setAccountIban(?string $accountIban)
 * @method ?int getBankAccountId()
 * @method void setBankAccountId(?int $bankAccountId)
 * @method int getEntryCount()
 * @method void setEntryCount(int $entryCount)
 * @method int getDuplicateCount()
 * @method void setDuplicateCount(int $duplicateCount)
 * @method int getBookedCount()
 * @method void setBookedCount(int $bookedCount)
 * @method ?string getWarnings() JSON list of ImportMessage arrays (older rows: plain strings)
 * @method void setWarnings(?string $warnings)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class BankImport extends Entity implements \JsonSerializable {
	protected ?int $bankAccountId = null;
	protected int $companyId = 0;
	protected string $source = '';
	protected string $filename = '';
	protected ?string $accountIban = null;
	protected int $entryCount = 0;
	protected int $duplicateCount = 0;
	protected int $bookedCount = 0;
	protected ?string $warnings = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;
	/** @var ?list<string> translated warnings for the API (not stored) */
	private ?array $warningTexts = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('source', 'string');
		$this->addType('filename', 'string');
		$this->addType('accountIban', 'string');
		$this->addType('bankAccountId', 'integer');
		$this->addType('entryCount', 'integer');
		$this->addType('duplicateCount', 'integer');
		$this->addType('bookedCount', 'integer');
		$this->addType('warnings', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
	}

	/** @return list<ImportMessage> */
	public function warningMessages(): array {
		$data = json_decode($this->warnings ?? '[]', true);
		return array_map(ImportMessage::fromArray(...), is_array($data) ? array_values($data) : []);
	}

	/** @param list<string> $texts the warnings in the user's language, for jsonSerialize() */
	public function setWarningTexts(array $texts): void {
		$this->warningTexts = $texts;
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(), 'source' => $this->source, 'filename' => $this->filename,
			'accountIban' => $this->accountIban, 'bankAccountId' => $this->bankAccountId, 'entryCount' => $this->entryCount,
			'duplicateCount' => $this->duplicateCount, 'bookedCount' => $this->bookedCount,
			'warnings' => $this->warningTexts ?? array_map(static fn (ImportMessage $m) => $m->render(), $this->warningMessages()),
			'createdBy' => $this->createdBy, 'createdAt' => $this->createdAt,
		];
	}
}
