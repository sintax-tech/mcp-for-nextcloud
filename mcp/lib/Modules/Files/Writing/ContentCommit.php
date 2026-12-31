<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCA\Mcp\Platform\Text\UnifiedDiff;

/**
 * Backup, write and report for files_edit and files_replace.
 *
 * The backup service is an argument so a test that replaces the module's backup is the one that runs.
 * {@see \OCA\Mcp\Modules\Files\Backups\FileBackup} does not read the file-type policy. This class asks {@see ContentTypeGate} before
 * the backup and again immediately before the write.
 */
final class ContentCommit {
	/**
	 * @param ContentTypeGate $types Current-name policy. A fresh snapshot at each boundary.
	 * @param NodeAccessInfo $access Access description of the file after the write.
	 * @param UnchangedWrite $writes Write refused when the file or its copy changed after it was read.
	 * @param LockAwareWrite|null $locks Lock-aware write. Null uses the direct putContent branch.
	 * @param FilesAccessGuard|null $visibilityGuard Scope and exclusion tags around the write.
	 */
	public function __construct(
		private ContentTypeGate $types,
		private NodeAccessInfo $access,
		private UnchangedWrite $writes,
		private ?LockAwareWrite $locks = null,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * @param File $file File a plan would overwrite.
	 * @return void
	 * @throws ToolFailure When the server has no native locking for it, so no confirmation could be carried out.
	 */
	public function assertLocking(File $file): void {
		$this->writes->assertLocking($file);
	}

	/**
	 * Copies the original, then writes `$content`. A refusal before the copy leaves no backup.
	 * A failure after the copy, the re-read included, keeps the backup and says where it is, unless the file is no
	 * longer visible ({@see \OCA\Mcp\Modules\Files\Backups\AfterCopyFailure}). If the write completed, an unexpected
	 * receipt failure reports its unconfirmed state without claiming the write failed or repeating it.
	 *
	 * @param \OCA\Mcp\Modules\Files\Backups\FileBackup $backup Backup of the module that is executing, not one captured earlier.
	 * @param Folder $root The user's folder.
	 * @param string $userId Authenticated user.
	 * @param File $file File about to be overwritten.
	 * @param string $path Normalized user-relative path of `$file`.
	 * @param string $content New content.
	 * @param string|null $etag ETag the caller read before, null to skip the check.
	 * @param string $before Content as read, for the diff.
	 * @param ExpectedFile $expected The file with the bytes the new content was made over.
	 * @return array{path:string, size:int, fileId:?int, etag:string, access:array<string, mixed>, backup:string, diff:string}
	 * @throws ToolFailure When the preparation or the write fails, or the type policy refuses the name.
	 * @throws PolicyUnavailable When the Files scope cannot be read after the copy.
	 */
	public function commit(\OCA\Mcp\Modules\Files\Backups\FileBackup $backup, Folder $root, string $userId, File $file, string $path, string $content, ?string $etag, string $before, ExpectedFile $expected): array {
		// Before the copy: a refused name must not create a backup.
		$this->types->assertCurrentName($file);
		$this->writes->assertLocking($file);
		$copy = $backup->prepare($root, $file, $path, $userId, $etag, compare: false);
		$written = false;
		try {
			$this->visibilityGuard?->assertVisible($file);
			// After the copy and immediately before the write. A refusal here keeps the backup.
			$this->types->assertCurrentName($file);
			$backup->assertWritablePath($path);
			// Checked again right before the write: the backup took time, and files_lock does not refuse every lock.
			$put = fn () => $this->writes->put($root, $path, $file, $expected, $content, $copy);
			NodeAccess::mutate(fn () => $this->locks === null ? $put() : $this->locks->run($put, $file, $userId, $path), $this->visibilityGuard);
			$written = true;
			$node = NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibilityGuard));
			// Built inside the block: metadata that cannot be read after the write still names the copy.
			return [
				'path' => $path,
				'size' => strlen($content),
				'fileId' => $node->getId() === $expected->fileId ? $expected->fileId : null,
				'etag' => (string)$node->getEtag(),
				'access' => $this->access->describe($node, $userId),
				'backup' => $copy,
				'diff' => VisibleText::markControls(UnifiedDiff::between($before, $content), multiline: true),
			];
		} catch (PolicyUnavailable $e) {
			throw \OCA\Mcp\Modules\Files\Backups\AfterCopyFailure::unavailable($e, $copy, $written);
		} catch (\Throwable $e) {
			// The copy exists: the answer says where the original is kept, unless the file is no longer visible.
			throw \OCA\Mcp\Modules\Files\Backups\AfterCopyFailure::explain($e, new \OCA\Mcp\Modules\Files\Backups\KeptCopy($root, $copy, $expected), $file, $this->visibilityGuard, $written);
		}
	}
}
