<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Integration;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;
use OCA\Mcp\Platform\FileAccess\{DestinationWrite, NodeAccess};
use OCP\Files\{Folder, Node, NotPermittedException};
use OCP\Lock\LockedException;

/** Makes the attachment folder of a page, and never takes a folder somebody else made for its own. */
final class AttachmentFolder {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Nextcloud answers a folder that is already there as if it had just made it. The name is checked under the lock of
	 * the native creation, and only the folder that creation reported, by its id, counts as made by this call.
	 *
	 * @param array{parent:Folder,directory:string} $target inspected destination without a folder
	 * @param FilesAccessGuard $visibility Files scope, Guests and native node exclusions
	 * @return Folder the created folder, visible
	 * @throws AttachmentTargetChanged when somebody else took the name first; nothing was written
	 * @throws LockedException when somebody else holds the name; nothing was written
	 * @throws AttachmentFolderUnconfirmed when the folder found is not proven to be the one made here
	 */
	public static function make(array $target, FilesAccessGuard $visibility): Folder {
		['parent' => $parent, 'directory' => $name] = $target;
		$id = 0;
		try {
			$record = static function () use ($parent, $name, &$id): void {
				$id = (int)$parent->get($name)->getId();
			};
			$folder = NodeAccess::mutate(static fn (): Folder => DestinationWrite::run($parent, $name, null,
				static fn (): Folder => $parent->newFolder($name), occupied: static fn (): ToolFailure => new AttachmentTargetChanged(), after: $record), $visibility);
		} catch (LockedException $locked) {
			// Two requests at the same time refuse each other the exclusive lock, and then neither one wrote.
			throw $id === 0 ? $locked : new AttachmentFolderUnconfirmed();
		} catch (NotPermittedException) {
			throw new ToolFailure(AttachmentMessages::destinationReadOnly());
		}
		if ($id <= 0 || (int)$folder->getId() !== $id) {
			throw new AttachmentFolderUnconfirmed();
		}
		self::assertShown($visibility, $folder);
		return $folder;
	}

	/**
	 * @param FilesAccessGuard $visibility Files scope, Guests and native node exclusions
	 * @param Node $written folder or file this call has just made
	 * @throws UncertainWriteFailure when it may not be shown; it stays made
	 */
	public static function assertShown(FilesAccessGuard $visibility, Node $written): void {
		UncertainWriteFailure::after(static function () use ($visibility, $written): void {
			$visibility->clearCache();
			$visibility->assertVisible($written);
		});
	}
}
