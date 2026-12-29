<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Administrator controls for opt-in write confirmation waivers.
 * @var \OCP\IL10N $l app translator
 */
?>
<div class="section mcp-block" id="mcp-confirmation-policies">
	<h2><?php p($l->t('Write confirmation policies')); ?></h2>
	<p class="mcp-hint"><?php p($l->t('Writes require confirmation by default. A policy allows the selected operation to run immediately for the listed users or groups, subject to their existing permissions. Prompt injection can trigger an eligible write. Each use sends a warning to the server log. It also sends an entry to the audit log, kept only when the Auditing / Logging app is enabled and the server log accepts the Info level for it.')); ?></p>
	<p class="mcp-hint"><?php p($l->t('Deleting a user or group revokes the policies that reference them.')); ?></p>
	<ul id="mcp-confirmation-policy-list" aria-label="<?php p($l->t('Write confirmation policies')); ?>"></ul>
	<form id="mcp-confirmation-policy-form">
		<p>
			<label for="mcp-confirmation-operation"><?php p($l->t('Operation')); ?></label>
			<select id="mcp-confirmation-operation" name="operation">
				<?php foreach (\OCA\Mcp\Mcp\Confirmation\ConfirmationPolicy::OPERATIONS as $operation) { ?>
					<option value="<?php p($operation); ?>"><?php p(\OCA\Mcp\Mcp\Tools\ToolPresentation::title($operation)); ?></option>
				<?php } ?>
			</select>
		</p>
		<p>
			<label for="mcp-confirmation-users"><?php p($l->t('User IDs (comma-separated)')); ?></label>
			<input id="mcp-confirmation-users" name="users" type="text">
			<label for="mcp-confirmation-groups"><?php p($l->t('Group IDs (comma-separated)')); ?></label>
			<input id="mcp-confirmation-groups" name="groups" type="text">
		</p>
		<div id="mcp-confirmation-destination" hidden>
			<p><?php p($l->t('Use a folder path inside each user’s private local Files. The immediate parent of the new item must already exist.')); ?></p>
			<label for="mcp-confirmation-folder"><?php p($l->t('Folder')); ?></label>
			<input id="mcp-confirmation-folder" name="folder" type="text" placeholder="/Automation" maxlength="1024">
		</div>
		<div id="mcp-confirmation-limits" hidden>
			<label for="mcp-confirmation-bytes"><?php p($l->t('Maximum file size (bytes)')); ?></label>
			<input id="mcp-confirmation-bytes" name="maxBytes" type="number" min="1" max="1048576" value="65536">
			<label for="mcp-confirmation-extensions"><?php p($l->t('Extensions (optional, comma-separated)')); ?></label>
			<input id="mcp-confirmation-extensions" name="extensions" type="text" placeholder="md, json">
		</div>
		<button type="submit" class="primary"><?php p($l->t('Enable policy')); ?></button>
	</form>
	<p id="mcp-confirmation-policy-status" role="status"></p>
</div>
