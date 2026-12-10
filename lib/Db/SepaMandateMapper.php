<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<SepaMandate>
 */
class SepaMandateMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_sepa_mandates', SepaMandate::class);
	}

	/**
	 * Mandates of a customer whose stored status is "active", newest first.
	 *
	 * The 36-month expiry is not persisted by a background job, so callers
	 * must still check MandateLifecycle::isUsableOn() for the collection date.
	 *
	 * @return list<SepaMandate>
	 */
	public function findActiveByCustomer(int $companyId, int $customerId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('customer_id', $qb->createNamedParameter($customerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(SepaMandate::STATUS_ACTIVE, IQueryBuilder::PARAM_STR)))
			->orderBy('signed_on', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * All mandates of the company (optionally of one customer), newest first.
	 *
	 * @return list<SepaMandate>
	 */
	public function findByCompany(int $companyId, ?int $customerId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if ($customerId !== null) {
			$qb->andWhere($qb->expr()->eq('customer_id', $qb->createNamedParameter($customerId, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('signed_on', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(2000);
		return $this->findEntities($qb);
	}

	public function referenceExists(int $companyId, string $reference, ?int $exceptId = null): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('mandate_reference', $qb->createNamedParameter($reference)));
		if ($exceptId !== null) {
			$qb->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($exceptId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->setMaxResults(1)->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}
}
