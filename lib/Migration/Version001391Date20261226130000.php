<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\Service\FixedCostService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Drafts from before source_file_id: their receipt is a file of a user, too.
 * Without the source it would be taken for one from the archive.
 *
 * And drafts of fixed costs that wait for their due day to be booked: one
 * whose receipt was removed waits for a receipt again, one with an unusual
 * amount for a person.
 */
class Version001391Date20261226130000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_expenses')
			->set('source_file_id', 'file_id')
			->where($qb->expr()->eq('status', $qb->createNamedParameter('draft')))
			->andWhere($qb->expr()->isNull('source_file_id'))
			->andWhere($qb->expr()->isNotNull('file_id'))
			// The contract of a fixed cost is in the archive
			->andWhere($qb->expr()->isNull('fixed_cost_id'))
			->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->select('e.id', 'e.file_id', 'e.source_file_id', 'e.gross_total', 'f.variable_amount')
			->selectAlias('f.gross_total', 'expected')
			->from('faktura_expenses', 'e')
			->innerJoin('e', 'faktura_fixed_costs', 'f', $qb->expr()->eq('f.id', 'e.fixed_cost_id'))
			->where($qb->expr()->eq('e.status', $qb->createNamedParameter('draft')))
			->andWhere($qb->expr()->eq('e.fixed_cost_state', $qb->createNamedParameter(FixedCostService::STATE_READY)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		foreach ($rows as $row) {
			$state = match (true) {
				$row['file_id'] === null => FixedCostService::STATE_MISSING,
				$row['source_file_id'] !== null && (bool)$row['variable_amount'] && !FixedCostService::isUsual((int)$row['gross_total'], [(int)$row['expected']]) => FixedCostService::STATE_REVIEW,
				default => null,
			};
			if ($state !== null) {
				$qb = $this->db->getQueryBuilder();
				$qb->update('faktura_expenses')
					->set('fixed_cost_state', $qb->createNamedParameter($state))
					->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
		}
	}
}
