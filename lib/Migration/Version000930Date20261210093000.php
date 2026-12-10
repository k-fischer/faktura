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
 * Several bank accounts per company. Each account has its own CSV column
 * mapping and optionally its own G/L account for the booking export.
 * Imports, bank entries and payments from the bank import remember the
 * account.
 *
 * Existing companies with a bank IBAN, a stored CSV mapping or imports get
 * one account with these data; their imports, entries and imported payments
 * are assigned to it.
 */
class Version000930Date20261210093000 extends SimpleMigrationStep {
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
		if (!$schema->hasTable('faktura_bank_accounts')) {
			$t = $schema->createTable('faktura_bank_accounts');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['length' => 100]);
			$t->addColumn('iban', Types::STRING, ['length' => 34, 'notnull' => false]);
			$t->addColumn('bic', Types::STRING, ['length' => 11, 'notnull' => false]);
			$t->addColumn('ledger_account', Types::STRING, ['length' => 9, 'notnull' => false]);
			$t->addColumn('csv_mapping', Types::TEXT, ['notnull' => false]);
			$t->addColumn('archived', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'faktura_bacc_company');
		}
		foreach (['faktura_bank_imports' => 'faktura_bimp_account', 'faktura_bank_entries' => 'faktura_bent_account', 'faktura_payments' => 'faktura_pay_account'] as $name => $index) {
			$table = $schema->getTable($name);
			if (!$table->hasColumn('bank_account_id')) {
				$table->addColumn('bank_account_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
				$table->addIndex(['company_id', 'bank_account_id'], $index);
			}
		}
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$withAccount = [];
		$qb = $this->db->getQueryBuilder();
		$result = $qb->selectDistinct('company_id')->from('faktura_bank_accounts')->executeQuery();
		while (($id = $result->fetchOne()) !== false) {
			$withAccount[(int)$id] = true;
		}
		$result->closeCursor();

		$withImports = [];
		$qb = $this->db->getQueryBuilder();
		$result = $qb->selectDistinct('company_id')->from('faktura_bank_imports')->executeQuery();
		while (($id = $result->fetchOne()) !== false) {
			$withImports[(int)$id] = true;
		}
		$result->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id', 'iban', 'bic', 'bank_csv_mapping')->from('faktura_companies')->executeQuery();
		$companies = $result->fetchAll();
		$result->closeCursor();
		$now = time();
		foreach ($companies as $c) {
			$companyId = (int)$c['id'];
			$iban = $c['iban'] !== null && $c['iban'] !== '' ? (string)$c['iban'] : null;
			$mapping = $c['bank_csv_mapping'] !== null && $c['bank_csv_mapping'] !== '' ? (string)$c['bank_csv_mapping'] : null;
			if (isset($withAccount[$companyId]) || ($iban === null && $mapping === null && !isset($withImports[$companyId]))) {
				continue;
			}
			$insert = $this->db->getQueryBuilder();
			$insert->insert('faktura_bank_accounts')->values([
				'company_id' => $insert->createNamedParameter($companyId, IQueryBuilder::PARAM_INT),
				'name' => $insert->createNamedParameter('Bankkonto'),
				'iban' => $insert->createNamedParameter($iban),
				'bic' => $insert->createNamedParameter($c['bic'] !== '' ? $c['bic'] : null),
				'csv_mapping' => $insert->createNamedParameter($mapping),
				'archived' => $insert->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'created_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
				'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$accountId = $insert->getLastInsertId();
			foreach (['faktura_bank_imports', 'faktura_bank_entries'] as $table) {
				$update = $this->db->getQueryBuilder();
				$update->update($table)
					->set('bank_account_id', $update->createNamedParameter($accountId, IQueryBuilder::PARAM_INT))
					->where($update->expr()->eq('company_id', $update->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
					->andWhere($update->expr()->isNull('bank_account_id'))
					->executeStatement();
			}
			// Payments booked from the bank import carry the entry's fingerprint
			$update = $this->db->getQueryBuilder();
			$update->update('faktura_payments')
				->set('bank_account_id', $update->createNamedParameter($accountId, IQueryBuilder::PARAM_INT))
				->where($update->expr()->eq('company_id', $update->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($update->expr()->isNotNull('transaction_fingerprint'))
				->andWhere($update->expr()->isNull('bank_account_id'))
				->executeStatement();
		}
	}
}
