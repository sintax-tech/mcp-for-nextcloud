<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Modules\Calendar\Approval\SharedGuard;
use OCA\Mcp\Modules\Calendar\Composing\{AttendeeResolver, DateInput, EventBuilder, NominalSet, SplitIdentities};
use OCA\Mcp\Modules\Calendar\Editing\{SeriesSplitChange, SeriesSplitDraft, SeriesSplitPolicy, SplitIndexCoverage};
use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventRepository, PolicySplitExclusionGate, SplitExclusionGate};
use OCA\Mcp\Modules\Calendar\Presentation\{CalendarMessages, SeriesSplitMessages};
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationForecast;
use OCA\Mcp\Modules\Calendar\Writing\{IndexedRange, RecurrenceCapacity};
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;
use OCA\Mcp\Tests\Unit\Tools\Calendar\ScopeStub;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;

/** The split plan over the existing ACL, store, fake DAV and approval: two series, two forecasts, zero effects. */
final class SeriesSplitDraftTest extends CalendarTestCase {
	/** Grants of the split; each refusal test removes one. */
	private array $splitGrants = ['edit', 'create', 'recurrence', 'series.split'];
	/** Whether the grant policy is unreadable. */
	private bool $policyUnreadable = false;
	/** @var list<array{string, ?string}> Forecast requests: proposed and stored bytes. */
	private array $forecasts = [];
	/** @var list<array{string, ?string, list<string>, bool}> Native admission requests. */
	private array $admissions = [];
	/** Whether the exclusion gate protects an occurrence. */
	private bool $protected = false;
	/** @var list<array{string, string, string}> Actor, owner and UID the gate was asked about. */
	private array $gateCalls = [];
	/** @var list<string> Documents whose native index range was read. */
	private array $indexed = [];
	/** Whether the native index range leaves occurrences out. */
	private bool $narrowIndex = false;
	/** The draft under test. */
	private SeriesSplitDraft $splits;
	/** The same draft over the gate bound in production, reading the active item protections. */
	private SeriesSplitDraft $guarded;

