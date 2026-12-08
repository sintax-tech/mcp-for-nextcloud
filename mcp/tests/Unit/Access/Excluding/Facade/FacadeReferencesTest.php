<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\AdministrativeItemRule;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventRulePayload, OccurrenceExclusionIdentity, OccurrenceNativeAdmission, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection};
use PHPUnit\Framework\TestCase;

/** Occurrence dispatch preserves the existing single-use reference and undo lifecycle. */
final class FacadeReferencesTest extends TestCase {
	/** @return void Duplicate consumption returns null receipt and its audit ID cannot be dispatched to undo. */
	public function testReferenceOnlyConsumptionCannotBeUndone(): void {
		$f = new FacadeFixture($this);
		$first = $this->issue($f);
		$f->directory()->addAdministrativeRule('alice', $first['revision'], AdministrativeItemRule::occurrenceFromReference($first['reference']));
		$second = $this->issue($f);
		$result = $f->directory()->addAdministrativeRule('alice', $second['revision'], AdministrativeItemRule::occurrenceFromReference($second['reference']));
		self::assertTrue($result['changed']);
		self::assertNull($result['receiptId']);
		self::assertSame($f->events->policy->revision(), $result['revision']);
		self::assertCount(1, $f->events->document->decode($f->events->raw())['rules']);
		$audits = [];
		foreach ($f->events->policy->eventRows() as $row) {
			$event = $f->events->policy->events->find($row['id']);
			if ($event['payload']['action'] === EventRulePayload::REF_CONSUME) {
				$audits[] = $event['id'];
			}
		}
		self::assertCount(1, $audits);
		$this->expectException(InvalidArgumentException::class);
		$f->directory()->undo('alice', $audits[0]);
	}

	/** @return void Undo restores rules while preserving current admission references and never resurrecting consumed ones. */
	public function testAdministrativeUpdateUndoDoesNotResurrectTheReference(): void {
		$f = new FacadeFixture($this);
		$issued = $this->issue($f);
		$result = $f->directory()->addAdministrativeRule('alice', $issued['revision'], AdministrativeItemRule::occurrenceFromReference($issued['reference']));
		self::assertNotNull($result['receiptId']);
		$undone = $f->directory()->undo('alice', $result['receiptId']);
		self::assertTrue($undone['changed']);
		self::assertNull($undone['receiptId']);
		$value = $f->events->document->decode($f->events->raw());
		self::assertSame([], $value['rules']);
		self::assertSame([], $value['admissionRefs']);
		$this->expectException(InvalidArgumentException::class);
		$f->directory()->addAdministrativeRule('alice', $undone['revision'], AdministrativeItemRule::occurrenceFromReference($issued['reference']));
	}

	/**
	 * @param FacadeFixture $f Existing mutation engine and native admission port double.
	 * @return array Issued reference metadata, without a personal mark promotion.
	 */
	private function issue(FacadeFixture $f): array {
		$selection = new PersonalEventSelection('shared', 'event.ics', 'private-uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'),
		));
		$admission = $this->createMock(OccurrenceNativeAdmission::class);
		$admission->expects(self::once())->method('admit')->with('alice', $selection)->willReturn(
			new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'private-uid', 'native-owner'),
				OccurrenceRecurrenceId::date('20261201')),
		);
		return $f->events->references->issue($f->events->policy->revision(), 'alice', $selection, $admission);
	}
}
