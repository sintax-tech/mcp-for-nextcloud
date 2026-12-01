<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};

/** One focal entry point for phase one on NC34/35; each case owns its accounts and has independent CalDAV observations. */
#[Group('calendar')]
final class RecurringCalendarTest extends IntegrationTestCase {
	/** Disposable scene assigned before setup can fail. */
	private ?RecurringCalendarScene $scene = null;
	/** Native invitation setting is restored even when a scheduling assertion fails. */
	private ?RecurringCalendarScheduling $scheduling = null;

	/** @return void Creates the fixture shared only by the current case, never by another test or data set. */
	protected function setUp(): void {
		parent::setUp();
		$this->scene = new RecurringCalendarScene();
		$this->scene->open();
	}

	/** @return void Restores the native configuration and removes only this case's accounts and collections. */
	protected function tearDown(): void {
		try { $this->scheduling?->restore(); }
		finally {
			try { $this->scene?->close(); } finally { parent::tearDown(); }
		}
	}

	/**
	 * @param array<string, mixed> $dates Public timing and recurrence arguments.
	 * @param list<string> $expected Hand-checked effective starts.
	 * @param string $start Inclusive expansion window.
	 * @param string $end Exclusive expansion window.
	 * @return void Creates, independently expands and changes the duration of each supported pattern.
	 */
	#[DataProviderExternal(RecurringCalendarPatterns::class, 'patterns')]
	public function testCreateAndDurationEditThroughRealCalDav(array $dates, array $expected, string $start, string $end): void {
		(new RecurringCalendarPatterns($this->scene))->testCreateAndDurationEditThroughRealCalDav($dates, $expected, $start, $end);
	}

	/** @return void Lists a bounded sample and declares it partial, with no persisted resource. */
	public function testEndlessSeriesPlanIsBoundedAndHasNoWrite(): void {
		(new RecurringCalendarPatterns($this->scene))->testEndlessSeriesPlanIsBoundedAndHasNoWrite();
	}

	/** @return void Preserves the published 366-day public window. */
	public function testPublishedWindowAndOccurrenceLimitsAreHonest(): void {
		(new RecurringCalendarLimits($this->scene))->testPublishedWindowAndOccurrenceLimitsAreHonest();
	}

	/** @return void Proves the 500-entry boundary by listing an imported HOURLY series through MCP. */
	public function testImportedHourlySeriesReachesThePublicOccurrenceLimit(): void {
		(new RecurringCalendarLimits($this->scene))->testImportedHourlySeriesReachesThePublicOccurrenceLimit();
	}

	/** @return void Proves the iteration ceiling through MCP on an imported MINUTELY series. */
	public function testImportedMinutelySeriesReachesThePublicExpansionLimit(): void {
		(new RecurringCalendarLimits($this->scene))->testImportedMinutelySeriesReachesThePublicExpansionLimit();
	}

	/** @return void Native storage capacity is checked before promising the write, with no artificial cross-version COUNT reduction. */
	public function testFiniteSeriesCapacityIsAdmittedBeforeTheWrite(): void {
		(new RecurringCalendarCapacity($this->scene))->testFiniteSeriesCapacityIsAdmittedBeforeTheWrite();
	}

	/** @param string $data Proposed native object. @param bool $nc34 Acceptance in NC34. @param bool $nc35 Acceptance in NC35. @return void Characterizes the actual running pin without SQL or backend writes. */
	#[DataProviderExternal(RecurringCalendarCapacity::class, 'boundaries')]
	public function testNativeIndexBoundary(string $data, bool $nc34, bool $nc35): void {
		(new RecurringCalendarCapacity($this->scene))->testNativeIndexBoundary($data, $nc34, $nc35);
	}

	/** @param int $count Native boundary. @param bool $imip Email setting. @param bool $notify Scheduling opt-in. @return void Native index and significant invitation limits are separately enforced before effects. */
	#[DataProviderExternal(RecurringCalendarCapacity::class, 'switches')]
	public function testInvitationCapacity(int $count, bool $imip, bool $notify): void {
		$this->scheduling = new RecurringCalendarScheduling($this->scene);
		$this->scheduling->invitationSetting($imip);
		(new RecurringCalendarCapacity($this->scene))->testInvitationCapacity($count, $imip, $notify);
	}

