<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Personal;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, PersonalEventSelection, PersonalEventQuery};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Tests\Unit\Access\Excluding\Facade\FacadeFixture;
use PHPUnit\Framework\TestCase;

/** Frozen owner facade contract, with real Calendar mutations and native port admission. */
final class PersonalMarksFacadeTest extends TestCase {
	/** @return void Foreign or disabled sessions never reach reads or mutations. */
	public function testSessionRefusalsPrecedePolicyAndNativeReads(): void {
		$f = new FacadeFixture($this);
		$f->native->expects(self::never())->method('assertReadable');
		$f->cards->expects(self::never())->method('markPersonal');
		foreach (['foreign', 'disabled'] as $case) {
			$f->enabled = $case !== 'disabled';
			try {
				$f->personal()->list($case === 'foreign' ? 'Alice' : 'alice', 1);
				self::fail('Invalid session admitted');
			} catch (InvalidArgumentException $error) {
				self::assertSame('Item protection unavailable', $error->getMessage());
			}
		}
		self::assertSame(0, $f->reads);
	}

	/** @return void Validate the entire batch before native I/O, including identities and required selections. */
	public function testInvalidBatchNeverPartiallyAdmitsCards(): void {
		$f = new FacadeFixture($this);
		$f->native->expects(self::never())->method('assertReadable');
		$missing = PersonalMarkTarget::event(EventExclusionIdentity::personal('alice', 'uid'));
		$foreign = PersonalMarkTarget::event(EventExclusionIdentity::personal('bob', 'uid'), $this->selection());
		foreach ([[PersonalMarkTarget::card('7'), $missing], [$foreign], array_fill(0, 51, PersonalMarkTarget::card('7'))] as $targets) {
			try {
				$f->personal()->status('alice', $targets);
				self::fail('Invalid target batch admitted');
			} catch (InvalidArgumentException) {
				self::assertSame(0, $f->reads);
			}
		}
	}

	/** @return void Native card checks happen through the prepare callback and revalidate the current session. */
	public function testCardPrepareRechecksSessionAndUsesOneExactNativeTarget(): void {
		$f = new FacadeFixture($this);
		$f->native->expects(self::once())->method('assertReadable')->with('alice', ['7']);
		$f->cards->expects(self::once())->method('markPersonal')->with('0', 'alice', '7', self::isInstanceOf(\Closure::class))
			->willReturnCallback(function ($revision, $actor, $id, $admit) use ($f): array {
				$admit();
				$f->actor = 'bob';
				try {
					$admit();
					self::fail('Changed session admitted');
				} catch (InvalidArgumentException) {
					return ['revision' => '1', 'receiptId' => null, 'changed' => false];
				}
			});
		self::assertFalse($f->personal()->mark('alice', '0', PersonalMarkTarget::card('7'))['changed']);
	}

	/** @return void Explicit false is preserved and missing status closes the entire request. */
	public function testStatusIsCompleteAndNeverDefaultsToFalse(): void {
		$f = new FacadeFixture($this);
		$target = PersonalMarkTarget::card('7');
		$f->native->expects(self::exactly(2))->method('assertReadable')->with('alice', ['7']);
		$status = ['markedByYou' => false, 'protectedByAdministrator' => false];
		$f->views['card']['status'] = [$target->key() => $status];
		self::assertSame([$target->key() => $status], $f->personal()->status('alice', [$target]));
		$f->views['card']['status'] = [];
		$this->expectException(PolicyUnavailable::class);
		$f->personal()->status('alice', [$target]);
	}

	/** @return void Calendar pointer is owner-only metadata and undo delegates to the existing receipt engine. */
	public function testCalendarMarkAndUndoUseTheRealPolicyEngine(): void {
		$f = new FacadeFixture($this);
		$target = PersonalMarkTarget::event(EventExclusionIdentity::personal('alice', 'uid'), $this->selection());
		$result = $f->personal()->mark('alice', '0', $target);
		self::assertTrue($result['changed']);
		self::assertNotNull($result['receiptId']);
		self::assertStringContainsString('selected.ics', $f->events->raw());
		$undone = $f->personal()->undo('alice', $result['receiptId']);
		self::assertTrue($undone['changed']);
		self::assertNull($undone['receiptId']);
	}

	/** @return void Removing an orphan mark routes once by the saved snapshot, with no native content read. */
	public function testOrphanRemovalDispatchesOnlyItsSavedFamily(): void {
		$f = new FacadeFixture($this);
		$f->native->expects(self::never())->method('assertReadable');
		$f->views['card']['marks'] = [['id' => 'opaque', 'kind' => 'card', 'createdAt' => 1, 'cardId' => '7']];
		$f->cards->expects(self::once())->method('unmarkPersonal')->with('0', 'alice', 'opaque')
			->willReturn(['revision' => '1', 'receiptId' => null, 'changed' => true]);
		self::assertTrue($f->personal()->unmark('alice', '0', 'opaque')['changed']);
	}

	/** @return void Receipt reuse, wrong owner and moved policy keep the family service's same generic refusal. */
	public function testCalendarUndoDoesNotTranslateFamilyRefusalsIntoConflicts(): void {
		$f = new FacadeFixture($this);
		$target = PersonalMarkTarget::event(EventExclusionIdentity::personal('alice', 'uid'), $this->selection());
		$first = $f->personal()->mark('alice', '0', $target);
		$f->events->commands->addAdministrative($first['revision'], 'root', EventExclusionIdentity::administrative('scheduled', 'another-uid', null));
		$before = $f->events->raw();
		try {
			$f->personal()->undo('alice', $first['receiptId']);
			self::fail('Moved receipt admitted');
		} catch (InvalidArgumentException $error) {
			self::assertSame('Item protection unavailable', $error->getMessage());
			self::assertSame($before, $f->events->raw());
		}
		$f->actor = 'bob';
		$this->expectException(InvalidArgumentException::class);
		$f->personal()->undo('bob', $first['receiptId']);
	}

	/** @return PersonalEventSelection Exact selected object, rather than a global UID search. */
	private function selection(): PersonalEventSelection {
		return new PersonalEventSelection('shared', 'selected.ics', 'uid', new PersonalEventQuery(
			new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z'),
		));
	}
}
