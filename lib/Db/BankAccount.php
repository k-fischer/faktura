<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_bank_accounts: one of the company's own bank accounts.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getName()
 * @method void setName(string $name)
 * @method ?string getIban()
 * @method void setIban(?string $iban)
 * @method ?string getBic()
 * @method void setBic(?string $bic)
 * @method ?string getLedgerAccount()
 * @method void setLedgerAccount(?string $ledgerAccount)
 * @method ?string getCsvMapping()
 * @method void setCsvMapping(?string $csvMapping)
 * @method ?bool getArchived()
 * @method void setArchived(?bool $archived)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class BankAccount extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $name = '';
	protected ?string $iban = null;
	protected ?string $bic = null;
	protected ?string $ledgerAccount = null;
	protected ?string $csvMapping = null;
	protected ?bool $archived = false;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('name', 'string');
		$this->addType('iban', 'string');
		$this->addType('bic', 'string');
		$this->addType('ledgerAccount', 'string');
		$this->addType('csvMapping', 'string');
		$this->addType('archived', 'boolean');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(), 'name' => $this->name, 'iban' => $this->iban, 'bic' => $this->bic,
			'ledgerAccount' => $this->ledgerAccount, 'hasCsvMapping' => $this->csvMapping !== null,
			'archived' => (bool)$this->archived,
		];
	}
}
