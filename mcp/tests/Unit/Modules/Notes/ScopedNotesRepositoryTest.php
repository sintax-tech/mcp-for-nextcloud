<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use PHPUnit\Framework\TestCase;

/** The real Notes repository contract is narrowed before cap, content, metadata and directory effects. */
final class ScopedNotesRepositoryTest extends TestCase {
	/** @return void A subfolder selection never requires authorizing the Notes root. */
	public function testListingReturnsOnlySelectedDescendants(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$notes = $f->notes->all($f->notes->folder('alice', false));
		self::assertSame(['a.md'], array_map(static fn ($node): string => $node->getName(), $notes));
		self::assertSame([], $f->tree->contentReads);
	}

	/** @return void Excluded notes cannot consume the 2000-result cap before an allowed note is encountered. */
	public function testFilterPrecedesNativeRepositoryCap(): void {
		$f = new NoteScopeFixture($this);
		for ($i = 0; $i < 2001; $i++) { $f->tree->addFile('/alice/files/Notes/other/' . $i . '.md', 'hidden'); }
		$f->tree->addFile('/alice/files/Notes/last/z.md', 'visible');
		$f->items = [$f->id('last')];
		$notes = $f->notes->all($f->notes->folder('alice', false));
		self::assertSame(['z.md'], array_map(static fn ($node): string => $node->getName(), $notes));
		self::assertSame([], $f->tree->contentReads);
	}

	/** @return void Outside-scope IDs produce exactly the native missing-note refusal. */
	public function testOutsideIdDoesNotReadOrRevealMetadata(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		try { $f->notes->find($f->notes->folder('alice', false), (int)$f->id('other/b.md')); }
		finally { self::assertSame([], $f->tree->contentReads); }
	}

	/** @return void A note retained by a caller must be rechecked before its bytes are read. */
	public function testRevocationAfterLookupBlocksRead(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$note = $f->notes->find($f->notes->folder('alice', false), (int)$f->id('selected/a.md'));
		$f->items = [];
		$this->expectException(ToolFailure::class);
		try { $f->notes->raw($note); }
		finally { self::assertSame([], $f->tree->contentReads); }
	}

	/** @return void Creating a destination outside selected folders cannot create even an ancestor. */
	public function testCategoryRefusesBeforeMkdir(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$this->expectException(ToolFailure::class);
		try { $f->notes->category($f->notes->folder('alice', false), 'other/new'); }
		finally { self::assertSame([], $f->tree->ops); }
	}

	/** @return void A missing Notes root under restriction is never created by folder(true). */
	public function testRestrictedMissingRootHasNoSideEffect(): void {
		$f = new NoteScopeFixture($this);
		$f->notesPath = 'Missing';
		$f->items = [$f->id('selected')];
		$this->expectException(ToolFailure::class);
		try { $f->notes->folder('alice', true); }
		finally { self::assertSame([], $f->tree->ops); }
	}
	/** @return void A caller-held old root cannot create in a different tree after Notes settings change. */
	public function testRetainedRootCannotCreateAfterConfigurationChanges(): void {
		$f = new NoteScopeFixture($this);
		$oldRoot = $f->notes->folder('alice', false);
		$f->notesPath = 'Different';
		$f->tree->addFile('/alice/files/Different/allowed/a.md', 'new root');
		$f->items = [(string)$f->tree->node('/alice/files/Different/allowed')->getId()];
		$this->expectException(ToolFailure::class);
		try { $f->notes->category($oldRoot, 'allowed/new'); }
		finally { self::assertSame([], $f->tree->ops); }
	}

}
