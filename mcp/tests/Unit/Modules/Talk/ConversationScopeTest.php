<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use PHPUnit\Framework\TestCase;

/** Null, empty and unavailable are distinct; selection never enrolls newly created rooms. */
final class ConversationScopeTest extends TestCase {
	public function testUnrestrictedPreservesExistingAccessAndCreation(): void {
		$scope = ConversationScopeScene::scope($this, null);
		$this->assertFalse($scope->restricted('alice'));
		$this->assertTrue($scope->allows('alice', 'room1'));
		$scope->require('alice', 'room1');
		$scope->assertMayCreate('alice');
	}
	public function testSelectedTokensAreComparedAsBytesIncludingSipDigits(): void {
		$scope = ConversationScopeScene::scope($this, ['room1', '0123456789']);
		foreach (['room1', '0123456789'] as $token) $this->assertTrue($scope->allows('alice', $token));
		foreach (['ROOM1', 'room1 ', "room1\n", '123456789', 'room2'] as $token) $this->assertFalse($scope->allows('alice', $token));
	}
	public function testEmptyAndNonemptySelectionsGiveTheSameGenericCreationRefusal(): void {
		foreach ([[], ['room1']] as $items) {
			$scope = ConversationScopeScene::scope($this, $items);
			foreach ([fn () => $scope->require('alice', 'room2'), fn () => $scope->assertMayCreate('alice')] as $call) {
				try { $call(); $this->fail('Restricted operation admitted'); }
				catch (ConversationAccessException $e) { $this->assertSame(Messages::conversationNotFound(), $e->getMessage()); }
			}
			$this->assertSame($items, $scope->items('alice'));
		}
	}
	public function testUnreadablePolicyNeverBecomesEmptyOrUnrestricted(): void {
		$scope = ConversationScopeScene::scope($this, new PolicyUnavailable('unavailable'));
		foreach ([fn () => $scope->items('alice'), fn () => $scope->restricted('alice'), fn () => $scope->allows('alice', 'room1'), fn () => $scope->assertMayCreate('alice')] as $call) {
			try { $call(); $this->fail('Unreadable policy widened'); }
			catch (PolicyUnavailable $e) { $this->assertSame('unavailable', $e->getMessage()); }
		}
	}
	public function testStoredTokensAndReceiptsRemainExactWhileTheShippedSaveBarrierIsClosed(): void {
		$fx = new \OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture($this);
		$this->assertNull($fx->scopes->forModule('alice', 'talk'));
		$fx->db->beginTransaction();
		$fx->scopes->replace('alice', 'talk', ['room1', '0011'], '1');
		$fx->db->commit();
		$this->assertSame(['0011', 'room1'], $fx->scopes->forModule('alice', 'talk')['items']);
		$this->assertSame('["0011","room1"]', \OCA\Mcp\Access\Policy\PolicyEventPayload::scopeValue(['room1', '0011'], 'talk'));
		$this->assertFalse((new \OCA\Mcp\Access\ResourceScope\ScopeActivation())->isActive('talk'));
	}
}
