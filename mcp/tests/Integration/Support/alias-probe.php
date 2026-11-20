<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Run by SharedOriginTest in a fresh PHP process, like one web request that meets the tree for the first time:
// php alias-probe.php <owner|recipient first> <owner uid> <owner path> <recipient uid> <recipient path>.
// Asks the app's own visibility guard about both aliases of one file twice, in the given order, through one guard
// instance, and prints one JSON line: the file id of each alias and the verdicts in the order they were asked.
define('OC_CONSOLE', 1);
require_once '/var/www/html/lib/base.php';

use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Server;

[, $first, $ownerUid, $ownerPath, $recipientUid, $recipientPath] = $argv;
try {
	Server::get(IAppManager::class)->loadApp('mcp');
	$rootFolder = Server::get(IRootFolder::class);
	$owner = $rootFolder->getUserFolder($ownerUid)->get($ownerPath);
	$recipient = $rootFolder->getUserFolder($recipientUid)->get($recipientPath);
	$guard = Server::get(VisibilityGuard::class);
	$order = $first === 'recipient' ? [$recipient, $owner] : [$owner, $recipient];
	$verdicts = [];
	foreach ([...$order, ...$order] as $node) {
		$verdicts[] = $guard->isVisible($node);
	}
	echo json_encode(['ids' => [(int)$owner->getId(), (int)$recipient->getId()], 'verdicts' => $verdicts]), "\n";
} catch (Throwable $e) {
	echo json_encode(['error' => $e::class . ': ' . $e->getMessage()]), "\n";
}
