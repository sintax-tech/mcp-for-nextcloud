<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\EventRuleIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRuleCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Lossless strict occurrence extension of the shared Calendar rule envelope. Tests are written before the codec. */
final class OccurrenceRuleCodecTest extends TestCase {
	/** @return void personal DATE and administrative DATE-TIME retain every typed dimension through persistence */
	public function testRoundTripNeverFlattensOccurrenceIntoSeries(): void {
		$codec = new OccurrenceRuleCodec();
		$rules = [
			new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'Exact-UID'), OccurrenceRecurrenceId::date('20270315')),
			new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'Exact-UID', null), OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T09:00:00-04:00'))),
			new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'Exact-UID', 'owner'), OccurrenceRecurrenceId::date('20270315')),
		];
		self::assertSame('occurrence', $codec->family());
		foreach ($rules as $rule) {
			self::assertInstanceOf(EventRuleIdentity::class, $rule);
			self::assertSame('occurrence', $rule->family());
			self::assertSame($rule->event, $rule->baseIdentity());
			$encoded = $codec->encode($rule);
			self::assertSame(['event', 'rid'], array_keys($encoded));
			self::assertSame(['type', 'value'], array_keys($encoded['rid']));
			$decoded = $codec->decode($encoded);
			self::assertInstanceOf(OccurrenceExclusionIdentity::class, $decoded);
			self::assertSame($rule->key(), $decoded->key());
			self::assertSame($encoded, $codec->encode($decoded));
		}
		self::assertSame(['type' => 'instant', 'value' => '20270315T130000Z'], $codec->encode($rules[1])['rid']);
	}

	/** @return iterable<string,array{array<string,mixed>}> the complete payload has a closed shape */
	public static function invalid(): iterable {
		$base = ['event' => ['kind' => 'personal.uid', 'subjectId' => 'alice', 'uid' => 'secret-uid'], 'rid' => ['type' => 'date', 'value' => '20270315']];
		yield 'extra top-level field' => [$base + ['title' => 'private title']];
		yield 'missing RID' => [['event' => $base['event']]];
		yield 'extra event field' => [array_replace($base, ['event' => $base['event'] + ['organizer' => 'private owner']])];
		yield 'extra RID field' => [array_replace($base, ['rid' => $base['rid'] + ['tzid' => 'UTC']])];
		yield 'invalid DATE' => [array_replace($base, ['rid' => ['type' => 'date', 'value' => '20270229']])];
		yield 'instant passed as DATE' => [array_replace($base, ['rid' => ['type' => 'date', 'value' => '20270315T000000Z']])];
		yield 'noncanonical offset' => [array_replace($base, ['rid' => ['type' => 'instant', 'value' => '2027-03-15T09:00:00-04:00']])];
		yield 'normalized instant' => [array_replace($base, ['rid' => ['type' => 'instant', 'value' => '20270229T120000Z']])];
		yield 'unknown RID type' => [array_replace($base, ['rid' => ['type' => 'floating', 'value' => 'secret-rid']])];
		yield 'numeric RID' => [array_replace($base, ['rid' => ['type' => 'date', 'value' => 20270315]])];
		yield 'non-object RID' => [array_replace($base, ['rid' => 'secret-rid'])];
	}

	/** @param array<string,mixed> $value invalid persisted identity @return void errors never echo identity fields */
	#[DataProvider('invalid')]
	public function testInvalidEnvelopeIdentityHasOnlyAGenericError(array $value): void {
		try {
			(new OccurrenceRuleCodec())->decode($value);
			self::fail('Malformed occurrence identity must be rejected');
		} catch (InvalidArgumentException $error) {
			self::assertSame('Invalid occurrence rule identity', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}

	/** @return void series identities cannot enter the occurrence codec */
	public function testSeriesEncodingIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		(new OccurrenceRuleCodec())->encode(EventExclusionIdentity::personal('alice', 'uid'));
	}
}
