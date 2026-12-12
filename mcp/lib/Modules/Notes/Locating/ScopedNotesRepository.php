<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes\Locating;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Notes\Checking\NoteScope;
use OCA\Mcp\Modules\Notes\Checking\ScopedNoteListing;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;
use OCP\Files\Folder;

/** Composes the existing repository with Notes-only admission, preserving every caller's public contract. */
final class ScopedNotesRepository extends NotesRepository {
	/** @param NotesRepository $inner Native Notes lookup. @param NoteScope $scope Current operation's scope. */
	public function __construct(private NotesRepository $inner, private NoteScope $scope) {}

	/** {@inheritDoc} */
	public function folder(string $userId, bool $create): ?Folder {
		$items = $this->scope->items($userId);
		if ($create && $items !== null && $this->scope->root($userId) === null) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return $this->inner->folder($userId, $create);
	}

	/** {@inheritDoc} */
	public function existingAncestor(string $userId, string $category): Folder {
		$this->scope->destination($userId, $category);
		return $this->inner->existingAncestor($userId, $category);
	}

	/** {@inheritDoc} */
	public function all(Folder $root): array {
		return (new ScopedNoteListing($this->scope))->all($root);
	}

	/** {@inheritDoc} */
	public function find(?Folder $root, int $id): File {
		$this->scope->items();
		if ($root !== null) { $this->scope->assertRoot($root); }
		foreach ($root?->getById($id) ?? [] as $node) {
			if ($node instanceof File && (int)$node->getId() === $id && self::isNote($node)
				&& $node->isReadable() && $this->scope->visible($node) && $this->scope->allows($node)) {
				return $node;
			}
		}
		throw new ToolFailure(CommonMessages::notFound());
	}

	/** {@inheritDoc} */
	public function read(File $note): string {
		$this->scope->assertAllowed($note);
		return $this->inner->read($note);
	}

	/** {@inheritDoc} */
	public function raw(File $note): string {
		$this->scope->assertAllowed($note);
		return $this->inner->raw($note);
	}

	/** {@inheritDoc} */
	public function path(File $note, string $userId): string {
		$this->scope->assertAllowed($note, $userId);
		return $this->inner->path($note, $userId);
	}

	/** {@inheritDoc} */
	public function info(File $note, Folder $root): array {
		$this->scope->assertRoot($root);
		$this->scope->assertAllowed($note);
		return $this->inner->info($note, $root);
	}

	/** {@inheritDoc} */
	public function displayInfo(File $note, Folder $root): array {
		$this->scope->assertRoot($root);
		$this->scope->assertAllowed($note);
		return $this->inner->displayInfo($note, $root);
	}

	/** {@inheritDoc} */
	public function assertCategoryVisible(Folder $root, string $category): void {
		$this->scope->assertRoot($root);
		$this->scope->destination($this->scope->actor(), $category);
		$this->inner->assertCategoryVisible($root, $category);
	}

	/** {@inheritDoc} */
	public function category(Folder $root, string $category): Folder {
		$this->assertCategoryVisible($root, $category);
		return $this->inner->category($root, $category);
	}

	/** {@inheritDoc} */
	public function freeName(Folder $folder, string $title): string {
		$this->scope->assertAllowed($folder);
		return $this->inner->freeName($folder, $title);
	}

	/** {@inheritDoc} */
	public function renamedName(File $note, string $title): string {
		$this->scope->assertAllowed($note);
		return $this->inner->renamedName($note, $title);
	}
}
