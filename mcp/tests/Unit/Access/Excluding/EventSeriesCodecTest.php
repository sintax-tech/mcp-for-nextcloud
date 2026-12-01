<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventRuleIdentity, EventSeriesCodec};
use PHPUnit\Framework\TestCase;

/** The shared codec preserves the typed layer instead of flattening an occurrence into a series. */
final class EventSeriesCodecTest extends TestCase {
	/** @return void Every supported series layer round-trips exact bytes through the same closed codec. */
	public function testSeriesLayersRoundTripWithoutChangingIdentity(): void {
		$codec = new EventSeriesCodec();
		self::assertSame('series', $codec->family());
		foreach ([EventExclusionIdentity::personal('actor', 'uid'), EventExclusionIdentity::administrative('common', 'uid', 'owner'),
			EventExclusionIdentity::administrative('scheduled', 'uid', null)] as $identity) {
			self::assertInstanceOf(EventRuleIdentity::class, $identity);
			self::assertSame($identity, $identity->baseIdentity());
			self::assertSame('series', $identity->family());
			$decoded = $codec->decode($codec->encode($identity));
			self::assertSame($identity->key(), $decoded->key());
			self::assertSame($identity->kind, $decoded->baseIdentity()->kind);
		}
	}

	/** @return void Extra RID, content or privilege fields cannot be accepted as series policy. */
	public function testExtraFieldsAndUnknownKindsAreRefused(): void {
		$codec = new EventSeriesCodec();
		$valid = ['kind' => 'personal.uid', 'subjectId' => 'actor', 'uid' => 'uid'];
		foreach ([['rid' => 'SECRET-RID'], ['title' => 'SECRET-TITLE'], ['organizer' => true], ['kind' => 'unknown'],
			['subjectId' => null], ['uid' => 42]] as $change) {
			try {
				$codec->decode(array_replace($valid, $change));
				self::fail('Malformed or extended series identity accepted');
			} catch (InvalidArgumentException $error) { self::assertStringNotContainsString('SECRET', $error->getMessage()); }
		}
	}

	/** @return void The administrative declaration is not guessed from a missing or extra subject dimension. */
	public function testSubjectDimensionRemainsStrictForAdministrativeTypes(): void {
		$codec = new EventSeriesCodec();
		foreach ([['kind' => 'admin.uid', 'subjectId' => 'actor', 'uid' => 'uid'],
			['kind' => 'admin.owner_uid', 'subjectId' => null, 'uid' => 'uid']] as $value) {
			try { $codec->decode($value); self::fail('Invalid administrative scope accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Invalid administrative event identity', $error->getMessage()); }
		}
	}
}
