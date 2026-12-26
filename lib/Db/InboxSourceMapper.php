<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<InboxSource>
 */
class InboxSourceMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_inbox_sources', InboxSource::class);
	}

	/** @return list<InboxSource> */
	public function findByCompany(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Enabled sources of all companies (background job).
	 *
	 * @return list<InboxSource>
	 */
	public function findEnabled(?int $companyId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('id', 'ASC');
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * All sources, for the admin's occ command.
	 *
	 * @return list<InboxSource>
	 */
	public function findAllSources(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<InboxSource> */
	public function findByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		return $this->findEntities($qb);
	}

	/**
	 * Marks a source as running unless another run holds it (a run that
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

	/** Stores the outcome of a run and releases it. */
	public function finishRun(int $id, int $now, ?string $state, ?string $error, string $result): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('running_since', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('last_run_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('last_error', $qb->createNamedParameter($error))
			->set('last_result', $qb->createNamedParameter($result))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if ($state !== null) {
			$qb->set('state', $qb->createNamedParameter($state));
		}
		$qb->executeStatement();
	}
}
