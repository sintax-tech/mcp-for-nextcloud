<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Admin discovers only real readable folder identities of the current Notes root without content or effects. */
final class NotesScopeResourcesTest extends TestCase {
	/** @return void Admin candidates ignore a user's empty or unavailable MCP scope. */
	public function testEnumerationDoesNotConsultMcpPolicy(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [];
		$f->unavailable = true;
		$top = $f->source->candidates('alice', 'notes', null);
		self::assertNull($top['parent']);
		self::assertSame(['Notes'], array_column($top['items'], 'name'));
		$children = $f->source->candidates('alice', 'notes', $top['items'][0]['id']);
		self::assertEqualsCanonicalizing(['selected', 'other'], array_column($children['items'], 'name'));
		self::assertSame([], $f->tree->contentReads);
		self::assertSame([], $f->tree->ops);
	}

	/** @return void Folder fileIds are canonical, current and scoped to the configured Notes root. */
	public function testFilesAndOutsideFoldersCannotBeSaved(): void {
		$f = new NoteScopeFixture($this);
		$f->tree->addFile('/alice/files/Outside/note.md', 'outside');
		$outside = (string)$f->tree->node('/alice/files/Outside')->getId();
		$ids = [$f->id('selected'), $f->id('selected/a.md'), $outside, '01', '0'];
		self::assertSame(array_slice($ids, 1), $f->source->inaccessible('alice', 'notes', $ids));
		self::assertSame([$f->id('selected')], array_map('strval', array_keys($f->source->named('alice', 'notes', $ids))));
	}

	/** @return void Exclusion is annotated for the admin and never read as absence of a native folder. */
	public function testExcludedFolderIsAnnotated(): void {
		$f = new NoteScopeFixture($this);
		$f->hidden = ['/alice/files/Notes/selected'];
		$named = $f->source->named('alice', 'notes', [$f->id('selected')]);
		self::assertTrue($named[$f->id('selected')]['excluded']);
	}

	/** @return void Discovery cannot create a missing notes folder or migrate its settings. */
	public function testMissingRootDoesNotCreateAnything(): void {
		$f = new NoteScopeFixture($this);
		$f->notesPath = 'Missing';
		self::assertSame(['items' => [], 'parent' => null], $f->source->candidates('alice', 'notes', null));
		self::assertSame([], $f->tree->ops);
	}

	/** @return void A folder from another tree cannot become a parent of the Notes picker. */
	public function testInvalidParentRefuses(): void {
		$f = new NoteScopeFixture($this);
		$this->expectException(InvalidArgumentException::class);
		$f->source->candidates('alice', 'notes', $f->id('selected/a.md'));
	}
}
