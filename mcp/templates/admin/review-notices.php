<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
/**
 * Review notices of the administrator settings (Settings\Review\ReviewNotices), each dismissible once reviewed by
 * src/admin/review/notices.js. The words of each notice come from templates/admin/review/<id>.php; this block only
 * draws them, the same way for every notice: the warning bar, an MDI icon, the list folded, one dismiss.
 * @var array<string, mixed> $_ settings parameters, with reviewNotices
 * @var \OCP\IL10N $l app translator
 */
?>
<?php if (($_['grantFoldBlocked'] ?? []) !== []) {
	$blockedApps = array_map(static fn (string $module): string => match ($module) {
		'calendar' => $l->t('Calendar'),
		'mail' => $l->t('Mail'),
		default => ucfirst($module),
	}, $_['grantFoldBlocked']);
?>
    <div class="mcp-note mcp-note-error mcp-review-notice" id="mcp-grant-fold-blocked">
        <svg class="mcp-review-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12,2L1,21H23M12,6L19.53,19H4.47M11,10V14H13V10M11,16V18H13V16"/></svg>
        <div class="mcp-review-body">
            <p role="alert"><?php p($l->t('MCP access is paused for %s because the permission migration did not finish.', [implode(', ', $blockedApps)])); ?></p>
            <p class="mcp-review-status" aria-live="polite"></p>
        </div>
        <button type="button" class="mcp-grant-fold-retry"><?php p($l->t('Try again')); ?></button>
    </div>
<?php } ?>
<?php foreach ($_['reviewNotices'] ?? [] as $notice) { ?>
<?php if (!in_array($notice['id'], \OCA\Mcp\Settings\Review\ReviewNotices::IDS, true)) { continue; } ?>
<?php $view = require __DIR__ . '/review/' . $notice['id'] . '.php'; ?>
    <div class="mcp-note mcp-note-warning mcp-review-notice" role="status" data-notice-id="<?php p($notice['id']); ?>">
        <svg class="mcp-review-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12,2L1,21H23M12,6L19.53,19H4.47M11,10V14H13V10M11,16V18H13V16"/></svg>
        <div class="mcp-review-body">
            <p><strong><?php p($view['title']); ?></strong></p>
            <p><?php p($view['intro']); ?></p>
            <details class="mcp-review-details">
                <summary><?php p($l->n('Show %n policy', 'Show %n policies', $notice['total'])); ?></summary>
                <ul class="mcp-review-list">
                    <?php foreach ($view['lines'] as $line) { ?>
                        <li><?php p($line); ?></li>
                    <?php } ?>
                </ul>
                <?php if ($notice['total'] > count($view['lines'])) { ?>
                    <p class="mcp-hint"><?php p($l->n('%n more entry is not listed here.', '%n more entries are not listed here.', $notice['total'] - count($view['lines']))); ?></p>
                <?php } ?>
            </details>
            <p class="mcp-review-status" aria-live="polite"></p>
        </div>
        <button type="button" class="mcp-review-dismiss"><?php p($l->t('Dismiss')); ?></button>
    </div>
<?php } ?>
