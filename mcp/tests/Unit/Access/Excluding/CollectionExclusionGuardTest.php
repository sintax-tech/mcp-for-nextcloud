<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\CollectionExclusionGuard;
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Excluding\CollectionIdentity;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use PHPUnit\Framework\TestCase;

/** A composable guard neither grants access nor reveals an excluded collection. */
final class CollectionExclusionGuardTest extends TestCase {
	/** @return void Visibility and effect admission consult the same current policy. */
	public function testExcludedCollectionIsIndistinguishableFromMissing(): void {
		$identity = new CollectionIdentity('deck.board', '7');
		$policy = $this->createMock(CollectionExclusions::class);
		$policy->expects(self::once())->method('excludes')->with($identity)->willReturn(true);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::notFound());
		(new CollectionExclusionGuard($policy))->assertAllowed($identity);
	}

	/** @return void No matching rule leaves the native ACL/grants/scopes decision to the caller. */
	public function testUnexcludedIdentityReturnsNormally(): void {
		$policy = $this->createMock(CollectionExclusions::class);
		$policy->expects(self::once())->method('excludes')->willReturn(false);
		(new CollectionExclusionGuard($policy))->assertAllowed(new CollectionIdentity('calendar.subscription', '7'));
	}

	/** @return void Policy failure cannot be converted to permission. */
	public function testUnavailablePolicyPropagates(): void {
		$policy = $this->createMock(CollectionExclusions::class);
		$policy->method('excludes')->willThrowException(new PolicyUnavailable());
		$this->expectException(PolicyUnavailable::class);
		(new CollectionExclusionGuard($policy))->assertAllowed(new CollectionIdentity('calendar.collection', '7'));
	}
}
