<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Events;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\EventAdmissionReference;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\EventExclusionRule;
use OCA\Mcp\Access\Excluding\Events\EventRuleDocument;
use OCA\Mcp\Access\Excluding\Events\EventRuleRegistry;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId;
use OCA\Mcp\Access\Excluding\Events\OccurrenceRuleCodec;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** Actual occurrence codec and shared envelope compose without a second persistence model. */
final class OccurrenceRuleDocumentTest extends TestCase {
	/** @return array{EventRuleDocument,string,OccurrenceExclusionIdentity} real document containing a rule and intentional reference */
	private function document(): array {
		$codec = new EventRuleDocument(new EventRuleRegistry([new OccurrenceRuleCodec()]));
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-15T09:00:00-04:00'));
		$personal = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('issuer', 'exact-uid'), $rid);
		$admin = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'exact-uid', 'native-owner'), $rid);
		$raw = $codec->encode([new EventExclusionRule(str_repeat('a', 32), $personal, 123)], [
			new EventAdmissionReference('event-admission:' . str_repeat('b', 32), 'issuer', $admin, 124),
		]);
		return [$codec, $raw, $admin];
	}

	/** @return void rule actor, reference issuer and common native owner retain separate typed namespaces */
	public function testReferenceAndPersonalRuleRoundTripWithoutLosingRidOrOwner(): void {
		[$document, $raw, $admin] = $this->document();
		$value = $document->decode($raw);
		self::assertCount(1, $value['rules']);
		self::assertCount(1, $value['admissionRefs']);
		$personal = $value['rules'][0]->identity;
		$ref = $value['admissionRefs'][0];
		self::assertInstanceOf(OccurrenceExclusionIdentity::class, $personal);
		self::assertSame('issuer', $personal->baseIdentity()->subjectId);
		self::assertSame('issuer', $ref->owner);
		self::assertSame('native-owner', $ref->identity->baseIdentity()->subjectId);
		self::assertSame($admin->key(), $ref->identity->key());
		self::assertSame('instant:20270315T130000Z', $personal->rid->key());
		self::assertSame($raw, $document->encode($value['rules'], $value['admissionRefs']));
	}

	/** @return void an installation missing the occurrence codec cannot partially accept a mixed document */
	public function testMissingOccurrenceCodecRefusesTheWholeDocument(): void {
		[, $raw] = $this->document();
		$this->expectException(PolicyUnavailable::class);
		(new EventRuleDocument())->decode($raw);
	}

	/** @return void a malformed trailing reference invalidates even an earlier valid personal rule */
	public function testMalformedReferenceNeverProducesAPartialRuleList(): void {
		[$document, $raw] = $this->document();
		$value = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
		$value['admissionRefs'][0]['identity']['rid']['value'] = 'private-malformed-rid';
		try {
			$document->decode(json_encode($value, JSON_THROW_ON_ERROR));
			self::fail('The complete document must be refused');
		} catch (PolicyUnavailable $error) {
			self::assertSame('Event exclusion policy unavailable', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}
}
