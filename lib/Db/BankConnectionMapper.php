<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<BankConnection>
 */
class BankConnectionMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_bank_connections', BankConnection::class);
	}

	/** @return list<BankConnection> */
	public function findByCompany(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Connections of all companies that are not done for (background job).
	 *
	 * @return list<BankConnection>
	 */
	public function findForJob(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter([BankConnection::STATUS_ACTIVE, BankConnection::STATUS_PENDING], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('company_id', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @throws DoesNotExistException */
	public function findByAuthState(string $state): BankConnection {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('auth_state', $qb->createNamedParameter($state)));
		return $this->findEntity($qb);
	}

	/** @return list<BankConnection> */
	public function findByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntities($qb);
	}

	/**
	 * Marks a connection as syncing unless another run holds it (a run that
	 * started before $staleBefore is considered crashed).
	 */
	public function claim(int $id, int $now, int $staleBefore): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('running_since', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('running_since'),
				$qb->expr()->lt('running_since', $qb->createNamedParameter($staleBefore, IQueryBuilder::PARAM_INT)),
			));
		return $qb->executeStatement() === 1;
	}
}
