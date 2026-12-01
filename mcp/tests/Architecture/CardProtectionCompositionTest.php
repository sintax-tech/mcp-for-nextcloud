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
	/** @return void Omitting a snapshot with a real binding still applies its denial before any Deck content read. */
	public function testOmittedSnapshotReadsTheMandatoryRealPolicyInsteadOfBypassingIt(): void {
		$config = $this->createMock(\OCP\IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('getValueString')->willReturn((new \OCA\Mcp\Access\Excluding\Cards\CardRuleCodec())->encode(
			new \OCA\Mcp\Access\Excluding\Cards\CardRuleDocument([], [new \OCA\Mcp\Access\Excluding\Cards\CardAdministrativeRule(str_repeat('a', 32), '70', 1)]),
		));
		$reader = new \OCA\Mcp\Access\Excluding\Cards\CardRuleEnforcement(new \OCA\Mcp\Access\Excluding\Cards\CardRuleConfig($config));
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::once())->method('get')->with(CardProtections::class)->willReturn($reader);
		$gateway = new DeckServiceGateway($container, $this->createMock(ITimeFactory::class));
		$this->expectException(\OCA\Mcp\Modules\Deck\Failures\DeckRefusalException::class);
		$gateway->findCard('alice', 70);
	}

	/** @return void The native personal picker never receives an MCP card/board filter. */
	public function testPersonalPickerKeepsItsNativeReadContract(): void {
		$source = (string)file_get_contents(__DIR__ . '/../../lib/Modules/Deck/Integration/PersonalCardCandidatesAdapter.php');
		$source = implode('', array_map(static fn (mixed $token): string => is_array($token)
			? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token, token_get_all($source)));
		foreach (['CardProtections', 'CardProtectionSnapshot', 'BoardScope', 'ScopedDeckGateway'] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $source);
		}
	}

}
