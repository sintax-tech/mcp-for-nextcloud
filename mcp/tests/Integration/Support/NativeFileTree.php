<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Server;

/** Native fixture Files observer: newly enumerated entries, exact file identities/ETags and content hashes. */
final class NativeFileTree {
	/** Static read-only observer. */
	private function __construct() {
	}

	/** @param string $uid Disposable fixture owner. @return array<string,array<string,mixed>> Its whole live tree, including configured backup destinations. */
	public static function read(string $uid): array {
		return self::readFolder(Server::get(IRootFolder::class)->getUserFolder($uid));
	}

	/** @param Folder $folder Native fixture folder. @return array<string,array<string,mixed>> Entries enumerated afresh; folder ETags are deliberately not reused. */
	public static function readFolder(Folder $folder): array {
		$out = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$out[$node->getName()] = $node instanceof File
				? ['id' => (int)$node->getId(), 'etag' => $node->getEtag(), 'sha256' => hash('sha256', $node->getContent())]
				: ['id' => (int)$node->getId(), 'children' => self::readFolder($node)];
		}
		ksort($out);
		return $out;
	}
}
