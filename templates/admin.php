<?php
// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<style>
	#faktura-admin-mcp .faktura-mcp-group-item { margin-bottom: 14px; }
	#faktura-admin-mcp .faktura-mcp-group-item label { font-weight: bold; }
	#faktura-admin-mcp .faktura-mcp-group-hint,
	#faktura-admin-mcp .faktura-mcp-group-tools { margin: 6px 0 0 30px !important; }
	#faktura-admin-mcp .faktura-mcp-group-tools { font-family: monospace; font-size: 0.85em; color: var(--color-text-maxcontrast); }
	#faktura-admin-mcp .faktura-mcp-switch {
		max-width: 720px; margin: 16px 0 24px; padding: 14px 18px;
		border: 2px solid var(--color-border-dark); border-left-width: 6px;
		border-radius: var(--border-radius-large); background: var(--color-background-hover);
	}
	#faktura-admin-mcp .faktura-mcp-switch.is-on { border-color: var(--color-success); }
	#faktura-admin-mcp .faktura-mcp-switch label { font-size: 1.15em; font-weight: bold; }
	#faktura-admin-mcp .faktura-mcp-switch .settings-hint { margin: 6px 0 0 30px; }
	#faktura-admin-mcp fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
	#faktura-admin-mcp fieldset:disabled { opacity: 0.5; }
</style>
<div id="faktura-admin-mcp" class="section" data-endpoint="<?php p($_['endpoint']); ?>">
	<h2><?php p($l->t('MCP server for AI assistants')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('With the Model Context Protocol (MCP), AI assistants such as Claude can work with Faktura: answer questions about invoices and customers or prepare drafts. Every user connects with their own Nextcloud app password and only sees the companies they are a member of, with the same rights as in the app.')); ?>
	</p>

	<div id="faktura-mcp-switch" class="faktura-mcp-switch<?php if ($_['enabled']) {
		print_unescaped(' is-on');
	} ?>">
		<input type="checkbox" id="faktura-mcp-enabled" class="checkbox" <?php if ($_['enabled']) {
			print_unescaped('checked');
		} ?>>
		<label for="faktura-mcp-enabled"><?php p($l->t('Enable MCP server')); ?></label>
		<p id="faktura-mcp-state-off" class="settings-hint" <?php if ($_['enabled']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('The MCP server is off: AI assistants cannot access Faktura. Only enable it if users of this Nextcloud really want to work with Faktura through an AI assistant.')); ?></p>
		<p id="faktura-mcp-state-on" class="settings-hint" <?php if (!$_['enabled']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('The MCP server is on: users can connect AI assistants with an app password, limited to the tools allowed below.')); ?></p>
	</div>

	<fieldset id="faktura-mcp-details" <?php if (!$_['enabled']) {
		print_unescaped('disabled');
	} ?>>
	<p>
		<label for="faktura-mcp-endpoint"><?php p($l->t('Server address for MCP clients')); ?></label><br>
		<input type="text" id="faktura-mcp-endpoint" readonly value="<?php p($_['endpoint']); ?>" style="width: min(100%, 560px);">
	</p>
	<p class="settings-hint">
		<?php p($l->t('Authentication: create an app password under Personal settings → Security → Devices & sessions and send it as "Authorization: Bearer <app password>" (or with HTTP Basic auth and the user name).')); ?>
	</p>

	<h3><?php p($l->t('Allowed tools')); ?></h3>
	<p class="settings-hint">
		<?php p($l->t('By default only reading and creating drafts is allowed. Everything else changes data, issues documents or sends e-mail on behalf of the user; enable it only if your users want that.')); ?>
	</p>
	<ul id="faktura-mcp-groups">
		<?php foreach ($_['groups'] as $key => [$label, $description, $default]) { ?>
			<li class="faktura-mcp-group-item">
				<input type="checkbox" id="faktura-mcp-group-<?php p($key); ?>" class="checkbox faktura-mcp-group" value="<?php p($key); ?>"
					<?php if (in_array($key, $_['enabledGroups'], true)) {
						print_unescaped('checked');
					} ?>>
				<label for="faktura-mcp-group-<?php p($key); ?>">
					<?php p($l->t($label)); ?><?php if ($default) { ?> <em>(<?php p($l->t('default')); ?>)</em><?php } ?>
				</label>
				<p class="settings-hint faktura-mcp-group-hint"><?php p($l->t($description)); ?></p>
				<p class="faktura-mcp-group-tools"><?php p(implode(', ', $_['toolNames'][$key] ?? [])); ?></p>
			</li>
		<?php } ?>
	</ul>
	</fieldset>
	<p><span id="faktura-mcp-status" class="msg" aria-live="polite"></span></p>
</div>