	/** @return void The weekly fixture in alice's personal calendar and a production draft over explicit doubles. */
	protected function setUp(): void {
		parent::setUp();
		Translator::reset();
		$this->store->addObject(1, 'split.ics', SeriesSplitCalendars::weekly());
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturnCallback(fn (string $uid, string $module, string $operation): bool => $this->policyUnreadable
			? throw new PolicyUnavailable('unreadable') : $module === 'calendar' && in_array($operation, $this->splitGrants, true));
		$people = new AttendeeResolver($this->users());
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new \DateTimeImmutable(self::NOW));
		$capacity = $this->createMock(RecurrenceCapacity::class);
		$capacity->method('assertWritable')->willReturnCallback(function (string $actor, string $data, ?string $before, array $principals, bool $notify): void {
			$this->admissions[] = [$data, $before, $principals, $notify];
		});
		$test = $this;
		$forecast = new class($test) implements InvitationForecast {
			/** @param SeriesSplitDraftTest $test Recorder. */
			public function __construct(private SeriesSplitDraftTest $test) {}
			/** {@inheritDoc} */
			public function messages(string $actor, array $principals, string $after, ?string $before): array {
				return $this->test->forecast($after, $before);
			}
		};
		$gate = new class($test) implements SplitExclusionGate {
			/** @param SeriesSplitDraftTest $test Recorder. */
			public function __construct(private SeriesSplitDraftTest $test) {}
			/** {@inheritDoc} */
			public function assertSplitAllowed(EventRuleSnapshot $policy, string $actorId, string $ownerId, string $uid): void {
				$this->test->gate($actorId, $ownerId, $uid);
			}
		};
		$range = new class($test) implements IndexedRange {
			/** @param SeriesSplitDraftTest $test Recorder. */
			public function __construct(private SeriesSplitDraftTest $test) {}
			/** {@inheritDoc} */
			public function range(string $calendarData): array { return $this->test->index($calendarData); }
		};
		$build = function (SplitExclusionGate $exclusions) use ($grants, $people, $capacity, $range, $forecast, $time): SeriesSplitDraft {
			$access = ScopeStub::access($this->store, $this->scope); $shared = new SharedGuard($this->users());
			$events = new EventRepository($this->store, new Classification(), EventRuleDoubles::fromRaw($this, fn (): ?string => $this->eventPolicyRaw));
			return new SeriesSplitDraft($access, $shared, $events, new SeriesSplitPolicy($grants, $people), $exclusions, SeriesPartitionTest::partition(),
				new SeriesSplitChange(RecurrenceDoubles::seriesEdit($grants), new EventBuilder(), new DateInput(), $people, \OCA\Mcp\Tests\Unit\Modules\Calendar\RecurrenceDoubles::guests($this, $people)),
				new SplitIdentities(new NominalSet()), $capacity, new SplitIndexCoverage($range), $forecast, $time,
				SeriesSplitDoubles::writer($this, $access, $shared, $this->dav, $this->store, $events, $people, $grants, $capacity, $exclusions));
		};
		$this->splits = $build($gate);
		$this->guarded = $build(new PolicySplitExclusionGate());
	}

	/** @param string $after Proposed bytes. @param string|null $before Stored bytes. @return list<array<string, mixed>> One recognizable message per side. */
	public function forecast(string $after, ?string $before): array {
		$this->forecasts[] = [$after, $before];
		$uid = (string)SeriesSplitCalendars::master(SeriesSplitCalendars::read($after))->UID;
		return [['uid' => $uid, 'method' => 'REQUEST', 'sender' => 'mailto:alice@example.invalid', 'recipient' => 'mailto:bob@example.invalid', 'instances' => ['series'], 'significantChange' => true]];
	}

	/** @param string $data Proposed bytes. @return array{first:int, last:int} The whole native range, or a range that misses everything when narrowed. */
	public function index(string $data): array {
		$this->indexed[] = $data;
		return $this->narrowIndex ? ['first' => PHP_INT_MAX, 'last' => 0] : ['first' => 0, 'last' => PHP_INT_MAX];
	}

	/** @param string $actor Actor. @param string $owner Owner. @param string $uid Original UID. @return void Records the question and protects when asked. */
	public function gate(string $actor, string $owner, string $uid): void {
		$this->gateCalls[] = [$actor, $owner, $uid];
		if ($this->protected) { throw CalendarException::notFound(); }
	}

	/** @param array<string, mixed> $changes Extra fields. @return array<string, mixed> Split request of the fixture at the cut. */
	private function arguments(array $changes = []): array {
		return $changes + ['calendar' => self::PERSONAL, 'uid' => 'split', 'splitFrom' => SeriesSplitCalendars::CUT];
	}

	/** @param array<string, mixed> $changes Extra fields. @return array<string, mixed> The plan the approval shows. */
	private function plan(array $changes = []): array {
		return $this->approval->preview('calendar_update_event', $this->splits, $this->arguments($changes), 'alice');
	}

	/** @return void Two series, both repetitions, the migrated counts and two forecasts, with nothing written or delivered. */
	public function testPlanShowsTwoSeriesAndTwoForecastsWithoutEffects(): void {
		$plan = $this->plan();
		$split = $plan['split'];
		self::assertSame(SeriesSplitCalendars::CUT, $split['from']);
		self::assertSame('split', $split['oldSeries']['uid']);
		self::assertSame('split.ics', $split['oldSeries']['uri']);
		self::assertSame($plan['etag'], $split['oldSeries']['etag']);
		self::assertSame('FREQ=WEEKLY;COUNT=6', $split['oldSeries']['repetitionBefore']);
		self::assertStringContainsString('UNTIL=20260330T065959Z', $split['oldSeries']['repetitionAfter']);
		self::assertStringNotContainsString('COUNT', $split['oldSeries']['repetitionAfter']);
		self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $split['newSeries']['uid']);
		self::assertSame($split['newSeries']['uid'] . '.ics', $split['newSeries']['uri']);
		self::assertFalse($split['newSeries']['uidReserved']);
		self::assertSame('Weekly', $split['newSeries']['summary']);
		self::assertStringContainsString('COUNT=4', $split['newSeries']['repetition']);
		self::assertSame(['exceptions' => 1, 'additionalDates' => 0, 'exceptDates' => 1, 'requestedDates' => 0, 'requestedExceptDates' => 0], $split['migrated']);
		self::assertSame($split['newSeries']['uid'], $split['invitations']['newSeries'][0]['uid']);
		self::assertSame('split', $split['invitations']['oldSeries'][0]['uid']);
		self::assertFalse($split['invitations']['delivered']);
		self::assertSame(SeriesSplitMessages::forecastSuppressed(), $split['invitations']['note']);
		self::assertSame(SeriesSplitMessages::twoWrites(), $split['writes']);
		self::assertFalse($plan['scheduling']['participantsNotified']);
		self::assertCount(2, $this->forecasts);
		self::assertNull($this->forecasts[0][1], 'The new series is forecast against its absence');
		self::assertStringContainsString('UID:' . $split['newSeries']['uid'], $this->forecasts[0][0]);
		self::assertSame(self::stored(), $this->forecasts[1][1], 'The truncated old series is forecast against the stored one');
		self::assertStringContainsString('UNTIL=20260330T065959Z', $this->forecasts[1][0]);
		self::assertCount(2, $this->admissions);
		self::assertNull($this->admissions[0][1]);
		self::assertSame(self::stored(), $this->admissions[1][1]);
		self::assertContains('principals/users/alice', $this->admissions[0][2]);
		$this->assertNoWrites();
		self::assertSame(SeriesSplitCalendars::weekly(), $this->store->objects[1]['split.ics']['data']);
	}

	/** @return iterable<string, array{bool, string, bool, string}> Call, server email setting, and what the plan must say. */
	public static function schedulingConfigurations(): iterable {
		yield 'not requested' => [false, 'yes', true, 'suppressed'];
		yield 'requested with email' => [true, 'yes', true, 'scheduled'];
		yield 'requested without email' => [true, 'no', false, 'local'];
	}

	/** @param bool $requested send_invitations. @param string $server dav sendInvitations. @param bool $imip Expected email flag. @param string $note Expected note. @return void The plan says whether the split schedules, and that without email only guests on this server may get them. */
	#[DataProvider('schedulingConfigurations')]
	public function testInvitationNoteFollowsTheRequestAndTheServer(bool $requested, string $server, bool $imip, string $note): void {
		$this->sendInvitations = $server;
		$invitations = $this->plan(['send_invitations' => $requested])['split']['invitations'];
		self::assertSame($requested, $invitations['requested']);
		self::assertSame($imip, $invitations['imipEnabled']);
		self::assertSame(match ($note) {
			'suppressed' => SeriesSplitMessages::forecastSuppressed(),
			'scheduled' => SeriesSplitMessages::forecastNote(),
			default => SeriesSplitMessages::forecastLocal(),
		}, $invitations['note']);
	}

	/** @return void The confirmed call prepares both forecasts again and delegates exactly one creation and one conditional truncation. */
	public function testConfirmedSplitWritesOnlyItsNewPreparation(): void {
		$result = self::json($this->approval->execute($this->splits, $this->arguments(['confirm' => true]), 'alice'));
		self::assertSame('applied', $result['splitReceipt']['status']);
		self::assertSame(['put', 'update'], array_column($this->dav->calls, 0));
		self::assertCount(2, $this->forecasts, 'The confirmed call revalidates both forecasts without forecasting a third time');
		self::assertCount(3, $this->admissions, 'Native capacity runs for both prepared documents and again for the old effect');
	}

	/** @return iterable<string, array{string}> Every cumulative grant of the split. */
	public static function grants(): iterable {
		foreach (['edit', 'create', 'recurrence', 'series.split'] as $operation) { yield $operation => [$operation]; }
	}

	/** @param string $operation Revoked grant. @return void Refused before reading the series, with no projection. */
	#[DataProvider('grants')]
	public function testEachGrantIsRequired(string $operation): void {
		$this->splitGrants = array_values(array_diff($this->splitGrants, [$operation]));
		try {
			$this->plan();
			self::fail('A missing grant must refuse the split');
		} catch (CalendarException $error) {
			self::assertSame(ArgumentGrants::message('splitFrom', 'calendar.' . $operation), $error->getMessage());
		}
		self::assertSame([[], [], []], [$this->gateCalls, $this->forecasts, $this->admissions]);
	}

	/** @return void An unreadable policy is never read as permission. */
	public function testUnreadablePolicyFailsClosed(): void {
		$this->policyUnreadable = true;
		$this->expectException(PolicyUnavailable::class);
		$this->plan();
	}

	/** @return iterable<string, array{array<string, mixed>}> Selectors of other branches. */
	public static function exclusive(): iterable {
		yield 'occurrence selector' => [['recurrenceId' => SeriesSplitCalendars::CUT]];
		yield 'own answer' => [['participationStatus' => 'ACCEPTED']];
	}

	/** @param array<string, mixed> $other Conflicting selector. @return void splitFrom is exclusive with the RC-4 selectors. */
	#[DataProvider('exclusive')]
	public function testSplitIsExclusiveWithOccurrenceSelectors(array $other): void {
		try {
			$this->plan($other);
			self::fail('Selectors of different branches cannot be combined');
		} catch (CalendarArgumentException $error) {
			self::assertSame(SeriesSplitMessages::exclusive(), $error->getMessage());
		}
		self::assertSame([], $this->gateCalls);
	}

	/** @return void Calendar ownership does not make a guest the organizer of somebody else's series. */
	public function testGuestCannotSplitAnOrganizersSeries(): void {
		$this->store->addObject(1, 'split.ics', str_replace('SUMMARY:Weekly', "ORGANIZER:mailto:bob@example.invalid\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice@example.invalid\r\nSUMMARY:Weekly", SeriesSplitCalendars::weekly()));
		try {
			$this->plan();
			self::fail('Only the organizer splits an invited series');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notOrganizer(), $error->getMessage());
		}
		self::assertSame([['alice', 'alice', 'split']], $this->gateCalls, 'Hiding is decided before the stored series is examined');
		self::assertSame([], $this->forecasts);
	}

	/** @return void The organizer of an invited series may split it. */
	public function testOrganizerSplitsAnInvitedSeries(): void {
		$this->store->addObject(1, 'split.ics', str_replace('SUMMARY:Weekly', "ORGANIZER:mailto:alice@example.invalid\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.invalid\r\nSUMMARY:Weekly", SeriesSplitCalendars::weekly()));
		$plan = $this->plan(['send_invitations' => true]);
		self::assertSame(1, $plan['split']['migrated']['exceptions']);
		self::assertTrue($this->admissions[0][3]);
		self::assertStringContainsString('RSVP=TRUE', $this->forecasts[0][0], 'The new series invites its attendees again');
	}

	/** @return void A split that adds the first guests adopts the organizer on the new series only. */
	public function testFirstGuestsOnSplitUseTheActorAsOrganizer(): void {
		$source = str_replace('SUMMARY:', "ORGANIZER:mailto:bob@example.invalid\r\nSUMMARY:", SeriesSplitCalendars::weekly());
		$this->store->addObject(1, 'split.ics', $source);
		$this->plan(['attendees' => ['carla'], 'send_invitations' => true]);
		$new = \Sabre\VObject\Reader::read($this->forecasts[0][0]);
		foreach ($new->select('VEVENT') as $event) {
			self::assertSame('mailto:alice@example.invalid', (string)$event->ORGANIZER);
		}
		self::assertSame('mailto:carla@example.invalid', (string)$new->VEVENT->ATTENDEE);
		self::assertSame($source, $this->store->objects[1]['split.ics']['data']);
	}

	/** @return void The gate is asked once about the original series of the requested UID and its native owner. */
	public function testExclusionGateGetsTheOriginalSeries(): void {
		$this->plan();
		self::assertSame([['alice', 'alice', 'split']], $this->gateCalls);
	}

	/** @return void A protected occurrence blocks before the new UID, counts or forecasts exist. */
	public function testProtectedOccurrenceBlocksBeforeProjection(): void {
		$this->protected = true;
		try {
			$this->plan();
			self::fail('A protected occurrence must block the split');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notFound(), $error->getMessage());
		}
		self::assertSame([[], []], [$this->forecasts, $this->admissions]);
	}

	/** @param string $uid Series. @param string|null $occurrence Protected original instant, or null for the whole series. @return void The production policy holds one rule. */
	private function protect(string $uid, ?string $occurrence = null): void {
		$base = EventExclusionIdentity::personal('alice', $uid);
		$identity = $occurrence === null ? $base : new OccurrenceExclusionIdentity($base, OccurrenceRecurrenceId::instant(new \DateTimeImmutable($occurrence)));
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
	}

	/** @return void A protected exception before the cut refuses too, before its exclusive guest or identity reaches any projection. */
	public function testProtectedOccurrenceBeforeTheCutRefusesWithoutDisclosure(): void {
		$this->store->addObject(1, 'split.ics', str_replace("SUMMARY:Moved across the cut", "ATTENDEE;CN=Carol Secret:mailto:carol@example.invalid\r\nSUMMARY:Moved across the cut", SeriesSplitCalendars::weekly()));
		$this->protect('split', '2026-03-23T08:00:00Z');
		try {
			$this->approval->preview('calendar_update_event', $this->guarded, $this->arguments(), 'alice');
			self::fail('A series with a protected occurrence is never split');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notFound(), $error->getMessage());
			self::assertStringNotContainsString('carol', strtolower($error->getMessage()));
		}
		self::assertSame([[], [], []], [$this->forecasts, $this->admissions, $this->indexed]);
		$this->assertNoWrites();
	}

	/** @return void A floating series is refused by the presence of a protection alone, never by comparing local times across zones. */
	public function testFloatingSeriesWithAProtectedOccurrenceIsRefused(): void {
		$this->store->addObject(1, 'floating.ics', self::ics("UID:floating\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000\nDTEND:20260316T100000\nRRULE:FREQ=WEEKLY;COUNT=6\nSUMMARY:Floating"));
		$this->protect('floating', '2026-04-13T07:00:00Z');
		try {
			$this->approval->preview('calendar_update_event', $this->guarded, ['calendar' => self::PERSONAL, 'uid' => 'floating', 'splitFrom' => '2026-04-13T09:00:00Z'], 'alice');
			self::fail('A series with a protected occurrence is never split');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notFound(), $error->getMessage());
		}
		self::assertSame([[], [], []], [$this->forecasts, $this->admissions, $this->indexed]);
	}

	/** @return void A protected occurrence the new series would take over refuses generically, before any projection. */
	public function testProtectedOccurrenceAfterTheCutRefusesTheSplit(): void {
		$this->protect('split', '2026-04-13T07:00:00Z');
		try {
			$this->approval->preview('calendar_update_event', $this->guarded, $this->arguments(), 'alice');
			self::fail('A protected occurrence cannot escape into a new series');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notFound(), $error->getMessage());
		}
		self::assertSame([[], [], []], [$this->forecasts, $this->admissions, $this->indexed]);
		$this->assertNoWrites();
	}

	/** @return iterable<string, array{array<string, mixed>}> Requests whose specific refusal would reveal the stored series. */
	public static function oracles(): iterable {
		yield 'missing series' => [['uid' => 'absent']];
		yield 'existing series' => [[]];
		yield 'stale ETag' => [['etag' => '"stale"']];
		yield 'selector of the other value type' => [['splitFrom' => '2026-03-30']];
		yield 'instant between occurrences' => [['splitFrom' => '2026-03-31T07:00:00Z']];
	}

	/** @param array<string, mixed> $changes Request fields. @return void For a protected series, every admitted caller gets the same not-found refusal before the object is read. */
	#[DataProvider('oracles')]
	public function testProtectedSeriesRefusesBeforeTheSeriesIsRead(array $changes): void {
		$this->protect((string)($changes['uid'] ?? 'split'));
		try {
			$this->approval->preview('calendar_update_event', $this->guarded, $changes + $this->arguments(), 'alice');
			self::fail('A protected series is never split');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::notFound(), $error->getMessage());
		}
		self::assertSame([[], [], []], [$this->forecasts, $this->admissions, $this->indexed]);
		$this->assertNoWrites();
	}

	/** @return void Moving the new series loses one override and one exclusion: refused with that count, before any write. */
	public function testChangedPatternIsRefusedWithTheAffectedCount(): void {
		try {
			$this->plan(['start' => '2026-03-30T08:00:00Z', 'end' => '2026-03-30T09:00:00Z']);
			self::fail('Exceptions cannot be remapped');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::conflict(SeriesSplitMessages::affected(2)), $error->getMessage());
		}
		self::assertSame([[], []], [$this->forecasts, $this->admissions]);
		$this->assertNoWrites();
	}

	/** @return void Field changes apply only to the new series. */
	public function testChangesApplyOnlyToTheNewSeries(): void {
		$prepared = $this->splits->prepare($this->arguments(['summary' => 'Renamed']), 'alice');
		self::assertInstanceOf(\OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite::class, $prepared);
		self::assertSame('Renamed', (string)SeriesSplitCalendars::master($prepared->split->series)->SUMMARY);
		self::assertSame('Weekly', (string)SeriesSplitCalendars::master($prepared->after)->SUMMARY);
		self::assertSame('split', (string)SeriesSplitCalendars::master($prepared->after)->UID);
		self::assertSame(self::stored(), $prepared->before->vcalendar->serialize(), 'The before snapshot is the stored series, untouched');
	}

	/** @param array<string, mixed> $recurrence Explicit repetition of the new series. @return array<string, mixed> Plan of the imported series split on 30 March. */
	private function importedPlan(array $recurrence, string $exclusions = "EXDATE:20260406T090000Z\nEXDATE:20260413T090000Z"): array {
		$this->store->addObject(1, 'imported.ics', SeriesSplitCalendars::calendar("UID:imported\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\n"
			. "DTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=8\nRDATE;VALUE=PERIOD:20260401T090000Z/PT2H\n$exclusions\nSUMMARY:Imported"));
		return $this->approval->preview('calendar_update_event', $this->splits, ['calendar' => self::PERSONAL, 'uid' => 'imported',
			'splitFrom' => '2026-03-30T09:00:00Z', 'recurrence' => $recurrence], 'alice');
	}

	/** @return \Sabre\VObject\Component\VEvent Master of the new series the last plan forecast. */
	private function forecastNewMaster(): \Sabre\VObject\Component\VEvent {
		return SeriesSplitCalendars::master(SeriesSplitCalendars::read($this->forecasts[0][0]));
	}

	/** @return void A new COUNT keeps the imported PERIOD and each EXDATE property exactly as they were migrated. */
	public function testExplicitRepetitionKeepsMigratedDatesVerbatim(): void {
		$plan = $this->importedPlan(['frequency' => 'WEEKLY', 'count' => 4]);
		$master = $this->forecastNewMaster();
		self::assertSame(['COUNT' => '4', 'FREQ' => 'WEEKLY'], SeriesSplitCalendars::rule($master));
		self::assertSame(['VALUE=PERIOD:20260401T090000Z/PT2H'], SeriesSplitCalendars::values($master, 'RDATE'));
		self::assertCount(2, $master->select('EXDATE'), 'Each EXDATE property keeps its own grouping and parameters');
		self::assertSame([':20260406T090000Z', ':20260413T090000Z'], SeriesSplitCalendars::values($master, 'EXDATE'));
		self::assertSame(['exceptions' => 0, 'additionalDates' => 1, 'exceptDates' => 2, 'requestedDates' => 0, 'requestedExceptDates' => 0], $plan['split']['migrated']);
	}

	/** @return void Removing the migrated exclusions explicitly loses their identities: refused with that count. */
	public function testExplicitlyEmptyExclusionsAreCountedAsLost(): void {
		try {
			$this->importedPlan(['frequency' => 'WEEKLY', 'count' => 4, 'exceptDates' => []]);
			self::fail('Migrated exclusions cannot disappear');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::conflict(SeriesSplitMessages::affected(2)), $error->getMessage());
		}
		$this->assertNoWrites();
	}

	/** @return void Explicit dates replacing the imported PERIOD lose it: refused, never written as another date. */
	public function testExplicitDatesThatDropAnImportedDateAreRefused(): void {
		try {
			$this->importedPlan(['dates' => ['2026-04-02T09:00:00Z', '2026-04-06T09:00:00Z', '2026-04-13T09:00:00Z']]);
			self::fail('An imported date cannot be dropped by a new list');
		} catch (CalendarException $error) {
			self::assertSame(CalendarMessages::conflict(SeriesSplitMessages::affected(1)), $error->getMessage());
		}
	}

	/** @return void An explicit list naming the start of a migrated PERIOD keeps that period, with its own duration; only new dates are added. */
	public function testExplicitDatesKeepAMigratedPeriodOfTheSameStart(): void {
		$plan = $this->importedPlan(['dates' => ['2026-04-01T09:00:00Z', '2026-04-06T09:00:00Z', '2026-04-13T09:00:00Z']]);
		self::assertSame([':20260406T090000Z', ':20260413T090000Z', 'VALUE=PERIOD:20260401T090000Z/PT2H'], SeriesSplitCalendars::values($this->forecastNewMaster(), 'RDATE'));
		self::assertSame([1, 2], [$plan['split']['migrated']['additionalDates'], $plan['split']['migrated']['requestedDates']]);
	}

	/** @return void An explicit exclusion equal to a migrated one keeps the migrated value with its own TZID. */
	public function testExplicitExclusionsKeepTheirOwnParameters(): void {
		$plan = $this->importedPlan(['frequency' => 'WEEKLY', 'count' => 4, 'exceptDates' => ['2026-04-06T09:00:00Z', '2026-04-13T09:00:00Z']],
			"EXDATE;TZID=Europe/Berlin:20260406T110000\nEXDATE:20260413T090000Z");
		self::assertSame([':20260413T090000Z', 'TZID=Europe/Berlin:20260406T110000'], SeriesSplitCalendars::values($this->forecastNewMaster(), 'EXDATE'));
		self::assertSame([2, 0], [$plan['split']['migrated']['exceptDates'], $plan['split']['migrated']['requestedExceptDates']]);
	}

	/** @return void Editing only the end leaves a PERIOD at the new start that no longer ends with it: refused before any forecast. */
	public function testChangedEndThatNoLongerMatchesThePeriodAtTheStartIsRefused(): void {
		$this->store->addObject(1, 'period.ics', SeriesSplitCalendars::calendar("UID:period\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\n"
			. "DTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=6\nRDATE;VALUE=PERIOD:20260330T090000Z/PT1H\nSUMMARY:Period"));
		try {
			$this->approval->preview('calendar_update_event', $this->splits, ['calendar' => self::PERSONAL, 'uid' => 'period',
				'splitFrom' => '2026-03-30T09:00:00Z', 'end' => '2026-03-30T11:00:00Z'], 'alice');
			self::fail('The period and the new start would describe two different occurrences');
		} catch (CalendarException $error) {
			self::assertStringContainsString(\OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages::unreadableRepetition(), $error->getMessage());
		}
		self::assertSame([[], [], []], [$this->forecasts, $this->admissions, $this->indexed]);
		$this->assertNoWrites();
	}

	/** @return void The counts of the plan describe the new series as it would be written, after the requested changes. */
	public function testMigratedCountsComeFromTheFinalDocument(): void {
		$plan = $this->importedPlan(['frequency' => 'WEEKLY', 'count' => 4, 'exceptDates' => ['2026-04-06T09:00:00Z', '2026-04-13T09:00:00Z', '2026-04-20T09:00:00Z']]);
		self::assertSame(['exceptions' => 0, 'additionalDates' => 1, 'exceptDates' => 2, 'requestedDates' => 0, 'requestedExceptDates' => 1], $plan['split']['migrated'], 'Migrated identities and requested additions are counted apart');
	}

	/** @return string The fixture as the native parser serializes it, as the draft sends it to the native readers. */
	private static function stored(): string {
		return SeriesSplitCalendars::read(SeriesSplitCalendars::weekly())->serialize();
	}

	/** @return void Warnings are computed on the new series, where the changes fall, not on the truncated old one. */
	public function testWarningsFollowTheNewSeries(): void {
		$this->store->addObject(1, 'simple.ics', self::ics("UID:simple\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\nDTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=4\nSUMMARY:Simple"));
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nDTSTAMP:20260301T000000Z\nSUMMARY:Dentista\nDTSTART:20260406T113000Z\nDTEND:20260406T123000Z"));
		$plan = $this->approval->preview('calendar_update_event', $this->splits, ['calendar' => self::PERSONAL, 'uid' => 'simple',
			'splitFrom' => '2026-03-30T09:00:00Z', 'start' => '2026-03-30T11:00:00Z', 'end' => '2026-03-30T12:00:00Z'], 'alice');
		$collisions = array_column(array_filter($plan['warnings'], static fn (array $warning): bool => $warning['type'] === 'collision'), 'message');
		self::assertCount(1, $collisions);
		self::assertStringContainsString('Dentista', $collisions[0]);
		self::assertSame(['exceptions' => 0, 'additionalDates' => 0, 'exceptDates' => 0, 'requestedDates' => 0, 'requestedExceptDates' => 0], $plan['split']['migrated']);
		$this->assertNoWrites();
	}

	/** @return void Both documents are checked against the native index; a range that misses occurrences refuses before any forecast. */
	public function testNativeIndexMustCoverBothSeries(): void {
		$this->plan();
		self::assertCount(2, $this->indexed);
		self::assertStringContainsString('COUNT=4', $this->indexed[0]);
		self::assertStringContainsString('UNTIL=20260330T065959Z', $this->indexed[1]);
		[$this->indexed, $this->forecasts, $this->narrowIndex] = [[], [], true];
		try {
			$this->plan();
			self::fail('A series the index cannot find must not be stored');
		} catch (CalendarException $error) {
			self::assertSame(SeriesSplitMessages::unindexable(), $error->getMessage());
		}
		self::assertSame([], $this->forecasts);
		$this->assertNoWrites();
	}

	/** @param string $extra Master lines before SUMMARY. @param string $components Further components. @return void A weekly UTC series from 16 March stored as simple.ics. */
	private function simple(string $extra = '', string $components = ''): void {
		$this->store->addObject(1, 'simple.ics', self::ics("UID:simple\nDTSTAMP:20260301T000000Z\nDTSTART:20260316T090000Z\nDTEND:20260316T100000Z\nRRULE:FREQ=WEEKLY;COUNT=6\n{$extra}SUMMARY:Simple", $components));
	}

	/** @param array<string, mixed> $changes Extra fields. @return array<string, mixed> Plan of simple.ics split on 30 March. */
	private function simplePlan(array $changes = []): array {
		return $this->approval->preview('calendar_update_event', $this->splits, $changes + ['calendar' => self::PERSONAL, 'uid' => 'simple', 'splitFrom' => '2026-03-30T09:00:00Z'], 'alice');
	}

	/** @param array<string, mixed> $plan Plan. @param string $type Warning type. @return list<string> Its messages. */
	private static function warnings(array $plan, string $type): array {
		return array_values(array_column(array_filter($plan['warnings'], static fn (array $warning): bool => $warning['type'] === $type), 'message'));
	}

	/** @return void A split without other changes still samples the new series it creates, and never collides with itself. */
	public function testPureSplitSamplesTheNewSeries(): void {
		$this->simple();
		$plan = $this->simplePlan();
		self::assertCount(1, self::warnings($plan, 'recurrence_warning_scope'));
		self::assertSame([], self::warnings($plan, 'collision'));
	}

	/** @return void A split without other changes still checks every sampled occurrence of the new series for collisions. */
	public function testPureSplitReportsACollisionOfTheNewSeries(): void {
		$this->simple();
		$this->store->addObject(1, 'dentist.ics', self::ics("UID:dentist\nDTSTAMP:20260301T000000Z\nSUMMARY:Dentista\nDTSTART:20260406T093000Z\nDTEND:20260406T103000Z"));
		$collisions = self::warnings($this->simplePlan(), 'collision');
		self::assertCount(1, $collisions);
		self::assertStringContainsString('Dentista', $collisions[0]);
	}

	/** @return void An exception that stays in the old series stays visible: moved onto the new times, it collides. */
	public function testEarlierExceptionMovedOntoTheNewSeriesCollides(): void {
		$this->simple('', "BEGIN:VEVENT\nUID:simple\nDTSTAMP:20260301T000000Z\nRECURRENCE-ID:20260323T090000Z\nDTSTART:20260330T090000Z\nDTEND:20260330T100000Z\nSUMMARY:Moved onto the new times\nEND:VEVENT");
		$plan = $this->simplePlan(['start' => '2026-03-30T09:30:00Z', 'end' => '2026-03-30T10:30:00Z']);
		$collisions = self::warnings($plan, 'collision');
		self::assertCount(1, $collisions);
		self::assertStringContainsString('Moved onto the new times', $collisions[0]);
	}

	/** @return void Each new occurrence is compared with the stored occurrence of the same original identity, so a guest is not busy with their own copy. */
	public function testAvailabilityLeavesOutTheGuestsOwnCopyByIdentity(): void {
		$this->simple("ORGANIZER:mailto:alice@example.invalid\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.invalid\n");
		$this->busyBlocks['bob@example.invalid'] = [['2026-03-30T09:00:00Z', '2026-03-30T10:00:00Z']];
		$plan = $this->simplePlan(['start' => '2026-03-30T09:30:00Z', 'end' => '2026-03-30T10:30:00Z']);
		self::assertSame([], self::warnings($plan, 'busy'));
	}

	/** @return void The reminders of the new series count only the exceptions it takes over. */
	public function testReminderPlanCountsOnlyMigratedExceptions(): void {
		self::assertSame(1, $this->plan(['alarms' => [['minutesBefore' => 30]]])['alarmChange']['overrideCount']);
	}

	/** @return void The plan text shows the split, both series, the changed fields of the new one and both forecasts, never a plain update. */
	public function testPlanTextDescribesBothSeries(): void {
		$this->store->addObject(1, 'split.ics', str_replace('SUMMARY:Weekly', "ORGANIZER:mailto:alice@example.invalid\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.invalid\r\nSUMMARY:Weekly", SeriesSplitCalendars::weekly()));
		$plan = $this->plan(['summary' => 'Renamed', 'location' => 'Room 2', 'send_invitations' => true]);
		$new = $plan['split']['newSeries'];
		self::assertSame(['Room 2', '', ['mailto:bob@example.invalid']], [$new['location'], $new['description'], $new['attendees']]);
		$text = (string)(new \OCA\Mcp\Modules\Calendar\Presentation\CalendarPlanRenderer('en'))->renderPlan('calendar_update_event', $plan);
		self::assertStringNotContainsString('Update event', $text);
		self::assertStringContainsString('Split the series', $text);
		self::assertStringContainsString('FREQ=WEEKLY;COUNT=6', $text, 'The current series shows its repetition before');
		self::assertStringContainsString('UNTIL=20260330T065959Z', $text, 'and after the cut');
		self::assertStringContainsString('COUNT=4', $text, 'The new series shows its own repetition');
		self::assertStringContainsString('Weekly → Renamed', $text);
		self::assertStringContainsString('Room 2', $text);
		self::assertStringContainsString('REQUEST bob@example.invalid', $text);
		self::assertSame(2, substr_count($text, 'REQUEST bob@example.invalid'), 'Both forecasts are listed');
		self::assertStringContainsString(SeriesSplitMessages::twoWrites(), $text);
		self::assertStringContainsString(SeriesSplitMessages::forecastNote(), $text);
	}

	/** @return void A stale ETag is refused before any projection. */
	public function testStaleEtagIsRefused(): void {
		$this->expectException(CalendarException::class);
		$this->plan(['etag' => '"stale"']);
	}
}
