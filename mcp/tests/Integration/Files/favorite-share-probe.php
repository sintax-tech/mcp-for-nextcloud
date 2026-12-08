<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
// Called only after an HTTP failure: no priming, retry, scan, flush, sleep or writes.
define('OC_CONSOLE', 1);
require_once '/var/www/html/lib/base.php';
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Server;

[, $shareId, $ownerUid, $recipientUid, $ownerPath] = $argv;
try {
	Server::get(\OCP\App\IAppManager::class)->loadApp('mcp');
	$share = Server::get(\OCP\Share\IManager::class)->getShareById($shareId);
	$target = $share->getTarget();
	$data = ['share' => ['id' => $share->getFullId(), 'nodeId' => $share->getNodeId(), 'target' => $target,
		'status' => method_exists($share, 'getStatus') ? $share->getStatus() : null, 'permissions' => $share->getPermissions()]];
	$roots = Server::get(IRootFolder::class);
	$guard = Server::get(VisibilityGuard::class);
	foreach (['owner' => [$ownerUid, $ownerPath], 'recipient' => [$recipientUid, $target]] as $label => [$uid, $path]) {
		try {
			$root = $roots->getUserFolder($uid);
			$data[$label]['rootEntries'] = array_map(static fn (Node $n): array => ['id' => $n->getId(), 'name' => $n->getName(), 'path' => $n->getPath()], $root->getDirectoryListing());
			$node = $root->get(ltrim($path, '/'));
			$data[$label]['node'] = ['id' => $node->getId(), 'path' => $node->getPath(), 'owner' => $node->getOwner()?->getUID(),
				'permissions' => $node->getPermissions(), 'readable' => $node->isReadable(), 'mount' => $node->getMountPoint()->getMountPoint(),
				'storage' => $node->getStorage()->getId(), 'explain' => $guard->explain($node)];
			if ($label === 'recipient') {
				$data[$label]['filesVisible'] = Server::get(GrantPolicy::class)->within($uid, static fn (): bool => Server::get(FilesAccessGuard::class)->isVisible($node));
			}
		} catch (Throwable $error) { $data[$label]['error'] = ['class' => $error::class, 'code' => $error->getCode()]; }
	}
	echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $error) { echo json_encode(['error' => ['class' => $error::class, 'code' => $error->getCode()]]), "\n"; }
