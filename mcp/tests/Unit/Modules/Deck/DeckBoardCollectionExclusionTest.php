<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Mcp\Access\Excluding\{CollectionExclusions, CollectionIdentity};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use PHPUnit\Framework\TestCase;

/** Global board exclusions narrow unrestricted or allowlisted scopes without making unrelated creation forbidden. */
final class DeckBoardCollectionExclusionTest extends TestCase {
	/** @return void Excluded board content never uses the unrestricted fast path, yet another board remains usable. */
	public function testExclusionWinsScopeAndFiltersBeforeCounts(): void {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$exclusions = $this->createMock(CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturn(['deck.board:7' => true]);
		$exclusions->method('excludes')->willReturnCallback(static fn (CollectionIdentity $identity): bool => $identity->key() === 'deck.board:7');
		$scope = new BoardScope($policy, exclusions: $exclusions, protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
		self::assertTrue($scope->needsFiltering('alice'));
		self::assertFalse($scope->restricted('alice'), 'A global deny does not turn unrelated board creation into a scope restriction');
		$scope->assertMayCreateBoard('alice');
		self::assertFalse($scope->allows('alice', 7)); self::assertTrue($scope->allows('alice', 8));
		self::assertSame([8], $scope->filter('alice', [7, 8], static fn (int $id): int => $id));
		$this->expectException(DeckRefusalException::class);
		$scope->require('alice', 7);
	}

	/** @return void Explicitly allowlisting a board cannot override its administrative exclusion. */
	public function testAllowlistedBoardStillCannotBeRead(): void {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(['7']);
		$exclusions = $this->createMock(CollectionExclusions::class); $exclusions->method('snapshot')->willReturn(['deck.board:7' => true]);
		$scope = new BoardScope($policy, exclusions: $exclusions, protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
		self::assertFalse($scope->allows('alice', 7));
	}
	/** @return void Status, labels, assigned IDs and inbox object resolution cannot skip a deny under unrestricted scope. */
	public function testSecondaryDoorsApplyGlobalExclusionWithoutScopeRestriction(): void {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$exclusions = $this->createMock(CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturn(['deck.board:7' => true, 'deck.board:8' => true]); $exclusions->method('excludes')->willReturn(true);
		$scope = new BoardScope($policy, $exclusions, protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
		$parents = $this->createMock(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class);
		$parents->method('ofCard')->willReturn(8); $parents->method('ofLabel')->willReturn(8);
		$nativeStatus = $this->createMock(\OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface::class);
		$nativeStatus->expects(self::never())->method($this->anything());
		$status = new \OCA\Mcp\Modules\Deck\Checking\ScopedCardStatusGateway($nativeStatus, $scope, $parents);
		foreach ([fn () => $status->state('alice', 80), fn () => $status->setDone('alice', 80, true), fn () => $status->setArchived('alice', 80, true)] as $call) {
			try { $call(); self::fail('Excluded card reached native status'); }
			catch (DeckRefusalException) { self::assertTrue(true); }
		}
		$nativeLabels = $this->createMock(\OCA\Mcp\Modules\Deck\Integration\DeckLabelCatalog::class);
		$nativeLabels->expects(self::never())->method($this->anything());
		$labels = new \OCA\Mcp\Modules\Deck\Checking\ScopedLabelCatalog($nativeLabels, $scope, $parents);
		try { $labels->assignCardLabel('alice', 80, 8000); self::fail('Excluded card reached label assignment'); }
		catch (DeckRefusalException) { self::assertTrue(true); }
		$assigned = $this->createMock(\OCA\Mcp\Modules\Deck\Integration\AssignedCardLookup::class);
		$assigned->method('ids')->willReturn([80]);
		self::assertSame([], (new \OCA\Mcp\Modules\Deck\Checking\ScopedAssignedCardLookup($assigned, $scope, $parents))->ids('alice', 'bob'));
		$notifications = new \OCA\Mcp\Modules\Deck\Checking\DeckObjectBoards($scope, $parents);
		self::assertFalse($notifications->allows('alice', 'card', '80'));
		self::assertFalse($notifications->allows('alice', 'board', '8'));
	}

	/** @return void A board page validates policy once, and an empty policy preserves the original fast path. */
	public function testBatchReadsPolicyOnceAndSkipsBoardExtractionWithoutRules(): void {
		foreach ([[], ['deck.board:7' => true]] as $rules) {
			$policy = $this->createMock(GrantPolicy::class);
			$policy->method('scopeItems')->willReturn(null);
			$config = $this->createMock(\OCP\IAppConfig::class);
			$config->expects(self::once())->method('clearCache')->with(false);
			$config->expects(self::once())->method('getValueString')->willReturn(json_encode(['v' => 1, 'rules' => $rules === [] ? [] : [
				['ruleId' => 'deny-7', 'kind' => 'deck.board', 'resourceId' => '7', 'createdAt' => 1],
			]]));
			$scope = new BoardScope($policy, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
			$extractions = 0;
			$actual = $scope->filter('alice', range(1, 40), static function (int $id) use (&$extractions): int { $extractions++; return $id; });
			self::assertSame($rules === [] ? range(1, 40) : array_values(array_diff(range(1, 40), [7])), $actual);
			self::assertSame($rules === [] ? 0 : 40, $extractions);
		}
	}

	/** @return void Embedded cards and dependencies share a single policy read for the complete native batch. */
	public function testEmbeddedCardsReadPolicyOnce(): void {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$config = $this->createMock(\OCP\IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn('{"v":1,"rules":[]}');
		$scope = new BoardScope($policy, new \OCA\Mcp\Access\Excluding\CollectionExclusionStore($config), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
		$parents = $this->createMock(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class);
		$parents->expects(self::never())->method('ofCard');
		$cards = array_map(static fn (): \OCA\Deck\Db\Card => new \OCA\Deck\Db\Card(), range(1, 40));
		self::assertSame($cards, (new \OCA\Mcp\Modules\Deck\Integration\ScopedCards($scope, $parents))->cards('alice', $cards));
	}

}
