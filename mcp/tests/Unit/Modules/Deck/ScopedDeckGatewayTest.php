<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\Board;
use OCA\Deck\Db\Card;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\ScopedDeckGateway;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog;
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK: every method of the Deck gateway, the only door of the tools, Talk references, MailCard and the meeting
 * preparation to Deck, narrows to the board scope. Board 7 is in the scope and board 8 is not; card 70 and stack 700
 * belong to board 7, card 80 and stack 800 to board 8.
 */
final class ScopedDeckGatewayTest extends TestCase {
	private DeckGatewayInterface&MockObject $inner;
	private ParentBoards&MockObject $stacks;
	/** @var list<string> inner methods actually reached, in order */
	private array $reached = [];

	/** @param list<string>|null|\Throwable $items */
	private function gateway(array|null|\Throwable $items, ?\OCA\Mcp\Access\Excluding\CollectionExclusions $exclusions = null): ScopedDeckGateway {
		$policy = $this->createMock(GrantPolicy::class);
		$call = $policy->method('scopeItems')->with('alice', 'deck');
		$items instanceof \Throwable ? $call->willThrowException($items) : $call->willReturn($items);
		$this->inner = $this->createMock(DeckGatewayInterface::class);
		$this->stacks = $this->createMock(ParentBoards::class);
		$this->stacks->method('ofStack')->willReturnCallback(function (string $uid, int $stackId): int {
			$this->reached[] = 'stackBoard';
			return intdiv($stackId, 100);
		});
		return new ScopedDeckGateway($this->inner, new BoardScope($policy, exclusions: $exclusions ?? new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this)), $this->stacks);
	}

	/** @return void Each native board page uses one fresh policy read, before entering the native gateway. */
	public function testBoardListsReadExclusionsOnceBeforeNativeLookup(): void {
		foreach (['listBoards', 'ownedBoards'] as $method) {
			$config = $this->createMock(\OCP\IAppConfig::class);
			$read = false;
			$config->expects(self::once())->method('clearCache')->with(false);
			$config->expects(self::once())->method('getValueString')->willReturnCallback(static function () use (&$read): string {
				$read = true; return '{"v":1,"rules":[]}';
			});
			$gateway = $this->gateway(null, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config));
			$boards = array_map(static fn (int $id): Board => new Board(['id' => $id]), range(1, 40));
			$this->inner->expects(self::once())->method($method)->willReturnCallback(static function () use (&$read, $boards): array {
				self::assertTrue($read); return $boards;
			});
			self::assertSame($boards, $gateway->$method('alice'));
		}
	}

	/** @return void Followup admission and every returned reference share one policy read, even with rules. */
	public function testFollowupPageReadsExclusionsOnce(): void {
		foreach ([null, 7] as $boardId) {
			foreach ([false, true] as $hasRule) {
				$config = $this->createMock(\OCP\IAppConfig::class);
				$config->expects(self::once())->method('clearCache')->with(false);
				$config->expects(self::once())->method('getValueString')->willReturn($hasRule
					? '{"v":1,"rules":[{"ruleId":"deny","kind":"deck.board","resourceId":"8","createdAt":1}]}' : '{"v":1,"rules":[]}');
				$gateway = $this->gateway(null, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config));
				$items = array_map(static fn (int $id): array => ['card' => new Card(['id' => $id]), 'boardId' => 7], range(1, 50));
				$this->inner->method('listBoards')->willReturn([new Board(['id' => 7])]);
				$this->inner->expects(self::once())->method('followupCards')->willReturn(['items' => $items, 'truncated' => false]);
				self::assertSame($items, $gateway->followupCards('alice', 'open', $boardId, null, null, 50)['items']);
			}
		}
	}

	/** Records every inner call; cardBoardId answers card 70 → board 7 and card 80 → board 8. */
	private function recordInner(): void {
		foreach ((new \ReflectionClass(DeckGatewayInterface::class))->getMethods() as $method) {
			$name = $method->getName();
			$this->inner->method($name)->willReturnCallback(function (mixed ...$args) use ($name, $method): mixed {
				$this->reached[] = $name;
				if ($name === 'cardBoardId') {
					return intdiv((int)$args[1], 10);
				}
				if ($name === 'dependencyChangeState') {
					return self::dependencyState();
				}
				return self::value((string)$method->getReturnType());
			});
		}
	}

	/** @return array<string, mixed> a readable dependency state of cards 70 and 71, both on board 7 */
	private static function dependencyState(): array {
		return ['origin' => ['card' => new Card(['id' => 70]), 'boardId' => 7, 'targets' => []], 'target' => ['card' => new Card(['id' => 71]), 'boardId' => 7],
			'present' => false, 'graph' => null, 'board' => []];
	}

	private static function value(string $type): mixed {
		return match (ltrim($type, '?')) {
			'array' => [], 'int' => 1, 'bool' => true, 'void' => null,
			Card::class => new Card(['id' => 70]), Board::class => new Board(['id' => 7]),
			\OCA\Deck\Db\Stack::class => new \OCA\Deck\Db\Stack(['id' => 700, 'boardId' => 7]),
			\OCA\Deck\Db\Assignment::class => (new \ReflectionClass(\OCA\Deck\Db\Assignment::class))->newInstanceWithoutConstructor(),
			default => null,
		};
	}

	/** @return array<string, array{string, list<mixed>, list<int>}> method, arguments after the uid, boards it touches */
	public static function scopedCalls(): array {
		$card = static fn (int $id): Card => new Card(['id' => $id]);
		return [
			'dependencyChangeState' => ['dependencyChangeState', [70, 80, true], [7, 8]],
			'cardFileContext' => ['cardFileContext', [80, false], [8]],
			'cardFileShares' => ['cardFileShares', [80], [8]],
			'cardFileShare' => ['cardFileShare', [80, 5], [8]],
			'cardLabelState' => ['cardLabelState', [80, []], [8]],
			'listLabels' => ['listLabels', [8, 10, 0], [8]],
			'listStacks' => ['listStacks', [8], [8]],
			'listCards' => ['listCards', [800, 10, 0], [8]],
			'followupCards on one board' => ['followupCards', ['open', 8, null, null, 10], [8]],
			'findCard' => ['findCard', [80], [8]],
			'validateAssignees' => ['validateAssignees', [800, []], [8]],
			'stackOwnership' => ['stackOwnership', [800], [8]],
			'cardOwnership' => ['cardOwnership', [80], [8]],
			'cardBoardId' => ['cardBoardId', [80], [8]],
			'boardOwnership' => ['boardOwnership', [8], [8]],
			'stackCardCount' => ['stackCardCount', [800], [8]],
			'boardCardCount' => ['boardCardCount', [8], [8]],
			'cardState' => ['cardState', [80], [8]],
			'findCreatedCard' => ['findCreatedCard', [800, 'T'], [8]],
			'cardAssignments' => ['cardAssignments', [80], [8]],
			'stacksOf' => ['stacksOf', [8], [8]],
			'deletedStack' => ['deletedStack', [800], [8]],
			'changeDependency' => ['changeDependency', [70, 80, true, \OCA\Mcp\Modules\Deck\Dependencies\DependencyChange::snapshot(self::dependencyState())], [7, 8]],
			'changeDependency from outside' => ['changeDependency', [80, 70, false, \OCA\Mcp\Modules\Deck\Dependencies\DependencyChange::snapshot(self::dependencyState())], [8, 7]],
			'unlinkCardFile' => ['unlinkCardFile', [80, 5, []], [8]],
			'changeCardLabel' => ['changeCardLabel', [80, 3, true, [], []], [8]],
			'assignCardUser' => ['assignCardUser', [80, 'bob'], [8]],
			'unassignCardUser' => ['unassignCardUser', [80, 'bob'], [8]],
			'createCard' => ['createCard', [800, 'T', '', null], [8]],
			'updateCard' => ['updateCard', [$card(80), 'T', '', null], [8]],
			'moveCard to an outside list' => ['moveCard', [70, 800, null], [7, 8]],
			'moveCard from an outside card' => ['moveCard', [80, 700, null], [8, 7]],
			'deleteCard' => ['deleteCard', [80], [8]],
			'createStack' => ['createStack', [8, 'T', null], [8]],
			'deleteEmptyStack' => ['deleteEmptyStack', [800], [8]],
			'deleteEmptyBoard' => ['deleteEmptyBoard', [8], [8]],
			'dependencyNode' => ['dependencyNode', [80], [8]],
		];
	}

	#[DataProvider('scopedCalls')]
	public function testAnythingOnABoardOutsideIsRefusedBeforeDeckRunsTheCall(string $method, array $args, array $boards): void {
		$gateway = $this->gateway(['7']);
		$this->recordInner();
		try {
			$gateway->$method('alice', ...$args);
			$this->fail("$method reached a board outside the scope");
		} catch (DeckRefusalException $e) {
			$this->assertSame(DeckRefusalMessages::errorNotFoundOrForbidden(), $e->getMessage());
		}
		// Only the native board lookup may run; cardBoardId is itself that lookup and answers nothing more.
		$this->assertSame($method === 'cardBoardId' ? 1 : 0, count(array_keys($this->reached, $method)), 'the call itself never ran');
		$this->assertSame([], array_diff($this->reached, ['cardBoardId', 'stackBoard']));
	}

	/** @return void Global exclusion must reach every same gateway door even when the resource scope is unrestricted. */
	#[DataProvider('scopedCalls')]
	public function testGlobalExclusionCannotUseAnUnrestrictedShortcut(string $method, array $args, array $boards): void {
		$exclusions = $this->createMock(\OCA\Mcp\Access\Excluding\CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturn(['deck.board:8' => true]);
		$exclusions->method('excludes')->willReturnCallback(static fn ($id): bool => $id->key() === 'deck.board:8');
		$gateway = $this->gateway(null, $exclusions);
		$this->recordInner();
		try { $gateway->$method('alice', ...$args); self::fail('Excluded board reached ' . $method); }
		catch (DeckRefusalException $error) { self::assertSame(DeckRefusalMessages::errorNotFoundOrForbidden(), $error->getMessage()); }
		self::assertSame($method === 'cardBoardId' ? 1 : 0, count(array_keys($this->reached, $method)));
		self::assertSame([], array_diff($this->reached, ['cardBoardId', 'stackBoard']));
	}

	#[DataProvider('scopedCalls')]
	public function testTheSameCallInsideTheScopeRunsOnce(string $method, array $args, array $boards): void {
		$gateway = $this->gateway(['7', '8']);
		$this->recordInner();
		$gateway->$method('alice', ...$args);
		$this->assertSame(1, count(array_keys($this->reached, $method)));
	}

	#[DataProvider('scopedCalls')]
	public function testUnrestrictedRunsTheCallAloneAsInOnePointFour(string $method, array $args, array $boards): void {
		$gateway = $this->gateway(null);
		$this->recordInner();
		$gateway->$method('alice', ...$args);
		$this->assertSame([$method], $this->reached, 'no extra native lookup without a scope');
	}

	#[DataProvider('scopedCalls')]
	public function testAnUnreadableScopeIsUnavailableBeforeAnyNativeLookup(string $method, array $args, array $boards): void {
		$gateway = $this->gateway(new PolicyUnavailable('Resource scope unavailable'));
		$this->recordInner();
		try {
			$gateway->$method('alice', ...$args);
			$this->fail('Unreadable scope answered');
		} catch (PolicyUnavailable) {
		}
		$this->assertSame([], $this->reached);
	}

	public function testBoardListsKeepOnlyBoardsInsideTheScope(): void {
		$gateway = $this->gateway(['7']);
		$boards = [new Board(['id' => 7]), new Board(['id' => 8]), new Board(['id' => 9])];
		$this->inner->method('listBoards')->willReturn($boards);
		$this->inner->method('ownedBoards')->willReturn($boards);
		$this->assertSame([$boards[0]], $gateway->listBoards('alice'));
		$this->assertSame([$boards[0]], $gateway->ownedBoards('alice'));
	}

	/**
	 * Review A (Codex): the followup scan is narrowed to the boards inside the scope BEFORE the limit and the native
	 * ceiling of 100 boards apply, so cards and boards outside neither fill the answer nor mark it truncated.
	 *
	 * @param list<Board> $boards native board order
	 * @param array<int, int> $cards matching cards per board id
	 * @return list<int|null> the board id of every inner followup call
	 */
	private function nativeFollowup(array $boards, array $cards): array {
		$calls = [];
		$this->inner->method('listBoards')->willReturn($boards);
		$this->inner->method('followupCards')->willReturnCallback(function (string $u, string $status, ?int $boardId, ?string $a, ?string $d, int $limit) use (&$calls, $cards): array {
			$calls[] = $boardId;
			$items = [];
			for ($i = 1; $i <= ($cards[$boardId] ?? 0); $i++) {
				$items[] = ['card' => new Card(['id' => $boardId * 1000 + $i]), 'boardId' => $boardId];
			}
			return ['items' => array_slice($items, 0, $limit), 'truncated' => count($items) > $limit];
		});
		return $calls;
	}

	public function testFollowupCardsOfBoardsOutsideNeverFillTheLimitOrTruncate(): void {
		$gateway = $this->gateway(['7']);
		$this->nativeFollowup([new Board(['id' => 8]), new Board(['id' => 7])], [8 => 50, 7 => 2]);
		$result = $gateway->followupCards('alice', 'open', null, null, null, 10);
		$this->assertSame([7001, 7002], array_map(static fn (array $i): int => $i['card']->getId(), $result['items']));
		$this->assertFalse($result['truncated'], 'cards outside are never evidence of more');
	}

	public function testFollowupLooksPastMoreThanAHundredBoardsOutside(): void {
		$gateway = $this->gateway(['7']);
		$boards = array_map(static fn (int $id): Board => new Board(['id' => $id]), range(1000, 1150));
		$boards[] = new Board(['id' => 7]);
		$this->nativeFollowup($boards, [7 => 1]);
		$result = $gateway->followupCards('alice', 'open', null, null, null, 10);
		$this->assertSame([7001], array_map(static fn (array $i): int => $i['card']->getId(), $result['items']));
		$this->assertFalse($result['truncated']);
	}

	public function testFollowupInsideTheScopeStillCutsAtTheLimitAndSaysSo(): void {
		$gateway = $this->gateway(['7', '9']);
		$this->nativeFollowup([new Board(['id' => 7]), new Board(['id' => 8]), new Board(['id' => 9])], [7 => 3, 8 => 5, 9 => 3]);
		$result = $gateway->followupCards('alice', 'open', null, null, null, 4);
		$this->assertSame([7001, 7002, 7003, 9001], array_map(static fn (array $i): int => $i['card']->getId(), $result['items']));
		$this->assertTrue($result['truncated']);
	}

	public function testUnrestrictedFollowupIsTheSingleNativeScan(): void {
		$gateway = $this->gateway(null);
		$items = [['card' => new Card(['id' => 80]), 'boardId' => 8]];
		$this->inner->expects($this->never())->method('listBoards');
		$this->inner->expects($this->once())->method('followupCards')->with('alice', 'open', null, null, null, 10)->willReturn(['items' => $items, 'truncated' => true]);
		$this->assertSame(['items' => $items, 'truncated' => true], $gateway->followupCards('alice', 'open', null, null, null, 10));
	}

	public function testDependencyTargetsOnBoardsOutsideAreDroppedWithoutACount(): void {
		$gateway = $this->gateway(['7']);
		$this->inner->method('cardBoardId')->willReturn(7);
		$node = ['card' => new Card(['id' => 70]), 'boardId' => 7, 'targets' => [
			['card' => new Card(['id' => 71]), 'boardId' => 7], ['card' => new Card(['id' => 80]), 'boardId' => 8],
		]];
		$this->inner->method('dependencyNode')->willReturn($node);
		$this->assertSame([$node['targets'][0]], $gateway->dependencyNode('alice', 70)['targets']);
	}

	public function testCreatingABoardIsRefusedUnderARestrictedScopeAndAllowedWithout(): void {
		foreach ([['7'], []] as $items) {
			$gateway = $this->gateway($items);
			$this->inner->expects($this->never())->method('createBoard');
			try {
				$gateway->createBoard('alice', 'New', '0082c9');
				$this->fail('Board created under a restricted scope');
			} catch (DeckRefusalException $e) {
				$this->assertSame(DeckRefusalMessages::boardScopeRestricted(), $e->getMessage());
			}
		}
		$gateway = $this->gateway(null);
		$board = new Board(['id' => 9]);
		$this->inner->expects($this->once())->method('createBoard')->willReturn($board);
		$this->assertSame($board, $gateway->createBoard('alice', 'New', '0082c9'));
	}

	public function testTheLabelCatalogIsScopedToo(): void {
		$gateway = $this->gateway(['7']);
		$catalog = $this->createMock(DeckLabelCatalog::class);
		$this->inner->method('boardLabels')->willReturn($catalog);
		$catalog->expects($this->never())->method('boardLabelState');
		$this->expectException(DeckRefusalException::class);
		$gateway->boardLabels()->boardLabelState('alice', 8);
	}

	public function testAFileShareCheckOfACardOutsideNeverReachesDeck(): void {
		$gateway = $this->gateway(['7']);
		$this->recordInner();
		$this->expectException(DeckRefusalException::class);
		try {
			$gateway->cardFileShareExists('alice', 80, 5, $this->createStub(\OCP\Files\File::class));
		} finally {
			$this->assertNotContains('cardFileShareExists', $this->reached);
		}
	}

	/** Dependencies embedded in a returned card never name a card of a board outside, nor are counted. */
	public function testReferencesToCardsOfBoardsOutsideAreRemovedFromEveryReturnedCard(): void {
		$gateway = $this->gateway(['7']);
		$this->inner->method('cardBoardId')->willReturnCallback(static fn (string $u, int $id): int => intdiv($id, 10));
		$this->stacks->method('ofCard')->willReturnCallback(static fn (string $u, int $id): ?int => $id === 99 ? null : intdiv($id, 10));
		$native = new Card(['id' => 70, 'dependentCards' => [71, 80, 99, 72]]);
		$this->inner->method('findCard')->willReturn($native);
		$this->inner->method('listCards')->willReturn(['items' => [$native], 'boardId' => 7]);
		$stack = new \OCA\Deck\Db\Stack(['id' => 700, 'boardId' => 7]);
		$stack->setCards([$native]);
		$this->inner->method('listStacks')->willReturn([$stack]);

		$this->assertSame([71, 72], $gateway->findCard('alice', 70)->getDependentCards());
		$this->assertSame([71, 72], $gateway->listCards('alice', 700, 10, 0)['items'][0]->getDependentCards());
		$this->assertSame([71, 72], $gateway->listStacks('alice', 7)[0]->getCards()[0]->getDependentCards());
		$this->assertSame([71, 80, 99, 72], $native->getDependentCards(), 'the cached native entity is never changed');
	}

	public function testTheDependencyPreviewGraphShowsOnlyCardsOfBoardsInsideTheScope(): void {
		$gateway = $this->gateway(['7']);
		$this->inner->method('cardBoardId')->willReturnCallback(static fn (string $u, int $id): int => intdiv($id, 10));
		$node = static fn (int $id): array => ['card' => new Card(['id' => $id]), 'boardId' => intdiv($id, 10)];
		$this->inner->method('dependencyChangeState')->willReturn(['origin' => $node(70), 'target' => $node(71), 'present' => false, 'board' => [],
			'graph' => ['rootId' => 71, 'nodes' => [$node(71), $node(80), $node(72)], 'complete' => true, 'limits' => [],
				'edges' => [['originId' => 71, 'targetId' => 80], ['originId' => 80, 'targetId' => 72], ['originId' => 71, 'targetId' => 72]]]]);

		$graph = $gateway->dependencyChangeState('alice', 70, 71, true)['graph'];
		$this->assertSame([71, 72], array_map(static fn (array $n): int => $n['card']->getId(), $graph['nodes']));
		$this->assertSame([['originId' => 71, 'targetId' => 72]], $graph['edges']);
	}
}
