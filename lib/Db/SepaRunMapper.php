<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<SepaRun>
 */
class SepaRunMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_sepa_runs', SepaRun::class);
	}

	/** @return list<SepaRun> newest first, without loading the XML */
	public function findRecent(int $companyId, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'company_id', 'message_id', 'collection_date', 'pain_version', 'status', 'item_count', 'total', 'currency', 'created_by', 'created_at', 'updated_at')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
