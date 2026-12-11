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
</style>
<div id="faktura-admin-mcp" class="section" data-endpoint="<?php p($_['endpoint']); ?>">
	<h2><?php p($l->t('MCP server for AI assistants')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('With the Model Context Protocol (MCP), AI assistants such as Claude can work with Faktura: answer questions about invoices and customers or prepare drafts. Every user connects with their own Nextcloud app password and only sees the companies they are a member of, with the same rights as in the app.')); ?>
	</p>

	<p>
		<input type="checkbox" id="faktura-mcp-enabled" class="checkbox" <?php if ($_['enabled']) {
			print_unescaped('checked');
		} ?>>
		<label for="faktura-mcp-enabled"><?php p($l->t('Enable MCP server')); ?></label>
	</p>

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
	<p><span id="faktura-mcp-status" class="msg" aria-live="polite"></span></p>
</div>
