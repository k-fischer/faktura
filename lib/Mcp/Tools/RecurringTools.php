<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Recurring\Schedule;
use OCA\Faktura\Service\RecurringService;

/** Recurring invoices (Abo-Rechnungen). */
class RecurringTools implements ToolProvider {
	public function __construct(
		private RecurringService $recurring,
		private McpSettings $settings,
	) {
	}

	public function tools(): array {
		$settings = [
			'frequency' => Schema::string('How often', array_keys(Schedule::FREQUENCIES)),
			'startDate' => Schema::date('First invoice date'),
			'endDate' => Schema::date('Last possible invoice date (optional)'),
			'mode' => Schema::string('draft = create drafts, finalize = issue automatically, send = issue and e-mail automatically', RecurringService::MODES),
			'active' => Schema::bool('Schedule is active'),
		];
		return [
			new Tool('list_recurring_invoices', 'read', 'List recurring invoices',
				'Schedules of recurring invoices with their template (a document of status "template", editable with update_document_draft) and next date.',
				Schema::company(),
				fn (Args $a, string $u) => $this->recurring->list($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('create_recurring_invoice', 'recurring', 'Create recurring invoice',
				'Creates a schedule from an existing invoice or quote, which is copied into a template.',
				Schema::company(['documentId' => Schema::int('Invoice or quote to copy')] + $settings, ['documentId', 'frequency', 'startDate']),
				function (Args $a, string $u): array {
					$input = $a->input(['companyId', 'documentId']);
					$this->settings->requireGroupsOfSchedule($input['mode'] ?? 'draft');
					return $this->recurring->createFromDocument($u, $a->companyId(), $a->int('documentId'), $input);
				}),
			new Tool('update_recurring_invoice', 'recurring', 'Update recurring invoice',
				'Changes the schedule (not the template). Fields not given stay.',
				Schema::company(['id' => Schema::int('ID of the schedule')] + $settings, ['id']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$current = $this->recurring->get($u, $companyId, $a->int('id'));
					$base = array_intersect_key($current, array_flip(['frequency', 'startDate', 'endDate', 'mode', 'active']));
					foreach (['startDate', 'endDate'] as $date) {
						$base[$date] = isset($base[$date]) ? substr((string)$base[$date], 0, 10) : null;
					}
					$input = array_merge($base, $a->input());
					// Pausing is always possible
					if ($a->input() !== ['active' => false]) {
						$this->settings->requireGroupsOfSchedule($input['mode'] ?? $base['mode']);
					}
					return $this->recurring->update($u, $companyId, $a->int('id'), $input);
				}, idempotent: true),
			new Tool('delete_recurring_invoice', 'recurring', 'Delete recurring invoice',
				'Deletes the schedule and its template; invoices already created stay.',
				Schema::company(['id' => Schema::int('ID of the schedule')], ['id']),
				function (Args $a, string $u): array {
					$this->recurring->delete($u, $a->companyId(), $a->int('id'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),
		];
	}
}
