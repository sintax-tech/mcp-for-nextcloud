<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventAdmissionReference, EventExclusionIdentity, OccurrenceExclusionIdentity, OccurrenceNativeAdmission, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection, PersonalOccurrenceReferences, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Receipts\ReceiptRestorer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\TestCase;

/** Owner reference facade delegates all effects and snapshots to the existing Calendar policy participant. */
final class PersonalOccurrenceReferencesTest extends TestCase {
	/** @return void Only an explicit issue calls native admission; list and revoke do not create marks or an undo receipt. */
	public function testIssueListAndRevokeUseTheSameEnvelopeAndRevision(): void {
		$f = new EventRuleFixture($this);
		$selection = $this->selection();
		$admission = $this->createMock(OccurrenceNativeAdmission::class);
		$admission->expects(self::once())->method('admit')->with('alice', $selection)->willReturnCallback(function () use ($f) {
			self::assertFalse($f->policy->database->dbal->isTransactionActive());
			return $this->identity('private-uid');
		});
		$service = $this->service($f, $admission);
		$issued = $service->issue('alice', $f->policy->revision(), $selection);
		self::assertSame(['revision', 'reference', 'expiresAt'], array_keys($issued));
		$raw = $f->raw();
		$rows = $f->policy->eventRows();
		$list = $service->list('alice');
		self::assertSame($issued['revision'], $list['revision']);
		self::assertSame([['reference' => $issued['reference'], 'uid' => 'private-uid', 'rid' => 'date:20261201',
			'createdAt' => $f->policy->now, 'expiresAt' => $issued['expiresAt']]], $list['items']);
		self::assertSame($raw, $f->raw());
		self::assertSame($rows, $f->policy->eventRows());
		self::assertSame([], $f->document->decode($f->raw())['rules']);
		$revoked = $service->revoke('alice', $issued['revision'], $issued['reference']);
		self::assertSame(['revision', 'changed'], array_keys($revoked));
		self::assertTrue($revoked['changed']);
		self::assertSame([], $service->list('alice')['items']);
	}

	/** @return void Live own references page deterministically, with no foreign/expired/future rows or hidden policy fields. */
	public function testListingFiltersActorAndLifetimeBeforePaging(): void {
		$f = new EventRuleFixture($this);
		$refs = [];
		for ($i = 51; $i >= 0; --$i) $refs[] = $this->reference($i, 'alice', 'uid-' . $i, $f->policy->now - $i);
		$refs[] = $this->reference(1000, 'bob', 'foreign', $f->policy->now);
		$refs[] = $this->reference(1001, 'alice', 'expired', $f->policy->now - ReceiptRestorer::RECEIPT_TTL);
		$refs[] = $this->reference(1002, 'alice', 'future', $f->policy->now + 1);
		$f->seed($f->document->encode([], $refs));
		$service = $this->service($f);
		$first = $service->list('alice');
		$second = $service->list('alice', 2);
		self::assertSame(['revision', 'items', 'page', 'pageSize', 'hasMore'], array_keys($first));
		self::assertCount(50, $first['items']);
		self::assertTrue($first['hasMore']);
		self::assertSame(1, $first['page']);
		self::assertSame(50, $first['pageSize']);
		self::assertSame('uid-0', $first['items'][0]['uid']);
		self::assertSame(['uid-50', 'uid-51'], array_column($second['items'], 'uid'));
		self::assertFalse($second['hasMore']);
		self::assertSame($first['revision'], $second['revision']);
		self::assertSame([], $service->list('alice', 10000)['items']);
		foreach ($first['items'] as $item) self::assertSame(['reference', 'uid', 'rid', 'createdAt', 'expiresAt'], array_keys($item));
	}

