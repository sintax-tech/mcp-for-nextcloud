<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Checking\ScopedAssignedCardLookup;
use OCA\Mcp\Modules\Deck\Checking\ScopedCardStatusGateway;
use OCA\Mcp\Modules\Deck\Checking\ScopedLabelCatalog;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\AssignedCardLookup;
use OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK: the doors to Deck that are not the main gateway (card status, the label catalog and the assigned-card lookup
 * of the meeting preparation) narrow to the same board scope. Board 7 is in the scope, board 8 is not; card, stack and
 * label ids map to their board by integer division (70 → 7, 800 → 8, 8000 → 8).
 */
final class ScopedSecondaryDoorsTest extends TestCase {
	/** @var list<string> */
	private array $lookups = [];

	/** @param list<string>|null|\Throwable $items */
	private function scope(array|null|\Throwable $items): BoardScope {
		$policy = $this->createMock(GrantPolicy::class);
		$call = $policy->method('scopeItems')->with('alice', 'deck');
		$items instanceof \Throwable ? $call->willThrowException($items) : $call->willReturn($items);
		return new BoardScope($policy, exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
	}

	private function parents(): ParentBoards {
		$parents = $this->createMock(ParentBoards::class);
		$parents->method('ofCard')->willReturnCallback(function (string $u, int $id): ?int { $this->lookups[] = "card$id"; return $id === 99 ? null : intdiv($id, 10); });
		$parents->method('ofStack')->willReturnCallback(function (string $u, int $id): int { $this->lookups[] = "stack$id"; return intdiv($id, 100); });
		$parents->method('ofLabel')->willReturnCallback(function (string $u, int $id): int { $this->lookups[] = "label$id"; return intdiv($id, 1000); });
		return $parents;
	}

	public function testCardStatusRefusesACardOfABoardOutsideBeforeDeck(): void {
		$inner = $this->createMock(CardStatusGatewayInterface::class);
		$inner->expects($this->never())->method($this->anything());
		$status = new ScopedCardStatusGateway($inner, $this->scope(['7']), $this->parents());
		foreach ([fn () => $status->state('alice', 80), fn () => $status->setDone('alice', 80, true), fn () => $status->setArchived('alice', 80, true)] as $call) {
			try {
				$call();
				$this->fail('Card outside the scope reached Deck');
			} catch (DeckRefusalException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testCardStatusInsideOrUnrestrictedRuns(): void {
		$inner = $this->createMock(CardStatusGatewayInterface::class);
		$inner->expects($this->exactly(2))->method('setDone');
		(new ScopedCardStatusGateway($inner, $this->scope(['7']), $this->parents()))->setDone('alice', 70, true);
		(new ScopedCardStatusGateway($inner, $this->scope(null), $this->parents()))->setDone('alice', 80, true);
		$this->assertSame(['card70'], $this->lookups, 'no native lookup without a scope');
	}

	public function testTheLabelCatalogChecksTheBoardOfEveryKindOfId(): void {
		$inner = $this->createMock(DeckLabelCatalog::class);
		$inner->expects($this->never())->method($this->anything());
		$labels = new ScopedLabelCatalog($inner, $this->scope(['7']), $this->parents());
		foreach ([
			fn () => $labels->boardLabelState('alice', 8),
			fn () => $labels->createLabel('alice', 8, 'L', 'ff0000'),
			fn () => $labels->labelState('alice', 8000),
			fn () => $labels->updateLabel('alice', 8000, 'L', 'ff0000', []),
			fn () => $labels->deleteLabel('alice', 8000, []),
			fn () => $labels->stackLabels('alice', 800),
			fn () => $labels->assignCardLabel('alice', 80, 7000),
		] as $index => $call) {
			try {
				$call();
				$this->fail("Label call $index reached a board outside the scope");
			} catch (DeckRefusalException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAssigningALabelOfAnotherBoardIsRefusedEvenWhenTheCardIsInside(): void {
		$inner = $this->createMock(DeckLabelCatalog::class);
		$inner->expects($this->never())->method('assignCardLabel');
		$this->expectException(DeckRefusalException::class);
		(new ScopedLabelCatalog($inner, $this->scope(['7']), $this->parents()))->assignCardLabel('alice', 70, 8000);
	}

	public function testAssignedCardsOfBoardsOutsideOrUnreadableAreDropped(): void {
		$inner = $this->createMock(AssignedCardLookup::class);
		$inner->method('ids')->with('alice', 'bob')->willReturn([70, 80, 99, 71]);
		$this->assertSame([70, 71], (new ScopedAssignedCardLookup($inner, $this->scope(['7']), $this->parents()))->ids('alice', 'bob'));
		$this->lookups = [];
		$this->assertSame([70, 80, 99, 71], (new ScopedAssignedCardLookup($inner, $this->scope(null), $this->parents()))->ids('alice', 'bob'));
		$this->assertSame([], $this->lookups);
	}

	public function testAnUnreadableScopeIsUnavailableBeforeAnyLookup(): void {
		$scope = $this->scope(new PolicyUnavailable('Resource scope unavailable'));
		$status = $this->createMock(CardStatusGatewayInterface::class);
		$labels = $this->createMock(DeckLabelCatalog::class);
		$assigned = $this->createMock(AssignedCardLookup::class);
		$assigned->expects($this->never())->method('ids');
		foreach ([
			fn () => (new ScopedCardStatusGateway($status, $scope, $this->parents()))->state('alice', 70),
			fn () => (new ScopedLabelCatalog($labels, $scope, $this->parents()))->labelState('alice', 7000),
			fn () => (new ScopedAssignedCardLookup($assigned, $scope, $this->parents()))->ids('alice', 'bob'),
		] as $call) {
			try {
				$call();
				$this->fail('Unreadable scope answered');
			} catch (PolicyUnavailable) {
				$this->addToAssertionCount(1);
			}
		}
		$this->assertSame([], $this->lookups);
	}
}
