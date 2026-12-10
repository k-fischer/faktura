<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\BankAccount;
use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\Sepa\Iban;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * The company's own bank accounts. Bank imports are assigned to an account
 * (by the IBAN in CAMT files, otherwise by the user's choice); each account
 * keeps its own CSV column mapping and can have its own G/L account for the
 * booking export. Accounts are archived, never deleted, because imports and
 * payments refer to them.
 */
class BankAccountService {
	use TTransactional;

	public function __construct(
		private BankAccountMapper $accounts,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/** @return list<BankAccount> */
	public function list(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->accounts->findByCompany($companyId);
	}

	/**
	 * A bank account of the company that may be used for new payments.
	 * No access check: callers check the user's role.
	 *
	 * @throws ValidationException (field bankAccountId) when unknown or archived
	 */
	public function activeAccount(int $companyId, int $id): BankAccount {
		try {
			/** @var BankAccount $account */
			$account = $this->accounts->findInCompany($companyId, $id);
		} catch (DoesNotExistException) {
			throw new ValidationException(['bankAccountId' => 'Unknown bank account']);
		}
		if ($account->getArchived()) {
			throw new ValidationException(['bankAccountId' => 'The bank account is archived']);
		}
		return $account;
	}

	/** @return list<BankAccount> */
	public function listActive(int $companyId): array {
		return $this->accounts->findByCompany($companyId, false);
	}

	/** The active account with the given IBAN (e.g. the one printed on invoices), if any. */
	public function findByIban(int $companyId, ?string $iban): ?BankAccount {
		if ($iban === null || trim($iban) === '') {
			return null;
		}
		$iban = Iban::normalize($iban);
		foreach ($this->accounts->findByCompany($companyId, false) as $account) {
			if ($account->getIban() !== null && Iban::normalize($account->getIban()) === $iban) {
				return $account;
			}
		}
		return null;
	}

	/** @param array<string, mixed> $input */
	public function create(string $userId, int $companyId, array $input): BankAccount {
		$this->access->requireOwner($userId, $companyId);
		$account = new BankAccount();
		$account->setCompanyId($companyId);
		$account->setArchived(false);
		$account->setCreatedAt($this->time->getTime());
		return $this->save($userId, $account, $input, 'bank_account_create');
	}

	/** @param array<string, mixed> $input */
	public function update(string $userId, int $companyId, int $id, array $input): BankAccount {
		$this->access->requireOwner($userId, $companyId);
		/** @var BankAccount $account */
		$account = $this->accounts->findInCompany($companyId, $id);
		return $this->save($userId, $account, $input, 'bank_account_update');
	}

	/** @param array<string, mixed> $input */
	private function save(string $userId, BankAccount $account, array $input, string $action): BankAccount {
		$companyId = $account->getCompanyId();
		$v = new Validator($input);
		$name = $v->string('name', true, 100);
		$iban = $v->iban('iban');
		$bic = $v->bic('bic');
		$ledger = $v->string('ledgerAccount', false, 9);
		if ($ledger !== null && (preg_match('/^\d{1,9}$/', $ledger) !== 1 || (int)$ledger === 0)) {
			$v->addError('ledgerAccount', 'Invalid account');
		}
		$archived = $v->bool('archived', (bool)$account->getArchived());
		if ($iban !== null) {
			foreach ($this->accounts->findByCompany($companyId) as $other) {
				if ($other->getIban() === $iban && $other->getId() !== $account->getId()) {
					$v->addError('iban', 'Another bank account has this IBAN');
				}
			}
		}
		$v->throwIfInvalid();
		return $this->atomic(function () use ($userId, $account, $action, $companyId, $name, $iban, $bic, $ledger, $archived): BankAccount {
			$account->setName((string)$name);
			$account->setIban($iban);
			$account->setBic($bic);
			$account->setLedgerAccount($ledger);
			$account->setArchived($archived);
			$account->setUpdatedAt($this->time->getTime());
			$account = $account->getId() === null ? $this->accounts->insert($account) : $this->accounts->update($account);
			$this->audit->record($companyId, $userId, 'bank_account', (int)$account->getId(), $action, $account->jsonSerialize());
			return $account;
		}, $this->db);
	}
}
