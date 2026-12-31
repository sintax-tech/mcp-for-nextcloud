<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\Backups\BackupMessages;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCP\Files\File;
use OCP\Files\Folder;
use Throwable;

/**
 * Reads a replaced file and its pre-write copy back. Any doubt is reported as uncertain; nothing is repeated,
 * restored or deleted.
 */
final class ReplacementReceipt {
	/**
	 * @param FilesAccessGuard $visibility Current scope and exclusion tags of the replaced file.
	 * @param NodeAccessInfo $access Access description after the write.
	 */
	public function __construct(private FilesAccessGuard $visibility, private NodeAccessInfo $access) {
	}

	/**
	 * @param Folder $root Actor root.
	 * @param string $userId Actor UID.
	 * @param string $path Normalized actor-relative path of the replaced file.
	 * @param int $size How many bytes were written.
	 * @param string $sha256 SHA-256 of those bytes.
	 * @param array{fileId:int, size:int, etag:string} $previous The file as found right before the copy.
	 * @param string $copy Copy path, or empty for the authorized suspension.
	 * @param ExpectedFile $expected The original the copy keeps.
	 * @param bool $uncertain Whether the write itself failed unexpectedly.
	 * @return array<string,mixed> Path, size, etag, fileId, access and SHA-256 as read back, the previous file, the
	 *         copy and whether all of it matches.
	 * @throws PolicyUnavailable When the Files scope cannot be read.
	 */
	public function read(Folder $root, string $userId, string $path, int $size, string $sha256, array $previous, string $copy, ExpectedFile $expected, bool $uncertain): array {
		[$backupVerified, $backupSize] = $this->verifyCopy($root, $copy, $previous['size'], $expected);
		$base = [
			'path' => $path,
			'replaced' => $previous,
			'backup' => $copy,
			'backupNote' => $copy === '' ? BackupMessages::copySuspended() : BackupMessages::originalKept($copy, $backupVerified),
		];
		// Nothing to verify in a suspension, which the administrator chose: it is said, never reported as a verified copy.
		$suspended = $copy === '';
		$base += ($suspended ? ['backupSuspended' => true] : []) + ['backupVerified' => $backupVerified] + ($backupSize === null ? [] : ['backupSize' => $backupSize]);
		if ($uncertain) {
			return $base + ['outcome' => 'uncertain', 'verified' => false];
		}
		try {
			$file = $this->file($root, $path);
			$receipt = [
				'size' => (int)$file->getSize(),
				'etag' => (string)$file->getEtag(),
				'fileId' => (int)$file->getId(),
				'access' => $this->access->describe($file, $userId),
			];
			// Another size is already another content; a file that grew meanwhile is read one byte past the expected size, never to its end.
			$read = $receipt['size'] === $size ? FileDigest::measure($file, $size) : null;
			if ($read === null || $read['size'] !== $size) {
				return $base + $receipt + ['outcome' => 'uncertain', 'verified' => false];
			}
			$actual = $read['sha256'];
			$after = $this->file($root, $path);
			DownloadPermission::assertAllowed($after);
			$verified = $receipt['fileId'] === $previous['fileId']
				&& (int)$after->getId() === $receipt['fileId']
				&& (int)$after->getSize() === $receipt['size']
				&& (string)$after->getEtag() === $receipt['etag']
				&& $receipt['etag'] !== ''
				&& hash_equals($sha256, $actual)
				&& ($suspended || $backupVerified);
			return $base + $receipt + ['sha256' => $actual, 'outcome' => $verified ? 'replaced' : 'uncertain', 'verified' => $verified];
		} catch (PolicyUnavailable $e) {
			throw $e;
		} catch (Throwable) {
			return $base + ['outcome' => 'uncertain', 'verified' => false];
		}
	}

	/**
	 * The copy is hashed again after the write, never past the size of the original. A suspension has no copy.
	 *
	 * @param Folder $root Actor root.
	 * @param string $copy Copy path, or empty.
	 * @param int $size Size of the original.
	 * @param ExpectedFile $expected The original the copy keeps.
	 * @return array{0: bool, 1: int|null} Whether the copy matches, and its size as read back.
	 */
	private function verifyCopy(Folder $root, string $copy, int $size, ExpectedFile $expected): array {
		if ($copy === '') {
			return [false, null];
		}
		try {
			// The copy may lie outside a restricted scope; it is read by the path FileBackup returned, never listed.
			$node = NodeAccess::requireFile($root->get(ltrim($copy, '/')));
			$kept = (int)$node->getSize();
			return [$kept === $size && $expected->accepts(FileDigest::measure($node, $size)), $kept];
		} catch (Throwable) {
			return [false, null];
		}
	}

	/**
	 * @param Folder $root Actor root.
	 * @param string $path Normalized actor-relative path.
	 * @return File The visible file at the path.
	 * @throws Throwable When it cannot be resolved, is hidden or is not a file.
	 */
	private function file(Folder $root, string $path): File {
		return NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibility));
	}
}
