<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Checking;

use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCP\Files\File;
use OCP\Files\Folder;

/** Applies Notes scope before the repository cap or any content/snippet projection. */
final class ScopedNoteListing {
	/** @param NoteScope $scope Current operation's Notes selection and global exclusions. */
	public function __construct(private NoteScope $scope) {}

	/**
	 * Ancestors of selected subfolders are traversal containers only; their notes do not pass implicitly.
	 * @param Folder $root Existing Notes root or a category of it.
	 * @return list<File> Authorized notes, capped only after admission.
	 */
	public function all(Folder $root): array {
		if ($this->scope->items() === []) { return []; }
		$this->scope->assertRoot($root, false);
		$pending = [$root];
		$seen = [];
		$notes = [];
		while ($pending !== [] && count($notes) < NotesRepository::MAX_NOTES) {
			$folder = array_shift($pending);
			$key = $folder->getId() . ':' . $folder->getPath();
			if (isset($seen[$key]) || !$this->scope->visible($folder)) { continue; }
			$seen[$key] = true;
			foreach ($folder->getDirectoryListing() as $node) {
				if (!$this->scope->visible($node)) { continue; }
				if ($node instanceof Folder) { $pending[] = $node;
				} elseif ($node instanceof File && NotesRepository::isNote($node) && $this->scope->allows($node)) {
					$notes[] = $node;
					if (count($notes) === NotesRepository::MAX_NOTES) { break; }
				}
			}
		}
		return $notes;
	}
}
