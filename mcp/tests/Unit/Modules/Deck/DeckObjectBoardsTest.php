<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Checking\DeckObjectBoards;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK: the port other modules use to ask whether a native Deck object (as Deck names it in its notifications: a
 * board or a card) is inside the caller's board scope. Unknown types and unreadable cards are never inside.
 */
final class DeckObjectBoardsTest extends TestCase {
	/** @var list<int> */
	private array $cards = [];

	/** @param list<string>|null|\Throwable $items */
	private function port(array|null|\Throwable $items): DeckObjectScope {
		$policy = $this->createMock(GrantPolicy::class);
		$call = $policy->method('scopeItems')->with('alice', 'deck');
		$items instanceof \Throwable ? $call->willThrowException($items) : $call->willReturn($items);
		$parents = $this->createMock(ParentBoards::class);
		$parents->method('ofCard')->willReturnCallback(function (string $u, int $id): ?int { $this->cards[] = $id; return $id === 99 ? null : intdiv($id, 10); });
		return new DeckObjectBoards(new BoardScope($policy, exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this)), $parents);
	}

	public function testUnrestrictedAdmitsEveryObjectWithoutANativeLookup(): void {
		$port = $this->port(null);
		$this->assertTrue($port->allows('alice', 'card', '80'));
		$this->assertTrue($port->allows('alice', 'board', '8'));
		$this->assertTrue($port->allows('alice', 'something', 'x'));
		$this->assertSame([], $this->cards);
	}

	public function testRestrictedAdmitsOnlyBoardsAndCardsOfBoardsInside(): void {
		$port = $this->port(['7']);
		$this->assertTrue($port->allows('alice', 'board', '7'));
		$this->assertFalse($port->allows('alice', 'board', '8'));
		$this->assertTrue($port->allows('alice', 'card', '70'));
		$this->assertFalse($port->allows('alice', 'card', '80'));
		$this->assertFalse($port->allows('alice', 'card', '99'), 'an unreadable card is never inside');
		foreach ([['board', '07'], ['board', ''], ['card', '-1'], ['card', 'x'], ['stack', '700'], ['', '7']] as [$type, $id]) {
			$this->assertFalse($port->allows('alice', $type, $id), "$type:$id");
		}
	}

	public function testAnUnreadableScopeIsUnavailable(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->port(new PolicyUnavailable('Resource scope unavailable'))->allows('alice', 'board', '7');
	}
	/** @return void A standalone notification admission reads scope and exclusion policy exactly once. */
	public function testNotificationReadsExclusionsOnce(): void {
		$policy = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn('{"v":1,"rules":[{"ruleId":"deny","kind":"deck.board","resourceId":"8","createdAt":1}]}');
		$port = new DeckObjectBoards(new BoardScope($policy, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this)), $this->createMock(ParentBoards::class));
		self::assertTrue($port->allows('alice', 'board', '7'));
	}

}
