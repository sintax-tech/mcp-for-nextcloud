<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Deck;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

use OCA\Deck\Db\{Card, CardMapper};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardProtectionSnapshot};
use OCA\Mcp\Modules\Deck\Integration\AdmittedCardPage;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/** Native paging counts admitted rows, with one immutable official policy for every native chunk. */
final class AdmittedCardPageTest extends TestCase {
	/** @return void Protected rows do not consume offset or limit, even across multiple native chunks. */
	public function testFilteringPrecedesPaginationAndUsesBoundedNativePages(): void {
		$rules = array_map(static fn (int $id): CardAdministrativeRule => new CardAdministrativeRule(str_pad(dechex($id), 32, '0', STR_PAD_LEFT), (string)$id, 1), range(1, 200));
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument([], $rules)));
		$facts = CardProtectionSnapshot::fromConfig(new CardRuleConfig($config));
		$rows = array_map(static fn (int $id): Card => new Card(['id' => $id]), range(1, 240));
		$mapper = $this->createMock(CardMapper::class); $pages = [];
		$mapper->method('findAll')->willReturnCallback(static function (int $stack, int $limit, int $offset) use ($rows, &$pages): array {
			self::assertSame(10, $stack); self::assertLessThanOrEqual(100, $limit); $pages[] = $offset;
			return array_slice($rows, $offset, $limit);
		});
		$page = (new AdmittedCardPage($mapper))->read('alice', 10, 2, 1, $facts);
		self::assertSame([202, 203], array_map(static fn (Card $card): int => (int)$card->getId(), $page));
		self::assertSame([0, 100, 200], $pages);
	}
}
