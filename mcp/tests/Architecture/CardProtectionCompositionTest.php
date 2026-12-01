<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Architecture;

use OCA\Mcp\Access\Excluding\Cards\CardProtections;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Integration\DeckServiceGateway;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Real composition must not fabricate permissive card facts when a caller omits the explicit snapshot. */
final class CardProtectionCompositionTest extends TestCase {
	/** @return void The production collection guard requires the item port without widening its board predicate. */
	public function testCardPolicyIsAnExplicitRequiredDependency(): void {
		$parameter = (new \ReflectionMethod(BoardScope::class, '__construct'))->getParameters()[2];
		self::assertSame(CardProtections::class, (string)$parameter->getType());
		self::assertFalse($parameter->isOptional()); self::assertFalse($parameter->allowsNull());
	}

	/** @return void No native service, card content or permissive default exists behind a missing legacy port. */
	public function testNativeCallerOmittingSnapshotFailsClosedWithoutTheBinding(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(CardProtections::class)->willThrowException(new \RuntimeException('missing binding'));
		$gateway = new DeckServiceGateway($container, $this->createMock(ITimeFactory::class));
		$this->expectException(PolicyUnavailable::class);
		$gateway->findCard('alice', 70);
	}
}
