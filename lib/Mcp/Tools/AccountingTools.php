<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\ToolResult;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\CashBasisService;

/** Exports for the tax office and accounting software. */
class AccountingTools implements ToolProvider {
	public function __construct(
		private AccountingExportService $export,
		private CashBasisService $cashBasis,
	) {
	}

	public function tools(): array {
		$period = [
			'format' => Schema::string('datev (Germany) or rzl (Austria)', ['datev', 'rzl']),
			'year' => Schema::int('Year'),
			'period' => Schema::string('Month "01".."12", quarter "Q1".."Q4" or "year"'),
		];
		return [
			new Tool('preview_accounting_export', 'exports', 'Preview accounting export',
				'What an accounting export (DATEV or RZL) of a period would contain, and missing account settings.',
				Schema::company($period, ['format', 'year', 'period']),
				fn (Args $a, string $u) => $this->export->preview($u, $a->companyId(), $a->string('format'), $a->int('year'), $a->string('period')),
				readOnly: true, idempotent: true),
			new Tool('get_accounting_export', 'exports', 'Get accounting export',
				'The accounting export file (DATEV EXTF or RZL import; with receipts=true a ZIP with receipt images for DATEV).',
				Schema::company($period + ['receipts' => Schema::bool('DATEV: include receipt images (ZIP)')], ['format', 'year', 'period']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$result = $this->export->export($u, $companyId, $a->string('format'), $a->int('year'), $a->string('period'), $a->bool('receipts'));
					$mime = str_ends_with($result['name'], '.zip') ? 'application/zip' : 'text/plain';
					return ToolResult::file('faktura://companies/' . $companyId . '/accounting-export/' . rawurlencode($result['name']), $mime, $result['content'],
						['filename' => $result['name'], 'size' => strlen($result['content']), 'encoding' => $mime === 'text/plain' ? 'windows-1252' : null]);
				}, readOnly: true, idempotent: true),
			new Tool('get_cash_basis_csv', 'exports', 'Get income/expense CSV',
				'All entries of the cash-basis report of a year as CSV (semicolon, decimal comma).',
				Schema::company(['year' => Schema::int('Year')], ['year']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$name = sprintf('Einnahmen-Ausgaben-%d.csv', $a->int('year'));
					return ToolResult::textFile('faktura://companies/' . $companyId . '/cash-basis/' . $name, 'text/csv',
						$this->cashBasis->csv($u, $companyId, $a->int('year')), ['filename' => $name]);
				}, readOnly: true, idempotent: true),
		];
	}
}
