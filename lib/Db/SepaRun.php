<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_sepa_runs: one generated pain.008 direct debit file.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getMessageId()
 * @method void setMessageId(string $messageId)
 * @method string getCollectionDate() date "Y-m-d"
 * @method void setCollectionDate(string $collectionDate)
 * @method string getPainVersion()
 * @method void setPainVersion(string $painVersion)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getItemCount()
 * @method void setItemCount(int $itemCount)
 * @method int getTotal() cents
 * @method void setTotal(int $total)
 * @method string getCurrency()
 * @method void setCurrency(string $currency)
 * @method ?string getXml()
 * @method void setXml(?string $xml)
 * @method ?string getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 * @method ?int getBankAccountId()
 * @method void setBankAccountId(?int $bankAccountId)
 */
class SepaRun extends Entity implements \JsonSerializable {
	public const STATUS_CREATED = 'created';
	public const STATUS_PAID = 'paid';
	public const STATUS_CANCELLED = 'cancelled';

	protected int $companyId = 0;
	protected string $messageId = '';
	protected string $collectionDate = '';
	protected string $painVersion = '';
	protected string $status = '';
	protected int $itemCount = 0;
	protected int $total = 0;
	protected string $currency = '';
	protected ?string $xml = null;
	protected ?string $createdBy = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;
	protected ?int $bankAccountId = null;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('messageId', 'string');
		$this->addType('collectionDate', 'string');
		$this->addType('painVersion', 'string');
		$this->addType('status', 'string');
		$this->addType('itemCount', 'integer');
		$this->addType('total', 'integer');
		$this->addType('currency', 'string');
		$this->addType('xml', 'string');
		$this->addType('createdBy', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('bankAccountId', 'integer');
	}

	/** Without the XML, which has its own download endpoint. */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'companyId' => $this->companyId,
			'messageId' => $this->messageId,
			'collectionDate' => substr($this->collectionDate, 0, 10),
			'painVersion' => $this->painVersion,
			'status' => $this->status,
			'itemCount' => $this->itemCount,
			'total' => $this->total,
			'currency' => $this->currency,
			'bankAccountId' => $this->bankAccountId,
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt,
		];
	}
}
