<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_creditors: the personal creditor account of a supplier.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getSupplierKey() see CreditorKey
 * @method void setSupplierKey(string $supplierKey)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getAccount()
 * @method void setAccount(string $account)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class Creditor extends Entity implements \JsonSerializable {
	protected int $companyId = 0;
	protected string $supplierKey = '';
	protected string $name = '';
	protected string $account = '';
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('supplierKey', 'string');
		$this->addType('name', 'string');
		$this->addType('account', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/** @return array<string, mixed> */
	public function jsonSerialize(): array {
		return ['id' => $this->getId(), 'name' => $this->name, 'account' => $this->account];
	}
}
