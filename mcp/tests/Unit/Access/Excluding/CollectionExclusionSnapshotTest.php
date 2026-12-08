<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\{CollectionExclusionSnapshot, CollectionExclusionStore};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** A notification batch can only receive an immutable snapshot produced through the validated store port. */
final class CollectionExclusionSnapshotTest extends TestCase {
	/** @return void Construction reads once, while repeated access stays pure and cannot modify the captured set. */
	public function testSnapshotIsImmutableAndOnlyConstructedFromTheStore(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->expects(self::once())->method('clearCache')->with(false);
		$config->expects(self::once())->method('getValueString')->willReturn('{"v":1,"rules":[{"ruleId":"deny","kind":"deck.board","resourceId":"7","createdAt":1}]}');
		$snapshot = CollectionExclusionSnapshot::fromStore(new CollectionExclusionStore($config));
		$copy = $snapshot->identities(); $copy['deck.board:8'] = true;
		self::assertSame(['deck.board:7' => true], $snapshot->identities());
		self::assertTrue((new ReflectionClass($snapshot))->isReadOnly());
		self::assertTrue((new ReflectionClass($snapshot))->getConstructor()->isPrivate());
	}

	/** @return void An invalid document cannot produce a permissive typed snapshot. */
	public function testInvalidStoreCannotCreateASnapshot(): void {
		$config = $this->createMock(IAppConfig::class); $config->method('getValueString')->willReturn('{}');
		$this->expectException(PolicyUnavailable::class);
		CollectionExclusionSnapshot::fromStore(new CollectionExclusionStore($config));
	}
}
