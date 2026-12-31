<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Deck\Db\{Card, CardMapper, Stack, StackMapper};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardProtectionSnapshot, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Modules\Deck\Integration\{DeckServiceContext, TrashProtection};
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Verifies that an excluded descendant blocks restoration of its list and board. */
final class TrashProtectionTest extends TestCase {
	/** @return iterable<string,array{string}> Native card queries used during container admission. */
	public static function cardStates(): iterable {
		yield 'active' => ['findAllByStack'];
		yield 'archived' => ['findAllArchived'];
		yield 'deleted' => ['findDeleted'];
	}

	/** @param string $query Native query returning the protected descendant. */
	#[DataProvider('cardStates')]
	public function testProtectedCardRefusesItsList(string $query): void {
		[$protection, $policy] = $this->fixture($query);
		self::assertFalse($protection->allows('alice', 7, 8, $policy));
		self::assertTrue($protection->allows('alice', 7, 9, $policy));
	}

	/** @param string $query Native query returning the protected descendant. */
	#[DataProvider('cardStates')]
	public function testProtectedCardRefusesItsBoard(string $query): void {
		[$protection, $policy] = $this->fixture($query);
		self::assertFalse($protection->allows('alice', 7, null, $policy));
	}

	/** @param string $query Query in which the protected card appears.
	 * @return array{TrashProtection,CardProtectionSnapshot} Guard and a real administrative card exclusion. */
	private function fixture(string $query): array {
		$card = new Card(['id' => 70, 'stackId' => 8]);
		$cards = $this->createStub(CardMapper::class);
		foreach (['findAllByStack' => 8, 'findAllArchived' => 8, 'findDeleted' => 7] as $method => $parent) {
			$cards->method($method)->willReturnCallback(static fn (int $id): array =>
				$method === $query && $id === $parent ? [$card] : []);
		}
		$stacks = $this->createStub(StackMapper::class);
		$stacks->method('findAll')->willReturn([new Stack(['id' => 9])]);
		$stacks->method('findDeleted')->willReturn([new Stack(['id' => 8])]);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([[CardMapper::class, $cards], [StackMapper::class, $stacks]]);

		$config = $this->createStub(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturn((new CardRuleCodec())->encode(
			new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)])));
		return [new TrashProtection(new DeckServiceContext($container)), CardProtectionSnapshot::fromConfig(new CardRuleConfig($config))];
	}
}