	/** @return void Session mismatches and invalid pages are refused before any native admission or policy effect. */
	public function testForeignOrDisabledSessionAndInvalidPageStayClosed(): void {
		$f = new EventRuleFixture($this);
		foreach ([['bob', true], ['alice', false]] as [$actor, $enabled]) {
			$service = $this->service($f, null, $enabled);
			foreach (['list', 'issue', 'revoke'] as $method) {
				try {
					match ($method) {
						'list' => $service->list($actor), 'issue' => $service->issue($actor, $f->policy->revision(), $this->selection()),
						default => $service->revoke($actor, $f->policy->revision(), 'event-admission:' . str_repeat('a', 32)),
					};
					self::fail('Foreign or disabled actor must be refused');
				} catch (InvalidArgumentException $error) { self::assertNull($error->getPrevious()); }
			}
		}
		foreach ([0, 10001] as $page) {
			try { $this->service($f)->list('alice', $page); self::fail('Invalid page admitted'); }
			catch (InvalidArgumentException) {}
		}
		self::assertNull($f->raw());
		self::assertSame([], $f->policy->eventRows());
	}

	/** @return void An expired own reference gets the same atomic refusal as an unknown one, with no policy change. */
	public function testExpiredReferenceCannotBeRevokedOrListed(): void {
		$f = new EventRuleFixture($this);
		$ref = $this->reference(1, 'alice', 'private-uid', $f->policy->now - ReceiptRestorer::RECEIPT_TTL);
		$f->seed($f->document->encode([], [$ref]));
		$raw = $f->raw();
		$revision = $f->policy->revision();
		$service = $this->service($f);
		self::assertSame([], $service->list('alice')['items']);
		try { $service->revoke('alice', $revision, $ref->ref); self::fail('Expired reference must be unavailable'); }
		catch (InvalidArgumentException $error) { self::assertSame('Event reference unavailable', $error->getMessage()); }
		self::assertSame($raw, $f->raw());
		self::assertSame($revision, $f->policy->revision());
		self::assertSame([], $f->policy->eventRows());
	}

	/** @return void The entire strict envelope must validate even when no row belongs to the actor. */
	public function testIndeterminateDocumentNeverBecomesAnEmptyReferencePage(): void {
		$f = new EventRuleFixture($this);
		$f->seed('{"v":999,"rules":[],"admissionRefs":[]}');
		$this->expectException(PolicyUnavailable::class);
		$this->service($f)->list('alice');
	}

	/** @param EventRuleFixture $f Shared real participant. @param OccurrenceNativeAdmission|null $admission Native boundary.
	 * @param bool $enabled Session state. @return PersonalOccurrenceReferences Owner-only facade with the shared clock.
	 */
	private function service(EventRuleFixture $f, ?OccurrenceNativeAdmission $admission = null, bool $enabled = true): PersonalOccurrenceReferences {
		if ($admission === null) { $admission = $this->createMock(OccurrenceNativeAdmission::class); $admission->expects(self::never())->method('admit'); }
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn($enabled);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $f->policy->now);
		return new PersonalOccurrenceReferences($f->references, $f->transaction, $f->document, $admission, $session, $time);
	}

	/** @return PersonalOccurrenceSelection Exact source pointer and native bounded query, no authorization claim. */
	private function selection(): PersonalOccurrenceSelection {
		return new PersonalOccurrenceSelection(new PersonalEventSelection('shared', 'event.ics', 'private-uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'),
		)), OccurrenceRecurrenceId::date('20261201'));
	}

	/** @param string $uid Exact native UID. @return OccurrenceExclusionIdentity Administrative scope returned by native admission. */
	private function identity(string $uid): OccurrenceExclusionIdentity {
		return new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', $uid, 'native-owner'), OccurrenceRecurrenceId::date('20261201'));
	}

	/** @param int $id Opaque unique seed. @param string $actor Issuer, not native owner. @param string $uid Native UID.
	 * @param int $createdAt Issuance clock. @return EventAdmissionReference Existing reference value without another storage model.
	 */
	private function reference(int $id, string $actor, string $uid, int $createdAt): EventAdmissionReference {
		return new EventAdmissionReference('event-admission:' . str_pad(dechex($id), 32, '0', STR_PAD_LEFT), $actor, $this->identity($uid), $createdAt);
	}
}
