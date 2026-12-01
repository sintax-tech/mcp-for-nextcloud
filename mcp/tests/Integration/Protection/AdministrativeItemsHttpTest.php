<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;
use PHPUnit\Framework\Attributes\DataProvider;

/** Administrator input remains explicit and its responses opaque; a personal undo never removes admin protection. */
final class AdministrativeItemsHttpTest extends ItemProtectionHttpTestCase {
	/** @return iterable<string,array{string}> Occurrence administration is covered by its single-use reference flow. */
	public static function kinds(): iterable {
		yield 'Deck card' => ['card'];
		yield 'Calendar common event' => ['event'];
	}

	/**
	 * Exercise test admin delete undo and personal marks keep their separate layers.
	 * @param string $kind Closed item family: card, event or occurrence.
	 * @return void No value is returned.
	 */
	#[DataProvider('kinds')]
	public function testAdminDeleteUndoAndPersonalMarksKeepTheirSeparateLayers(string $kind): void {
		self::assertTrue((new EventRuleActivation())->isActive(), 'Joint activation commit only.');
		$before = $this->directory();
		$rule = $kind === 'card' ? ['kind' => 'card', 'identifier' => (string)$this->deck['card']]
			: ['kind' => 'event', 'identifier' => $this->events[0]['uid'], 'eventType' => 'common', 'owner' => $this->scene->uid(0)];
		$created = $this->mutate('POST', '/api/protections/items', $this->admin, $rule + ['expectedRevision' => $this->revision()]);
		$this->assertOpaque($created);
		$protected = $this->directory();
		$new = array_values(array_filter($protected['entries'], static fn (array $row): bool => !in_array($row['id'], array_column($before['entries'], 'id'), true)));
		self::assertCount(1, $new);
		self::assertSame($before['totalRules'] + 1, $protected['totalRules']);
		self::assertTrue($this->candidate($kind)['protectedByAdministrator']);
		self::assertSame($kind === 'card', $this->candidate($kind, 1)['protectedByAdministrator'],
			'A common event rule is bound to its native owner; a native copy with the same UID belongs to the peer.');

		// Knowing an admin entry or its receipt grants no personal mutation capability.
		$this->refused('DELETE', '/api/my/marks/' . rawurlencode($new[0]['id']), $this->sessions[0], ['expectedRevision' => $this->revision()]);
		$this->refused('POST', '/api/my/marks/undo', $this->sessions[0], ['receiptId' => $created['receiptId']]);
		$this->mutate('POST', '/api/my/marks', $this->sessions[0], $this->target($kind) + ['expectedRevision' => $this->revision()]);
		$mine = $this->marks()['items'];
		self::assertCount(1, $mine);
		self::assertArrayNotHasKey('protectedByAdministrator', $mine[0]);
		$personalDelete = $this->mutate('DELETE', '/api/my/marks/' . rawurlencode($mine[0]['id']), $this->sessions[0],
			['expectedRevision' => $this->revision()]);
		self::assertTrue($this->candidate($kind)['protectedByAdministrator']);
		$this->mutate('POST', '/api/my/marks/undo', $this->sessions[0], ['receiptId' => $personalDelete['receiptId']], false);
		self::assertSame($mine, $this->marks()['items']);
		self::assertTrue($this->candidate($kind)['protectedByAdministrator']);

		$beforeDelete = $this->directory();
		$removed = $this->mutate('DELETE', '/api/protections/items/' . rawurlencode($new[0]['id']), $this->admin,
			['expectedRevision' => $this->revision()]);
		$this->assertOpaque($removed);
		self::assertFalse($this->candidate($kind)['protectedByAdministrator']);
		self::assertTrue($this->candidate($kind)['markedByYou']);
		$restored = $this->mutate('POST', '/api/protections/items/undo', $this->admin, ['receiptId' => $removed['receiptId']], false);
		$this->assertOpaque($restored);
		self::assertSame($beforeDelete['entries'], $this->directory()['entries']);
		self::assertTrue($this->candidate($kind)['protectedByAdministrator']);
		$this->refused('POST', '/api/protections/items/undo', $this->admin, ['receiptId' => $removed['receiptId']]);
	}
}