	/** @param bool $allDay DATE or TZID DATE-TIME. @return void Preserves the raw external override and clears EXDATE explicitly. */
	#[DataProviderExternal(RecurringCalendarImports::class, 'types')]
	public function testOverrideBeforeMasterStaysByteForByte(bool $allDay): void {
		(new RecurringCalendarImports($this->scene))->testOverrideBeforeMasterStaysByteForByte($allDay);
	}

	/**
	 * @param string $zone External Windows or IANA TZID.
	 * @param bool $utc Whether the update also explicitly switches to UTC.
	 * @return void Uses the current local or UTC anchor to derive a new annual recurrence.
	 */
	#[DataProviderExternal(RecurringCalendarImports::class, 'zones')]
	public function testImportedZoneAndExplicitUtcHaveDifferentAnchorDays(string $zone, bool $utc): void {
		(new RecurringCalendarImports($this->scene))->testImportedZoneAndExplicitUtcHaveDifferentAnchorDays($zone, $utc);
	}

	/** @return void An end-only edit keeps a native imported rule and its surprising effective starts. */
	public function testDurationKeepsTheNativeImportedImplicitYearlyRule(): void {
		(new RecurringCalendarImports($this->scene))->testDurationKeepsTheNativeImportedImplicitYearlyRule();
	}

	/** @param bool $allDay DATE or TZID DATE-TIME. @return void Replaces RDATE and distinguishes omitted exclusions from []. */
	#[DataProviderExternal(RecurringCalendarImports::class, 'types')]
	public function testImportedExtraDatesCanBeReplacedAndExclusionsCleared(bool $allDay): void {
		(new RecurringCalendarImports($this->scene))->testImportedExtraDatesCanBeReplacedAndExclusionsCleared($allDay);
	}

	/** @return void Mixed imported recurrence retains the native RDATE precedence through listing and a duration-only update. */
	public function testImportedRuleAndDatesFollowNativePrecedenceWithoutRewriting(): void {
		(new RecurringCalendarImports($this->scene))->testImportedRuleAndDatesFollowNativePrecedenceWithoutRewriting();
	}

	/** @return void Missing/revoked recurrence permission refuses both phases while published text editing stays available. */
	public function testGrantLossBetweenPlanAndEffectHasNoWrite(): void {
		(new RecurringCalendarAdmission($this->scene))->testGrantLossBetweenPlanAndEffectHasNoWrite();
	}

	/** @return void A competing native PUT wins over an old preview ETag and rejects a stale native If-Match. */
	public function testConcurrentExternalPutIsNeverOverwritten(): void {
		(new RecurringCalendarAdmission($this->scene))->testConcurrentExternalPutIsNeverOverwritten();
	}

	/** @return void Acknowledges a real share, then refuses a confirmed write after its native ACL is withdrawn. */
	public function testSharedAcknowledgmentAndNativeAclRevocation(): void {
		(new RecurringCalendarAdmission($this->scene))->testSharedAcknowledgmentAndNativeAclRevocation();
	}

	/** @param array<string, mixed> $recurrence Invalid input. @param string $reason Fixed English reason. @return void Refuses both phases. */
	#[DataProviderExternal(RecurringCalendarAdmission::class, 'invalidRules')]
	public function testInvalidRuleNeverWrites(array $recurrence, string $reason): void {
		(new RecurringCalendarAdmission($this->scene))->testInvalidRuleNeverWrites($recurrence, $reason);
	}

	/**
	 * @param bool $imip Native email invitation setting.
	 * @param bool $notify Caller scheduling opt-in.
	 * @return void Native local REQUESTs, suppression, recipient copies and receipt statuses are independently observed.
	 */
	#[DataProviderExternal(RecurringCalendarScheduling::class, 'switches')]
	public function testSeriesCreateAndUpdateUseNativeScheduling(bool $imip, bool $notify): void {
		$this->scheduling = new RecurringCalendarScheduling($this->scene);
		$this->scheduling->testSeriesCreateAndUpdateUseNativeScheduling($imip, $notify);
	}
}
