<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
/** Overview panel of the administrator settings.
 * @var array<string, mixed> $_ settings parameters
 * @var \OCP\IL10N $l app translator
 */
?>
    <div role="tabpanel" id="mcp-panel-overview" aria-labelledby="mcp-tab-overview" class="mcp-tab-panel" tabindex="0">
<?php require __DIR__ . '/review-notices.php'; ?>
    <div class="section mcp-block" id="mcp-block-status">
        <h2><?php p($l->t('Status')); ?></h2>
        <div class="mcp-cards">
            <div class="mcp-card mcp-card-wide">
                <span class="mcp-card-label"><?php p($l->t('Endpoint')); ?></span>
                <span class="mcp-endpoint">
                    <code id="mcp-endpoint"><?php p($_['endpoint']); ?></code>
                    <button type="button" class="mcp-copy" data-copy="mcp-endpoint"><?php p($l->t('Copy')); ?></button>
                </span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Service')); ?></span>
                <span>
                    <input type="checkbox" class="checkbox" id="mcp-service" <?php if ($_['serviceEnabled']) { print_unescaped('checked'); } ?>>
                    <label for="mcp-service"><?php p($l->t('MCP service enabled')); ?></label>
                    <span class="mcp-status" id="mcp-service-status" aria-live="polite"></span>
                </span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Chat views')); ?></span>
                <span>
                    <input type="checkbox" class="checkbox" id="mcp-chat-apps" aria-describedby="mcp-chat-apps-status" <?php if ($_['chatAppsEnabled']) { print_unescaped('checked'); } ?>>
                    <label for="mcp-chat-apps"><?php p($l->t('Show views in compatible chats')); ?></label>
                    <span class="mcp-status" id="mcp-chat-apps-status" role="status"></span>
                </span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Activity')); ?></span>
                <span>
                    <input type="checkbox" class="checkbox" id="mcp-write-activity" aria-describedby="mcp-write-activity-hint mcp-write-activity-status" <?php if ($_['writeActivityEnabled']) { print_unescaped('checked'); } ?>>
                    <label for="mcp-write-activity"><?php p($l->t('Show actions through MCP in Activity')); ?></label>
                    <span class="mcp-status" id="mcp-write-activity-status" role="status"></span>
                </span>
                <span class="mcp-hint" id="mcp-write-activity-hint"><?php p($l->t('Each user sees only their own actions, with the tool and the app, never titles or content.')); ?></span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Audit log')); ?></span>
                <span>
                    <input type="checkbox" class="checkbox" id="mcp-write-audit" aria-describedby="mcp-write-audit-hint mcp-write-audit-status" <?php if ($_['writeAuditEnabled']) { print_unescaped('checked'); } ?>>
                    <label for="mcp-write-audit"><?php p($l->t('Record actions through MCP in the audit log')); ?></label>
                    <span class="mcp-status" id="mcp-write-audit-status" role="status"></span>
                </span>
                <span class="mcp-hint" id="mcp-write-audit-hint"><?php p($l->t('Records the account, tool, app and result for the actions of all users. When an item is confirmed, the log also includes its type and ID. Titles, paths and content are omitted. The Auditing / Logging app decides where the log is and how long it is kept.')); ?></span>
<?php if ($_['auditLogState'] === 'app'): ?>
                <span class="mcp-hint" id="mcp-write-audit-missing"><?php p($l->t('Nothing is recorded now: the Auditing / Logging app, which comes with Nextcloud, is disabled.')); ?> <a href="<?php p($_['auditAppUrl']); ?>"><?php p($l->t('Open Apps')); ?></a></span>
<?php elseif ($_['auditLogState'] === 'level'): ?>
                <span class="mcp-hint" id="mcp-write-audit-missing"><?php p($l->t('Nothing is recorded now: the log level of the server discards these entries. Set it to Info in Logging. The server log will also grow faster.')); ?> <a href="<?php p($_['logLevelUrl']); ?>"><?php p($l->t('Open Logging')); ?></a></span>
<?php elseif ($_['auditLogState'] === 'conditional'): ?>
                <span class="mcp-hint" id="mcp-write-audit-missing"><?php p($l->t('Custom log conditions are set on this server. Which entries are kept depends on the rules that apply to each entry and on the global log level. Check them in Logging.')); ?> <a href="<?php p($_['logLevelUrl']); ?>"><?php p($l->t('Open Logging')); ?></a></span>
