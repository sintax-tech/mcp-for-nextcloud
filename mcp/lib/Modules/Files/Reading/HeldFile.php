<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, AttachmentFiles, CommonMessages, FileHold};
use OCP\Files\File;
use OCP\Lock\{ILockingProvider, LockedException};

/** Holds one file with the shared lock every reader of Files takes, between two reads through the gates of files_read. */
final class HeldFile implements FileHold {
	/** @param AttachmentFiles $files gates and metadata of files_read @param ActorRoot $roots actor mount context */
	public function __construct(private AttachmentFiles $files, private ActorRoot $roots) {
	}

	/** {@inheritDoc} */
	public function while(string $userId, array $snapshot, Closure $work): array {
		$this->assertApproved($userId, $snapshot);
		$file = $this->roots->get($userId)->get($snapshot['path']);
		if (!$file instanceof File) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		try {
			$file->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			throw new ToolFailure(CommonMessages::locked());
		}
		try {
			$this->assertApproved($userId, $snapshot);
			$result = $work();
			try {
				$unchanged = $this->files->inspect($userId, [$snapshot['path']]) === [$snapshot];
			} catch (\Throwable) {
				$unchanged = false;
			}
			return ['result' => $result, 'unchanged' => $unchanged];
		} finally {
			try {
				$file->unlock(ILockingProvider::LOCK_SHARED);
			} catch (\Throwable) {
				// The server drops it at the end of the request; what the work did must still be reported.
			}
		}
	}

	/** @param string $userId actor @param array<string, mixed> $snapshot approved metadata @throws ToolFailure when the file there now is another one */
	private function assertApproved(string $userId, array $snapshot): void {
		if ($this->files->inspect($userId, [$snapshot['path']]) !== [$snapshot]) {
			throw new ToolFailure(CommonMessages::conflict());
		}
	}
}
