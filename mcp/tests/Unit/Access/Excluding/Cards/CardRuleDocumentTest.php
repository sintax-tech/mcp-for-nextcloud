<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Cards;

use OCA\Mcp\Access\Excluding\Cards\{CardExclusionRule, CardAdministrativeRule, CardRuleDocument, CardRuleCodec};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Card storage keeps personal and administrative layers distinct; neither is a Calendar UID or a content snapshot. */
final class CardRuleDocumentTest extends TestCase {
	/** @return void One personal mark restricts its actor only; a separate administrative rule restricts all actors. */
	public function testLayersAndActorIdentityRemainSeparate(): void {
		$document = new CardRuleDocument([new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 1796120000)],
			[new CardAdministrativeRule(str_repeat('b', 32), '8', 1796120000)]);
		$codec = new CardRuleCodec(); $raw = $codec->encode($document); $read = $codec->decode($raw);
		self::assertTrue($read->excludes('alice', '7')); self::assertFalse($read->excludes('bob', '7'));
		self::assertTrue($read->excludes('alice', '8')); self::assertTrue($read->excludes('bob', '8'));
		self::assertFalse($read->excludes('Alice', '7')); self::assertFalse($read->excludes('alice', '9'));
		self::assertSame($raw, $codec->encode($read));
		self::assertSame(['v', 'personal', 'administrative'], array_keys(json_decode($raw, true)));
		self::assertSame([], $codec->decode(null)->personal);
	}

	/** @return void Unknown versions/fields, duplicate identities and oversize storage are unavailable, never empty. */
	public function testInvalidDocumentAndByteLimitFailClosed(): void {
		$codec = new CardRuleCodec();
		foreach (['', '[]', '{}', '{"v":2,"personal":[],"administrative":[]}',
			'{"v":1,"personal":[],"administrative":[],"title":"Private"}',
			'{"v":1,"personal":{},"administrative":[]}', str_repeat(' ', 1048577)] as $raw) {
			try { $codec->decode($raw); self::fail('Invalid card document accepted'); }
			catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}

	/** @return void A declared cap is checked before any configuration write; actors cannot bypass it with layers. */
	public function testCombinedRuleCountLimitAndDuplicates(): void {
		$codec = new CardRuleCodec();
		$personal = new CardExclusionRule(str_repeat('a', 32), 'alice', '7', 1796120000);
		try { $codec->encode(new CardRuleDocument([$personal, $personal], [])); self::fail('Duplicate mark accepted'); }
		catch (PolicyUnavailable) { self::assertTrue(true); }
		$rules = [];
		for ($i = 1; $i <= 2001; $i++) { $rules[] = new CardAdministrativeRule(str_pad(dechex($i), 32, '0', STR_PAD_LEFT), (string)$i, 1796120000); }
		$this->expectException(PolicyUnavailable::class);
		$codec->encode(new CardRuleDocument([], $rules));
	}
}
