<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notes;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Notes\Integration\NotesNotificationObjects;
use PHPUnit\Framework\TestCase;

/** An unverifiable notification identity cannot authorize a note or a dismissal through an opaque object id. */
final class NotesNotificationObjectsTest extends TestCase {
	/** @return void Unrestricted remains unchanged; empty and selected scopes both require a proven native identity. */
	public function testOpaqueOriginsUnderRestrictionAreDeniedWithoutContent(): void {
		$f = new NoteScopeFixture($this);
		$port = new NotesNotificationObjects($f->scope);
		self::assertTrue($port->allows('alice', 'unknown', 'opaque'));
		foreach ([[], [$f->id('selected')]] as $items) {
			$f->items = $items;
			self::assertFalse($port->allows('alice', 'unknown', 'opaque'));
			self::assertFalse($port->allows('alice', 'note', $f->id('selected/a.md')), 'A guessed object type is not a native contract');
		}
		self::assertSame([], $f->tree->contentReads);
	}

	/** @return void Scope storage failure is never presented as an unrestricted inbox. */
	public function testUnavailableScopePropagates(): void {
		$f = new NoteScopeFixture($this);
		$f->unavailable = true;
		$this->expectException(PolicyUnavailable::class);
		(new NotesNotificationObjects($f->scope))->allows('alice', 'unknown', 'opaque');
	}
}
