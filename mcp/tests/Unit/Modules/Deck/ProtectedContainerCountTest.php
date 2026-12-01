<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\{Card, CardMapper, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardProtectionSnapshot, CardRuleCodec, CardRuleConfig, CardRuleDocument};
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\{CardReferenceFilter, DeckCardCounts, DeckServiceContext, DeckStacks};
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Protected contents refuse container deletion rather than fabricating an empty filtered count. */
final class ProtectedContainerCountTest extends TestCase {
	/** @return void The manage check precedes native reads and the scalar count is never returned for a protected container. */
	public function testProtectedStackRefusesBeforeAuthoritativeCountCanBeProjected(): void {
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)])));
		$facts = CardProtectionSnapshot::fromConfig(new CardRuleConfig($config));
		$checked = false;
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('checkPermission')->willReturnCallback(static function () use (&$checked): bool { $checked = true; return true; });
		$cards = $this->createMock(CardMapper::class);
		$cards->expects(self::once())->method('findAll')->willReturnCallback(static function () use (&$checked): array {
			self::assertTrue($checked); return [new Card(['id' => 70])];
		});
		$cards->expects(self::once())->method('findAllArchived')->willReturn([]);
		$board = $this->createMock(BoardService::class); $stacks = $this->createMock(StackMapper::class);
		$c = $this->createMock(ContainerInterface::class);
		$c->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
			BoardService::class => $board, PermissionService::class => $permissions, StackMapper::class => $stacks, CardMapper::class => $cards,
			default => throw new \LogicException($id),
		});
		$services = new DeckServiceContext($c);
		$native = new DeckStacks($services, new CardReferenceFilter($services), new DeckCardCounts($services));
		$this->expectException(DeckRefusalException::class);
		$native->stackCardCount('alice', 10, $facts);
	}
}
