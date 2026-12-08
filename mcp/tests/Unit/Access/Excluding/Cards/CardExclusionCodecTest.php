<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardExclusionRule, CardExclusionCodec};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Personal identity is the exact session actor plus card ID, independent of board location and all content. */
final class CardExclusionCodecTest extends TestCase {
	/** @return void Actor casing and copying to a new ID never inherit another mark. */
	public function testRoundTripAndActorCardIdentity(): void {
		$rule = new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 1796120000);
		$codec = new CardExclusionCodec();
		$raw = $codec->encode('alice', [$rule]);
		self::assertEquals([$rule], $codec->decode('alice', $raw));
		self::assertNotSame($rule->key(), (new CardExclusionRule(str_repeat('b', 32), 'Alice', '7', 1796120000))->key());
		self::assertNotSame($rule->key(), (new CardExclusionRule(str_repeat('b', 32), 'alice', '8', 1796120000))->key());
		self::assertSame(['ruleId', 'cardId', 'createdAt'], array_keys(json_decode($raw, true)['rules'][0]));
		self::assertSame([], $codec->decode('alice', null));
		$this->expectException(PolicyUnavailable::class);
		$codec->decode('bob', $raw);
	}

	/** @return void Corruption or foreign data never becomes an empty permissive document. */
	public function testInvalidPersonalDocumentsFailClosed(): void {
		$rule = ['ruleId' => str_repeat('a', 32), 'cardId' => '7', 'createdAt' => 1796120000];
		$invalid = ['', '{}', '[]', '{"v":1,"actor":"alice","rules":{}}'];
		foreach ([['cardId' => '07'], ['cardId' => 7], ['ruleId' => '7'], ['title' => 'Private'], ['boardId' => '8'], ['createdAt' => '2030-01-01']] as $change) {
			$invalid[] = json_encode(['v' => 1, 'actor' => 'alice', 'rules' => [array_replace($rule, $change)]]);
		}
		$invalid[] = json_encode(['v' => 2, 'actor' => 'alice', 'rules' => []]);
		$invalid[] = json_encode(['v' => 1, 'actor' => 'alice', 'rules' => [$rule, $rule]]);
		foreach ($invalid as $raw) {
			try { (new CardExclusionCodec())->decode('alice', $raw); self::fail('Invalid personal state accepted'); }
			catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}
}
