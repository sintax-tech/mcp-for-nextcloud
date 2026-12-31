<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Marks every folder of one Mail account of a Mail cell for background synchronization, through the Mail app's own
 * native Mail mapper or manager, as the Mail app does when the mailbox option is enabled. The account sync of the
 * Mail app caches the messages of the inbox, Sent and Trash only, and of the folders marked so; mail-cell.sh runs it
 * between two account syncs, so the message tools find every seeded folder cached.
 *
 * Usage (inside the Nextcloud container, as the web server user): php enable-background-sync.php <Mail account id>
 */

require '/var/www/html/lib/base.php';

[, $accountId] = $argv + [null, null];
if (!is_string($accountId) || !ctype_digit($accountId)) {
	fwrite(STDERR, "usage: php enable-background-sync.php <Mail account id>\n");
	exit(2);
}
\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp('mail');
$account = \OCP\Server::get('OCA\\Mail\\Service\\AccountService')->findById((int)$accountId);
$manager = \OCP\Server::get('OCA\\Mail\\Service\\MailManager');
$mapper = \OCP\Server::get('OCA\\Mail\\Db\\MailboxMapper');
$count = 0;
foreach ($mapper->findAll($account) as $mailbox) {
	if (method_exists($manager, 'enableMailboxBackgroundSync')) {
		$manager->enableMailboxBackgroundSync($mailbox, true);
	} else {
		$mailbox->setSyncInBackground(true);
		$mapper->update($mailbox);
	}
	$count++;
}
echo "Background sync enabled for $count folders of account $accountId\n";
