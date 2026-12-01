<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceExclusionGuard, OccurrenceRecurrenceIdReader};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A fresh UID cannot carry protected future occurrences past policy; only native proof of an untouched occurrence admits split. */
final class OccurrenceSplitExclusionGuardTest extends TestCase {
	/** @return iterable<string,array{string}> All outcomes except proven untouched refuse before the caller's effects. */
	public static function refusedProofs(): iterable {
		yield 'protected occurrence would migrate' => ['migrates'];
		yield 'future infinite rule beyond verified native window' => ['unknown'];
		yield 'native membership cannot be determined' => ['throws'];
		yield 'invalid proof shape cannot act as false' => ['invalid'];
	}

	/** @return void Proof failure exposes no RID, quantity, title or source of the exclusion and cannot reach a PUT. */
	#[DataProvider('refusedProofs')]
	public function testOnlyExplicitNativeProofOfUntouchedOccurrenceAllowsSplit(string $proof): void {
		$rid = OccurrenceRecurrenceId::date('20991231');
		$rule = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'private-uid'), $rid);
		$calls = $effects = 0;
		try {
			$this->guard()->assertSplitAllowed($this->policy([$rule]), 'alice', 'native-owner', 'private-uid', function (OccurrenceRecurrenceId $received) use ($proof, $rid, &$calls) {
				++$calls;
				self::assertSame($rid->key(), $received->key());
				return match ($proof) {
					'migrates' => true, 'unknown' => null, 'invalid' => 'false',
					default => throw new \RuntimeException('private-title-owner-RID'),
				};
			});
			++$effects;
			self::fail('No unproven protected future may migrate into a clean UID');
		} catch (CalendarException $error) {
			self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage());
			self::assertNull($error->getPrevious());
			foreach (['2099', 'private', 'alice', 'native-owner'] as $value) self::assertStringNotContainsString($value, $error->getMessage());
		}
		self::assertSame(1, $calls);
		self::assertSame(0, $effects);
	}

	/** @return void Only applicable distinct RIDs need native proof; the callback sees no policy origin or actor. */
	public function testNativeProofRunsOncePerApplicableOriginalRid(): void {
		$rid = OccurrenceRecurrenceId::date('20261201');
		$personal = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'private-uid'), $rid);
		$global = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('scheduled', 'private-uid', null), $rid);
		$otherActor = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('bob', 'private-uid'), OccurrenceRecurrenceId::date('20261202'));
		$otherOwner = new OccurrenceExclusionIdentity(EventExclusionIdentity::administrative('common', 'private-uid', 'other-owner'), OccurrenceRecurrenceId::date('20261203'));
		$seen = [];
		$this->guard()->assertSplitAllowed($this->policy([$personal, $global, $otherActor, $otherOwner]), 'alice', 'native-owner', 'private-uid', function (OccurrenceRecurrenceId $candidate) use (&$seen): ?bool {
			$seen[] = $candidate->key();
			return false;
		});
		self::assertSame([$rid->key()], $seen);
	}

	/** @return void Series-level denial blocks the operation before any native migration query or effect. */
	public function testExcludedSeriesNeverRequestsNativeMigrationProof(): void {
		$calls = 0;
		try {
			$this->guard()->assertSplitAllowed($this->policy([EventExclusionIdentity::personal('alice', 'private-uid')]), 'alice', 'owner', 'private-uid', function () use (&$calls): ?bool { ++$calls; return false; });
			self::fail('Excluded series cannot split');
		} catch (CalendarException) { self::assertSame(0, $calls); }
	}

	/** @return void No applicable protected RID means no native future enumeration or invented denial. */
	public function testEmptyPolicyDoesNotEnumerateFutureRecurrence(): void {
		$calls = 0;
		$this->guard()->assertSplitAllowed(EventRuleSnapshot::fromRaw(null), 'alice', 'owner', 'private-uid', function () use (&$calls): ?bool { ++$calls; return null; });
		self::assertSame(0, $calls);
	}

	/** @param array $identities Complete rules for the operation. @return EventRuleSnapshot Real closed document and matchers. */
	private function policy(array $identities): EventRuleSnapshot {
		$rules = [];
		foreach ($identities as $index => $identity) $rules[] = new EventExclusionRule(str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT), $identity, 1);
		return EventRuleSnapshot::fromRaw((new EventRuleDocument(EventRuleRegistry::calendar()))->encode($rules, []));
	}

	/** @return OccurrenceExclusionGuard Real deny helper; no storage, DAV, writer or native future iterator is injected. */
	private function guard(): OccurrenceExclusionGuard {
		return new OccurrenceExclusionGuard(new OccurrenceRecurrenceIdReader());
	}
}
