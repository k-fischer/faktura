<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_inbox_sources: a mailbox or folder that is checked for
 * new receipts (see docs/expense-inbox.md).
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getType() imap | folder
 * @method void setType(string $type)
 * @method string getName()
 * @method void setName(string $name)
 * @method ?bool getEnabled()
 * @method void setEnabled(bool $enabled)
 * @method int getIntervalMinutes()
 * @method void setIntervalMinutes(int $intervalMinutes)
 * @method ?string getSettings() JSON, see InboxSettings
 * @method void setSettings(?string $settings)
 * @method ?string getSecret() encrypted password
 * @method void setSecret(?string $secret)
 * @method ?string getState() JSON
 * @method void setState(?string $state)
 * @method ?int getRunningSince()
 * @method void setRunningSince(?int $runningSince)
 * @method ?int getLastRunAt()
 * @method void setLastRunAt(?int $lastRunAt)
 * @method ?string getLastError()
 * @method void setLastError(?string $lastError)
 * @method ?string getLastResult() JSON
 * @method void setLastResult(?string $lastResult)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class InboxSource extends Entity {
	protected int $companyId = 0;
	protected string $userId = '';
	protected string $type = '';
	protected string $name = '';
	protected ?bool $enabled = true;
	protected int $intervalMinutes = 15;
	protected ?string $settings = null;
	protected ?string $secret = null;
	protected ?string $state = null;
	protected ?int $runningSince = null;
	protected ?int $lastRunAt = null;
	protected ?string $lastError = null;
	protected ?string $lastResult = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		$this->addType('companyId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('type', 'string');
		$this->addType('name', 'string');
		$this->addType('enabled', 'boolean');
		$this->addType('intervalMinutes', 'integer');
		$this->addType('settings', 'string');
		$this->addType('secret', 'string');
		$this->addType('state', 'string');
		$this->addType('runningSince', 'integer');
		$this->addType('lastRunAt', 'integer');
		$this->addType('lastError', 'string');
		$this->addType('lastResult', 'string');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
	}

	/** @return array<string, mixed> */
	public function settingsArray(): array {
		$data = json_decode($this->settings ?? '', true);
		return is_array($data) ? $data : [];
	}

	/** @return array<string, mixed> */
	public function stateArray(): array {
		$data = json_decode($this->state ?? '', true);
		return is_array($data) ? $data : [];
	}
}
