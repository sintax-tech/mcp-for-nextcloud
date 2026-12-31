<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Backups\UnverifiedCopy;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\ExclusiveLocking;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/**
 * Overwrites a file only while it is still the expected one and its pre-write copy still holds its bytes, both read
 * under the server's lock ({@see PreWriteCheck}). The bytes are compared because Nextcloud keeps the ETag of a file
 * written twice in the same second (Scanner::scanFile() reuses it while the storage mtime is equal). Without the native
 * locking of the server the comparison would protect nothing, so the write is refused.
 *
 * An original too large to be read under the lock ({@see ExpectedFile::unread()}) is compared by id, ETag, size and
 * modification time, and its copy by size: the caller verifies the bytes of that copy before the write. Only a second
 * write in the same second that leaves the same size goes unnoticed there.
 *
 * Accepted residual risk: a server that writes without emitting its pre-write signal is noticed only afterwards. The
 * View of Nextcloud 34 and 35 emits it for every regular file. Without it the write is never a success: it ends in
 * {@see UncheckedWrite}, which the callers answer as unconfirmed, naming the copy of the original.
 */
final class UnchangedWrite {
	/**
	 * @param PreWriteCheck $signal the check inside the server's write
	 * @param IConfig $config Nextcloud configuration, which can turn the native locking off
	 * @param ILockingProvider $locking active locking provider
	 */
	public function __construct(private PreWriteCheck $signal, private IConfig $config, private ILockingProvider $locking) {
	}

	/**
	 * @param File $file the file to overwrite
	 * @return void
	 * @throws ToolFailure when the server has no native locking for it
	 */
	public function assertLocking(File $file): void {
		if (!ExclusiveLocking::available($this->config, $this->locking, $file->getStorage())) {
			throw new ToolFailure(EditingMessages::lockingUnavailable());
		}
	}

	/**
	 * @param Folder $root actor root
	 * @param string $path normalized actor-relative path
	 * @param File $file the file to overwrite
	 * @param ExpectedFile $expected what it must still be
	 * @param string|resource $content the bytes, inline or a rewound stream
	 * @param string $copy actor-relative path of the pre-write copy, or empty for the authorized suspension
	 * @return void
	 * @throws ToolFailure a conflict or an {@see UnverifiedCopy}; nothing was written
	 * @throws UncheckedWrite when the server wrote without the check
	 */
	public function put(Folder $root, string $path, File $file, ExpectedFile $expected, mixed $content, string $copy): void {
		if (self::identified($root, $path, $expected) === null) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		// Null until the signal asks, a refusal until the comparison completes, true once it passed.
		$verdict = null;
		$check = static function () use ($root, $path, $expected, $copy, &$verdict): bool {
			$verdict = new ToolFailure(CommonMessages::conflict());
			$verdict = self::refusal($root, $path, $expected, $copy) ?? true;
			return $verdict === true;
		};
		try {
			$this->signal->during($path, $check, static fn () => $file->putContent($content));
		} catch (\Throwable $e) {
			throw $verdict instanceof ToolFailure ? $verdict : $e;
		}
		// A vetoed string write returns without an error.
		if ($verdict !== true) {
			throw $verdict ?? new UncheckedWrite();
		}
	}

	/**
	 * @param Folder $root actor root
	 * @param string $path normalized actor-relative path
	 * @param ExpectedFile $expected what it must still be
	 * @param string $copy path of the pre-write copy, or empty
	 * @return ToolFailure|null why it must not be overwritten, null when it may
	 */
	private static function refusal(Folder $root, string $path, ExpectedFile $expected, string $copy): ?ToolFailure {
		$node = self::identified($root, $path, $expected);
		$bytes = $expected->comparesBytes();
		$original = $node !== null && $bytes ? FileDigest::measure($node, $expected->limit) : null;
		if ($node === null || ($original !== null && !$expected->accepts($original))) {
			return new ToolFailure(CommonMessages::conflict());
		}
		if ($copy === '') {
			return null;
		}
		try {
			$kept = $root->get(ltrim($copy, '/'));
			$holds = $kept instanceof File && ($original === null ? (int)$kept->getSize() === $expected->limit : FileDigest::measure($kept, $original['size']) === $original);
			return $holds ? null : new UnverifiedCopy();
		} catch (\Throwable) {
			return new UnverifiedCopy();
		}
	}

	/**
	 * @param Folder $root actor root
	 * @param string $path normalized actor-relative path
	 * @param ExpectedFile $expected what it must still be
	 * @return File|null the node resolved again, never reused, when it still has that id and ETag
	 */
	private static function identified(Folder $root, string $path, ExpectedFile $expected): ?File {
		try {
			$node = $root->get(ltrim($path, '/'));
			return $node instanceof File && $expected->identifies($node) ? $node : null;
		} catch (NotFoundException) {
			return null;
		}
	}
}
