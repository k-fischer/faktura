<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<SepaRunItem>
 */
class SepaRunItemMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_sepa_run_items', SepaRunItem::class);
	}

	/** @return list<SepaRunItem> */
	public function findByRun(int $companyId, int $runId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('run_id', $qb->createNamedParameter($runId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Items of runs in the given status, keyed by document id (pending
	 * collections must not be collected twice).
	 *
	 * @param list<string> $statuses
	 * @return array<int, SepaRunItem>
	 */
	public function findByDocumentInRunStatus(int $companyId, array $statuses): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.*')
			->from($this->getTableName(), 'i')
			->innerJoin('i', 'faktura_sepa_runs', 'r', $qb->expr()->eq('r.id', 'i.run_id'))
			->where($qb->expr()->eq('i.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('r.status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNull('i.returned_on'));
		$result = [];
		foreach ($this->findEntities($qb) as $item) {
			$result[$item->getDocumentId()] = $item;
		}
		return $result;
	}

	/** Number of items (in any run) that use the mandate. */
	public function countByMandate(int $companyId, int $mandateId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('mandate_id', $qb->createNamedParameter($mandateId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * Id of the newest run (other than $exceptRunId) that is not cancelled
	 * and collects from the mandate, or null.
	 */
	public function latestActiveRunForMandate(int $companyId, int $mandateId, int $exceptRunId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.run_id')
			->from($this->getTableName(), 'i')
			->innerJoin('i', 'faktura_sepa_runs', 'r', $qb->expr()->eq('r.id', 'i.run_id'))
			->where($qb->expr()->eq('i.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('i.mandate_id', $qb->createNamedParameter($mandateId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('i.run_id', $qb->createNamedParameter($exceptRunId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('r.status', $qb->createNamedParameter(SepaRun::STATUS_CANCELLED)))
			->orderBy('i.run_id', 'DESC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id === false ? null : (int)$id;
	}

	/**
	 * Items of runs that were not cancelled, grouped by EndToEndId (for
	 * recognising return debits in bank statements).
	 *
	 * @return array<string, list<SepaRunItem>>
	 */
	public function findCollectedByEndToEndId(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.*')
			->from($this->getTableName(), 'i')
			->innerJoin('i', 'faktura_sepa_runs', 'r', $qb->expr()->eq('r.id', 'i.run_id'))
			->where($qb->expr()->eq('i.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('r.status', $qb->createNamedParameter(SepaRun::STATUS_CANCELLED)))
			->orderBy('i.id', 'ASC');
		$result = [];
		foreach ($this->findEntities($qb) as $item) {
			$result[$item->getEndToEndId()][] = $item;
		}
		return $result;
	}
}
