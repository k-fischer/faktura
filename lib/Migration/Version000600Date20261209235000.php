<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Companies with several members need one place for archived files:
 * companies.archive_user_id is the Nextcloud user in whose files PDFs and XML
 * are stored. Existing companies get their first owner.
 */
class Version000600Date20261209235000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_companies');
		if ($table->hasColumn('archive_user_id')) {
			return null;
		}
		$table->addColumn('archive_user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('company_id', 'user_id')
			->from('faktura_company_users')
			->where($qb->expr()->eq('role', $qb->createNamedParameter('owner')))
			->orderBy('id', 'ASC');
		$first = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$first[(int)$row['company_id']] ??= (string)$row['user_id'];
		}
		$result->closeCursor();
		foreach ($first as $companyId => $userId) {
			$update = $this->db->getQueryBuilder();
			$update->update('faktura_companies')
				->set('archive_user_id', $update->createNamedParameter($userId))
				->where($update->expr()->eq('id', $update->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($update->expr()->isNull('archive_user_id'))
				->executeStatement();
		}
	}
}
