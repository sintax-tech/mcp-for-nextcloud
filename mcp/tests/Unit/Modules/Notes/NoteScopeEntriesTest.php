<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Notes\Reading\NoteResourceReader;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Actual published handlers and resource, including plans and direct effects, share Notes-only admission. */
final class NoteScopeEntriesTest extends TestCase {
	/** @return iterable<string,array{string,bool}> Every direct read/write entry and both sides of writes. */
	public static function deniedEntries(): iterable {
		yield 'read' => ['notes_read', false];
		foreach (['create', 'edit', 'move', 'delete'] as $verb) {
			yield $verb . '-plan' => ['notes_' . $verb, true];
			yield $verb . '-effect' => ['notes_' . $verb, false];
		}
	}

	/**
	 * @param string $tool Published tool.
	 * @param bool $preview Whether the plan, rather than effect, is invoked.
	 * @return void
	 */
	#[DataProvider('deniedEntries')]
	public function testDeniedEntryHasNoContentOrEffect(string $tool, bool $preview): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$args = match ($tool) {
			'notes_create' => ['title' => 'New', 'category' => 'other/new'],
			'notes_edit' => ['id' => (int)$f->id('other/b.md'), 'content' => 'changed'],
			'notes_move' => ['id' => (int)$f->id('other/b.md'), 'category' => 'selected'],
			default => ['id' => (int)$f->id('other/b.md')],
		};
		$module = $f->module($this);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		try {
			$preview ? $module->preview($tool, $args, 'alice') : $module->call($tool, $args, 'alice');
		} finally {
			self::assertSame([], $f->tree->contentReads);
			self::assertSame([], $f->tree->ops);
		}
	}

	/** @return void Search does not open excluded bodies even when the query matches their exact contents. */
	public function testListAndSearchFilterBeforeProjection(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$module = $f->module($this);
		$list = $module->call('notes_list', [], 'alice');
		self::assertSame(['a'], array_column(json_decode($list['content'][0]['text'], true), 'title'));
		$search = $module->call('notes_search', ['query' => 'secret', 'limit' => 20], 'alice');
		self::assertSame([], json_decode($search['content'][0]['text'], true));
		self::assertNotContains('/alice/files/Notes/other/b.md', $f->tree->contentReads);
		self::assertNotContains('/alice/files/Notes/root.md', $f->tree->contentReads);
	}

	/** @return void The dedicated resource obeys the same scope as notes_read. */
	public function testResourceCannotBypassScope(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$resource = new NoteResourceReader($f->notes, $f->visibility);
		self::assertSame('selected text', $resource->read('alice', (int)$f->id('selected/a.md')));
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		$resource->read('alice', (int)$f->id('other/b.md'));
	}

	/** @return void The link admission checks metadata without ever opening a note's contents. */
	public function testActivityNoteLinkReusesScopeWithoutReadingTheBody(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$resource = new NoteResourceReader($f->notes, $f->visibility);
		$resource->assertReadable('alice', (int)$f->id('selected/a.md'));
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		try {
			$resource->assertReadable('alice', (int)$f->id('other/b.md'));
		} finally {
			self::assertSame([], $f->tree->contentReads);
		}
	}

	/** @return void An allowed source cannot authorize mkdir or a move into an excluded destination. */
	public function testMoveDestinationRefusesInPlanAndEffect(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$module = $f->module($this);
		foreach ([true, false] as $preview) {
			$args = ['id' => (int)$f->id('selected/a.md'), 'category' => 'other/new'];
			try {
				$preview ? $module->preview('notes_move', $args, 'alice') : $module->call('notes_move', $args, 'alice');
				self::fail('Excluded destination passed');
			} catch (ToolFailure $error) { self::assertSame(CommonMessages::notFound(), $error->getMessage()); }
			self::assertSame([], $f->tree->ops);
		}
	}

	/** @return void An accepted preview cannot authorize an edit after a subsequent operation revokes access. */
	public function testPreviewDoesNotCarryAuthorizationIntoEffect(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$module = $f->module($this);
		$args = ['id' => (int)$f->id('selected/a.md'), 'content' => 'changed'];
		$module->preview('notes_edit', $args, 'alice');
		$f->items = [];
		$this->expectException(ToolFailure::class);
		try { $module->call('notes_edit', $args, 'alice'); }
		finally { self::assertSame([], $f->tree->ops); }
	}

	/** @return void A selected destination still permits native create, content edits and moves. */
	public function testAllowedWritesStillReachTheNativeTree(): void {
		$f = new NoteScopeFixture($this);
		$f->items = [$f->id('selected')];
		$module = $f->module($this);
		$create = $module->call('notes_create', ['title' => 'new', 'content' => 'new body', 'category' => 'selected/new'], 'alice');
		$id = json_decode($create['content'][0]['text'], true)['id'];
		$module->call('notes_edit', ['id' => $id, 'content' => 'edited'], 'alice');
		$module->call('notes_move', ['id' => $id, 'category' => 'selected'], 'alice');
		self::assertSame('edited', $f->tree->node('/alice/files/Notes/selected/new.md')->getContent());
	}
}
