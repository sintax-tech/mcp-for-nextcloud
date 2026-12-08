<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use PHPUnit\Framework\TestCase;

/** Folder identities narrow Notes independently of Files, before reading any note content. */
final class NoteScopeTest extends TestCase {
	/** @return void Null is neutral; an empty selection denies every node. */
	public function testUnrestrictedAndEmptyScope(): void {
		$f = new NoteScopeFixture($this);
		$node = $f->tree->node('/alice/files/Notes/selected/a.md');
		self::assertTrue($f->scope->allows($node));
		$f->items = [];
		self::assertFalse($f->scope->allows($node));
		self::assertSame([], $f->tree->contentReads);
	}

	/** @return void Root is a traversal container, not implicitly a selected folder. */
	public function testOnlySelectedFolderAndItsDescendantsPass(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		foreach (['selected', 'selected/a.md'] as $path) {
			self::assertTrue($f->scope->allows($f->tree->node('/alice/files/Notes/' . $path)));
		}
		foreach (['', 'root.md', 'other/b.md'] as $path) {
			self::assertFalse($f->scope->allows($f->tree->node(rtrim('/alice/files/Notes/' . $path, '/'))));
		}
	}

	/** @return void Policy failures propagate instead of becoming unrestricted or a fabricated empty scope. */
	public function testUnavailablePolicyPropagates(): void {
		$f = new NoteScopeFixture($this);
		$f->unavailable = true;
		$this->expectException(PolicyUnavailable::class);
		$f->scope->allows($f->tree->node('/alice/files/Notes/selected/a.md'));
	}

	/** @return void Reusing a textual folder name or changing Notes root cannot transfer authorization. */
	public function testChangedRootDoesNotReuseOldSelection(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$f->notesPath = 'Different';
		$f->tree->addFile('/alice/files/Different/selected/a.md', 'other root');
		self::assertFalse($f->scope->allows($f->tree->node('/alice/files/Notes/selected/a.md')));
		self::assertFalse($f->scope->allows($f->tree->node('/alice/files/Different/selected/a.md')));
	}

	/** @return void Exclusion of an ancestor wins over an allowed folder identity. */
	public function testHiddenAncestorRefusesWithoutContentRead(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$f->hidden = ['/alice/files/Notes'];
		self::assertFalse($f->scope->allows($f->tree->node('/alice/files/Notes/selected/a.md')));
		self::assertSame([], $f->tree->contentReads);
	}

	/** @return void New descendants can be created under a selected ancestor; siblings cannot. */
	public function testDestinationIsCheckedBeforeAnyDirectoryIsCreated(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$f->scope->destination('alice', 'selected/new/deep');
		self::assertSame([], $f->tree->ops);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		try { $f->scope->destination('alice', 'other/new'); }
		finally { self::assertSame([], $f->tree->ops); }
	}
	/** @return void Rename preserves the selected fileId; recreating the old name does not inherit it. */
	public function testRenamePreservesIdentityButRecreationDoesNot(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$f->tree->node('/alice/files/Notes/selected')->move('/alice/files/Notes/renamed');
		self::assertTrue($f->scope->allows($f->tree->node('/alice/files/Notes/renamed/a.md')));
		$f->tree->addFile('/alice/files/Notes/selected/new.md', 'new folder');
		self::assertFalse($f->scope->allows($f->tree->node('/alice/files/Notes/selected/new.md')));
	}

	/** @return void Personal ancestor and group descendant are conjunctive predicates, not exact ID intersection. */
	public function testPersonalAncestorAndGroupDescendantAdmitOnlyTheirOverlap(): void {
		$f = new NoteScopeFixture($this);
		$f->tree->addFile('/alice/files/Notes/selected/nested/c.md', 'nested', 'text/markdown');
		$f->items = [$f->id('selected')];
		$f->groups = [new \OCA\Mcp\Access\ResourceScope\Groups\GroupScope('staff', 'notes', '1', [$f->id('selected/nested')])];
		$nested = $f->tree->node('/alice/files/Notes/selected/nested/c.md');
		self::assertTrue($f->scope->allows($nested));
		self::assertFalse($f->scope->allows($f->tree->node('/alice/files/Notes/selected/a.md')));
		$root = $f->scope->root('alice');
		self::assertSame([$nested->getId()], array_map(static fn ($note) => $note->getId(), $f->notes->all($root)));
	}

}