<?php endif; ?>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('App version')); ?></span>
                <span class="mcp-card-value"><?php p($_['version']); ?></span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Eligible users')); ?></span>
                <span class="mcp-card-value" id="mcp-count-eligible"><?php p($_['eligibleUsers'] === null ? '—' : (string)$_['eligibleUsers']); ?></span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Connected users')); ?></span>
                <span class="mcp-card-value" id="mcp-count-connected"><?php p($_['connectedUsers'] === null ? '—' : (string)$_['connectedUsers']); ?></span>
                <span class="mcp-hint"><?php p($l->t('Eligible users who activated their connection.')); ?></span>
            </div>
            <div class="mcp-card">
                <span class="mcp-card-label"><?php p($l->t('Active connections')); ?></span>
                <span class="mcp-card-value" id="mcp-count-connections"><?php p((string)$_['activeConnections']); ?></span>
            </div>
            <div class="mcp-card mcp-card-wide">
                <label class="mcp-card-label" for="mcp-checkout-limit"><?php p($l->t('Checkout upload limit')); ?></label>
                <span>
                    <input type="number" id="mcp-checkout-limit" class="mcp-checkout-limit" min="1" max="102400" step="1" inputmode="numeric" aria-describedby="mcp-checkout-limit-info">
                    <span><?php p($l->t('MiB')); ?></span>
                    <button type="button" id="mcp-checkout-limit-save"><?php p($l->t('Save')); ?></button>
                    <span class="mcp-status" id="mcp-checkout-limit-status" aria-live="polite"></span>
                </span>
                <span class="mcp-hint" id="mcp-checkout-limit-info"></span>
                <label class="mcp-card-label" for="mcp-inline-limit"><?php p($l->t('File size limit inside a call')); ?></label>
                <span>
                    <input type="number" id="mcp-inline-limit" class="mcp-checkout-limit" min="1" max="4096" step="1" inputmode="numeric" aria-describedby="mcp-inline-limit-info">
                    <span><?php p($l->t('KiB')); ?></span>
                    <button type="button" id="mcp-inline-limit-save"><?php p($l->t('Save')); ?></button>
                    <span class="mcp-status" id="mcp-inline-limit-status" aria-live="polite"></span>
                </span>
                <span class="mcp-hint" id="mcp-inline-limit-info"></span>
            </div>
            <div class="mcp-card mcp-card-wide">
                <label class="mcp-card-label" for="mcp-file-read-limit"><?php p($l->t('File read limit')); ?></label>
                <span>
                    <input type="number" id="mcp-file-read-limit" class="mcp-checkout-limit" min="1" max="102400" step="1" inputmode="numeric" aria-describedby="mcp-file-read-limit-info">
                    <span><?php p($l->t('MiB')); ?></span>
                    <button type="button" id="mcp-file-read-limit-save"><?php p($l->t('Save')); ?></button>
                    <span class="mcp-status" id="mcp-file-read-limit-status" aria-live="polite"></span>
                </span>
                <span class="mcp-hint" id="mcp-file-read-limit-info"></span>
            </div>
            <div class="mcp-card mcp-card-wide" id="mcp-chat-attachments">
                <span class="mcp-card-label" id="mcp-chat-attachments-title"><?php p($l->t('Chat attachments')); ?></span>
                <label><input type="checkbox" id="mcp-chat-attachments-enabled"> <?php p($l->t('Let the AI save files attached in the chat (needs the files.import_url permission per user)')); ?></label>
                <label for="mcp-chat-attachments-hosts"><?php p($l->t('Allowed origins, one exact host name per line')); ?></label>
                <textarea id="mcp-chat-attachments-hosts" rows="3" spellcheck="false" aria-describedby="mcp-chat-attachments-hosts-hint mcp-chat-attachments-info"></textarea>
                <span class="mcp-hint" id="mcp-chat-attachments-hosts-hint"><?php p($l->t('OpenAI attachment hosts include %s. If a host is refused, the error shows the exact name to allow.', ['files.oaiusercontent.com, sdmntprcentralus.oaiusercontent.com, oaisdmntprcentralus.blob.core.windows.net'])); ?></span>
                <span>
                    <label for="mcp-chat-attachments-limit"><?php p($l->t('Largest attachment')); ?></label>
                    <input type="number" id="mcp-chat-attachments-limit" class="mcp-checkout-limit" min="1" max="512" step="1" inputmode="numeric">
                    <span><?php p($l->t('MiB')); ?></span>
                    <button type="button" id="mcp-chat-attachments-save"><?php p($l->t('Save')); ?></button>
                    <span class="mcp-status" id="mcp-chat-attachments-status" aria-live="polite"></span>
                </span>
                <span class="mcp-hint" id="mcp-chat-attachments-info"></span>
            </div>
        </div>
        <p class="settings-hint mcp-hint"><?php p($l->t('Paste the endpoint in the MCP client. Turning the service off signs every client out at once.')); ?></p>
        <?php include dirname(__DIR__) . '/admin-file-write-policy-overview.php'; ?>
        <div id="mcp-tags-invalid-overview" class="mcp-tags-warning" role="alert" hidden>
            <p><?php p($l->t('The saved exclusion tags setting cannot be read, so the MCP tools treat every file and folder as not found. Choose the exclusion tags and save them again.')); ?> <a href="#protection"><?php p($l->t('Open Data protection')); ?></a></p>
        </div>
    </div>
    </div>

