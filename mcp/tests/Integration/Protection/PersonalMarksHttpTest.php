<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protection;

use OCA\Mcp\Access\Excluding\Events\EventRuleActivation;
use PHPUnit\Framework\Attributes\DataProvider;

/** The route is exercised as the owner and another real user; no service/facade/controller is substituted. */
final class PersonalMarksHttpTest extends ItemProtectionHttpTestCase {
	/** @return iterable<string,array{string}> Same owner/receipt/isolation contract in all three families. */
	public static function kinds(): iterable {
		foreach (['card', 'event', 'occurrence'] as $kind) { yield $kind => [$kind]; }
	}

	/**
	 * Exercise test personal mark delete and undo stay bound to the session.
	 * @param string $kind Closed item family: card, event or occurrence.
	 * @return void No value is returned.
	 */
	#[DataProvider('kinds')]
	public function testPersonalMarkDeleteAndUndoStayBoundToTheSession(string $kind): void {
		self::assertTrue((new EventRuleActivation())->isActive(), 'Joint activation commit only.');
		$native = $this->nativeEvent();
		$card = $this->nativeCard();
		self::assertSame([], $this->marks()['items']);
		self::assertFalse($this->candidate($kind)['markedByYou']);
		$created = $this->mutate('POST', '/api/my/marks', $this->sessions[0],
			$this->target($kind) + ['expectedRevision' => $this->revision()]);
		$listed = $this->marks()['items'];
		self::assertCount(1, $listed);
		self::assertSame($kind, $listed[0]['kind']);
		self::assertTrue($listed[0]['found']);
		self::assertNotEmpty($listed[0]['title']);
		self::assertSame(['context', 'createdAt', 'found', 'id', 'kind', 'title'], self::keys($listed[0]));
		self::assertTrue($this->candidate($kind)['markedByYou']);
		self::assertFalse($this->candidate($kind, 1)['markedByYou'], 'A different user seeing the same native card/UID is independent.');
		self::assertSame([], $this->marks(1)['items']);

		$foreign = $this->refused('DELETE', '/api/my/marks/' . rawurlencode($listed[0]['id']), $this->sessions[1],
			['expectedRevision' => $this->revision()]);
		self::assertSame($foreign, $this->refused('DELETE', '/api/my/marks/' . bin2hex(random_bytes(16)), $this->sessions[1],
			['expectedRevision' => $this->revision()]));
		$foreign = $this->refused('POST', '/api/my/marks/undo', $this->sessions[1], ['receiptId' => $created['receiptId']]);
		self::assertSame($foreign, $this->refused('POST', '/api/my/marks/undo', $this->sessions[1], ['receiptId' => bin2hex(random_bytes(16))]));

		$deleted = $this->mutate('DELETE', '/api/my/marks/' . rawurlencode($listed[0]['id']), $this->sessions[0],
			['expectedRevision' => $this->revision()]);
		self::assertSame([], $this->marks()['items']);
		self::assertFalse($this->candidate($kind)['markedByYou']);
		$this->mutate('POST', '/api/my/marks/undo', $this->sessions[0], ['receiptId' => $deleted['receiptId']], false);
		self::assertSame($listed, $this->marks()['items'], 'Undo restores the exact mark, not a new identity or another user\'s state.');
		self::assertTrue($this->candidate($kind)['markedByYou']);
		self::assertSame([], $this->marks(1)['items']);
		$this->refused('POST', '/api/my/marks/undo', $this->sessions[0], ['receiptId' => $deleted['receiptId']]);
		self::assertSame($native, $this->nativeEvent());
		self::assertSame($card, $this->nativeCard());
	}

	/**
	 * Exercise test native acl denial and missing item have the same refusal.
	 * @param string $kind Closed item family: card, event or occurrence.
	 * @return void No value is returned.
	 */
	#[DataProvider('kinds')]
	public function testNativeAclDenialAndMissingItemHaveTheSameRefusal(string $kind): void {
		self::assertTrue((new EventRuleActivation())->isActive());
		if ($kind === 'card') {
			// A real object owned by the outsider, not an invented ID used as the denied case.
			$denied = ['kind' => 'card', 'cardId' => (string)$this->privateDeck['card']];
			$missing = ['kind' => 'card', 'cardId' => '2147483647'];
		} else {
			$denied = $this->target($kind, 3);
			$missing = $this->target($kind);
			$missing['objectUri'] = 'absent-' . bin2hex(random_bytes(8)) . '.ics';
			$missing['uid'] = 'absent-' . bin2hex(random_bytes(8));
		}
		$first = $this->refused('POST', '/api/my/marks', $this->sessions[0], $denied + ['expectedRevision' => $this->revision()]);
		$second = $this->refused('POST', '/api/my/marks', $this->sessions[0], $missing + ['expectedRevision' => $this->revision()]);
		self::assertSame($first, $second, 'The route must not reveal whether a private native item exists.');
		self::assertSame([], $this->marks()['items']);
		// The same native item remains selectable for its actual reader despite denied MCP read grants.
		$this->mutate('POST', '/api/my/marks', $this->sessions[3], $denied + ['expectedRevision' => $this->revision()]);
		self::assertCount(1, $this->marks(3)['items']);
	}
}
