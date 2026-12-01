<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\Share\IManager;

// Only SharedOriginTest's failed first pre-tag answer starts this fresh, metadata-only process.
// Never repeat its MCP call or repair mounts, filecache, tags or shares here.
define('OC_CONSOLE', 1);
$report = [];
try {
	require_once '/var/www/html/lib/base.php';
	Server::get(IAppManager::class)->loadApp('mcp');
	$context = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
	$share = $context['share'];
	try {
		$fresh = Server::get(IManager::class)->getShareById($share['full_id']);
		$report['fresh_share'] = ['id' => $fresh->getId(), 'node_id' => $fresh->getNodeId(), 'target' => $fresh->getTarget(),
			'status' => $fresh->getStatus(), 'owner' => $fresh->getShareOwner(), 'recipient' => $fresh->getSharedWith()];
	} catch (Throwable $e) {
		$report['fresh_share_error'] = ['class' => $e::class, 'code' => $e->getCode()];
	}
	$roots = Server::get(IRootFolder::class);
	$guard = Server::get(VisibilityGuard::class);
	/**
	 * @param string $uid Fixture actor whose tree resolves the path.
	 * @param string $path Actor-relative path, without reading file contents.
	 * @return array<string,mixed> Native metadata and exclusion reason, or the exact stage that failed.
	 */
	$inspect = static function (string $uid, string $path) use ($roots, $guard): array {
		$entry = ['uid' => $uid, 'requested_path' => $path];
		$stage = 'lookup';
		try {
			$node = $roots->getUserFolder($uid)->get(ltrim($path, '/'));
			$stage = 'metadata';
			$entry['id'] = (int)$node->getId();
			$entry['path'] = $node->getPath();
			$entry['permissions'] = $node->getPermissions();
			$entry['mount'] = ['path' => $node->getMountPoint()->getMountPoint(), 'type' => $node->getMountPoint()->getMountType()];
			$stage = 'exclusion_explain';
			$why = $guard->explain($node);
			$entry['exclusion'] = ['reason' => $why['reason'], 'folder' => $why['folder'] === null ? null
				: ['id' => (int)$why['folder']->getId(), 'path' => $why['folder']->getPath()]];
		} catch (Throwable $e) {
			$entry['error'] = ['stage' => $stage, 'class' => $e::class, 'code' => $e->getCode()];
		}
		return $entry;
	};
	// The datasets currently assume the root is mounted under its original basename. Record both paths if it moved.
	$nominal = '/' . basename($context['owner_root']);
	$requested = $context['requested'];
	if ($requested !== $nominal && !str_starts_with($requested, $nominal . '/')) {
		throw new InvalidArgumentException('Requested path is outside the dataset mount');
	}
	$suffix = substr($requested, strlen($nominal));
	$report['owner'] = $inspect($share['owner'], $context['owner_root'] . $suffix);
	$report['recipient_requested'] = $inspect($share['recipient'], $requested);
	$target = rtrim($report['fresh_share']['target'] ?? $share['target'], '/') . $suffix;
	if ($target !== $requested) {
		$report['recipient_at_share_target'] = $inspect($share['recipient'], $target);
	}
} catch (Throwable $e) {
	$report['probe_error'] = ['class' => $e::class, 'code' => $e->getCode()];
}
echo json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES), "\n";
