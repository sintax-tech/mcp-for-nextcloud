<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use PHPUnit\Framework\TestCase;

/**
 * SC-DK: the board scope of the Deck family. Unrestricted keeps 1.4 behavior; a restricted scope admits only its
 * boards and refuses the others with the same answer as a board that does not exist or is not readable; a scope that
 * cannot be read is unavailability, never "unrestricted".
 */
final class BoardScopeTest extends TestCase {
	/** @param list<string>|null|\Throwable $items */
	private function scope(array|null|\Throwable $items): BoardScope {
		$policy = $this->createMock(GrantPolicy::class);
		$call = $policy->method('scopeItems')->with('alice', 'deck');
		$items instanceof \Throwable ? $call->willThrowException($items) : $call->willReturn($items);
		return new BoardScope($policy, exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), protections: new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
	}

	public function testUnrestrictedAdmitsEveryBoard(): void {
		$scope = $this->scope(null);
		$this->assertFalse($scope->restricted('alice'));
		$this->assertTrue($scope->allows('alice', 7));
		$scope->require('alice', 9223372036854775807);
		$this->assertSame([1, 2], $scope->filter('alice', [1, 2], static fn (int $id): int => $id));
	}

	public function testARestrictedScopeAdmitsOnlyItsBoardsByExactId(): void {
		$scope = $this->scope(['7', '42']);
		$this->assertTrue($scope->restricted('alice'));
		$this->assertTrue($scope->allows('alice', 7));
		$this->assertFalse($scope->allows('alice', 8));
		$this->assertFalse($scope->allows('alice', 0));
		$this->assertSame([['b' => 7], ['b' => 42]], $scope->filter('alice', [['b' => 7], ['b' => 8], ['b' => 42]], static fn (array $i): int => $i['b']));
	}

	public function testRestrictedToNothingAdmitsNoBoard(): void {
		$scope = $this->scope([]);
		$this->assertTrue($scope->restricted('alice'));
		$this->assertFalse($scope->allows('alice', 7));
		$this->assertSame([], $scope->filter('alice', [7], static fn (int $id): int => $id));
	}

	public function testABoardOutsideIsRefusedLikeAMissingOrForbiddenOne(): void {
		try {
			$this->scope(['7'])->require('alice', 8);
			$this->fail('Board outside the scope admitted');
		} catch (DeckRefusalException $e) {
			$this->assertSame(DeckRefusalMessages::errorNotFoundOrForbidden(), $e->getMessage());
			$this->assertFalse($e->afterWrite());
		}
	}

	public function testAnUnreadableScopeIsUnavailableEverywhere(): void {
		$scope = $this->scope(new PolicyUnavailable('Resource scope unavailable'));
		foreach ([
			fn () => $scope->restricted('alice'),
			fn () => $scope->allows('alice', 7),
			fn () => $scope->require('alice', 7),
			fn () => $scope->filter('alice', [7], static fn (int $id): int => $id),
		] as $index => $call) {
			try {
				$call();
				$this->fail("Unreadable scope answered in case $index");
			} catch (PolicyUnavailable) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testCreatingABoardIsRefusedOnlyUnderARestrictedScope(): void {
		$this->scope(null)->assertMayCreateBoard('alice');
		foreach ([['7'], []] as $items) {
			try {
				$this->scope($items)->assertMayCreateBoard('alice');
				$this->fail('Board creation admitted under a restricted scope');
			} catch (DeckRefusalException $e) {
				$this->assertSame(DeckRefusalMessages::boardScopeRestricted(), $e->getMessage());
			}
		}
	}
}
