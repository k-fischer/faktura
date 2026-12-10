<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<BankAccount>
 */
class BankAccountMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_bank_accounts', BankAccount::class);
	}

	/** @return list<BankAccount> active accounts first, then by name */
	public function findByCompany(int $companyId, bool $withArchived = true): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if (!$withArchived) {
			$qb->andWhere($qb->expr()->orX($qb->expr()->isNull('archived'), $qb->expr()->eq('archived', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))));
		}
		$qb->orderBy('archived', 'ASC')->addOrderBy('name', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
