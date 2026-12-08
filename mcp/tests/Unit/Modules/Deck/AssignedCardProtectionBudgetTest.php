<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\{Assignment, AssignmentMapper};
use OCA\Deck\Service\BoardService;
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardProtectionSnapshot, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Deck\Integration\{AssignedCards, DeckServiceContext};
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Protected assignments do not consume the dossier budget, and an indeterminate native scan never claims completeness. */
final class AssignedCardProtectionBudgetTest extends TestCase {
	/** @param list<int> $ids Native participant rows. @return list<int> Admitted card IDs. */
	private function read(array $ids): array {
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)])));
		$facts = CardProtectionSnapshot::fromConfig(new CardRuleConfig($config));
		$mapper = $this->createMock(AssignmentMapper::class);
		$mapper->method('findByParticipant')->willReturn(array_map(static fn (int $id): Assignment => new Assignment(['cardId' => $id]), $ids));
		$board = $this->createMock(BoardService::class);
		$c = $this->createMock(ContainerInterface::class);
		$c->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
			BoardService::class => $board, AssignmentMapper::class => $mapper, default => throw new \LogicException($id),
		});
		return (new AssignedCards(new DeckServiceContext($c)))->ids('alice', 'bob', $facts);
	}
	/** @return void The first twenty protected rows cannot hide an admitted card behind them. */
	public function testDeniedRowsPrecedeTheAdmittedBudget(): void {
		self::assertSame([71], $this->read([...array_fill(0, 20, 70), 71]));
	}
	/** @return void Duplicate native rows beyond the safe inspection proof fail closed instead of an invented empty dossier. */
	public function testIndeterminateNativeInspectionFailsClosed(): void {
		$this->expectException(PolicyUnavailable::class);
		$this->read(array_fill(0, CardRuleDocument::MAX_RULES + AssignedCards::MAX_IDS + 1, 70));
	}
}
