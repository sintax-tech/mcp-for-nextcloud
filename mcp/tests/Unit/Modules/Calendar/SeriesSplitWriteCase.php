<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Excluding\Events\EventRuleSnapshot;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Approval\{SeriesSplitContext, SharedGuard};
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Editing\{SeriesSplitPolicy, SplitIndexCoverage};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarStore, Classification, EventRepository, OccurrenceId, PolicySplitExclusionGate, SplitExclusionGate, StoredEvent};
use OCA\Mcp\Modules\Calendar\Writing\{CalendarDav, IndexedRange, RecurrenceCapacity, SeriesSplitReadback, SeriesSplitReadmission, SeriesSplitWrite};
use OCA\Mcp\Platform\Dav\{Calendar, DavResult, Session};
use OCA\Mcp\Tests\Unit\Tools\Calendar\{CalendarTestCase, ScopeStub};
use OCP\IUserSession;
use Sabre\VObject\Component\VCalendar;

/** Explicit port doubles around the real admission and readback: hooks belong only to this test, never to HTTP DI. */
abstract class SeriesSplitWriteCase extends CalendarTestCase {
	/** Effective source and immutable original snapshot. */
	protected Calendar $source;
	protected StoredEvent $original;
	/** Two documents made by the RC-6a partition. */
	protected VCalendar $truncated;
	protected SeriesSplitContext $context;
	/** Production collaborators under test. */
	protected SeriesSplitWrite $writer;
	protected SeriesSplitReadback $readback;
	protected SeriesSplitReadmission $readmission;
	/** @var list<string> Ordered effect boundaries, not a timing assertion. */
	protected array $steps = [];
	/** @var list<string> Current cumulative grants. */
	protected array $allowed = ['edit', 'create', 'recurrence', 'series.split'];
	/** Current session can disappear or change between calls. */
	protected ?string $actorSession = 'alice';
	/** Fail-closed policy and exclusion states. */
	protected bool $unreadable = false;
	protected bool $protected = false;
	/** Mutable native index range, kept separate from write-capacity admission. */
	protected bool $narrowIndex = false;
	protected int $indexReads = 0;
	/** @var list<array{actor:string, owner:string, uid:string}> Original identities admitted by the current exclusion snapshot. */
	protected array $gateCalls = [];
	/** @var list<EventRuleSnapshot> Actual complete snapshots supplied to the gate. */
	protected array $gateSnapshots = [];
	/** @var list<array{string, ?string, array, bool}> Native capacity requests, never writes. */
	protected array $capacityCalls = [];
	/** @var array<string, string> Read faults keyed by the exact object URI. */
	protected array $readFaults = [];
	/** Original-object reads, separate from the exact-URI evidence reads. */
	protected int $sourceReads = 0;
	/** Explicit deterministic interleavings, invoked once at their named boundary. */
	protected ?Closure $afterNewRead = null;
	protected ?Closure $beforeUpdate = null;
	protected ?Closure $afterCreate = null;
	/** Lost responses are raised after the delegated fake DAV already persisted its result. */
	protected bool $loseCreateResponse = false;
	protected bool $loseUpdateResponse = false;

	/** @return void Build the writer without running it, over explicit existing fake storage and native-port doubles. */
	protected function setUp(): void {
		parent::setUp(); Translator::reset();
		$this->store->addObject(1, 'split.ics', SeriesSplitCalendars::weekly());
		$this->prepareFixture();
		$reads = $this->createMock(CalendarStore::class);
		foreach (['calendarsForPrincipal', 'eventUrisInRange', 'objects', 'sharesOf'] as $method) {
			$reads->method($method)->willReturnCallback(fn (...$args) => $this->store->{$method}(...$args));
		}
		$reads->method('objectByUid')->willReturnCallback(function (...$args): ?array {
			$this->sourceReads++; return $this->store->objectByUid(...$args);
		});
		$reads->method('object')->willReturnCallback(function (int $id, string $uri): ?array {
			$this->steps[] = $uri === $this->context->uri ? 'read-new' : 'read-old';
			$row = $this->store->object($id, $uri);
			$fault = $this->readFaults[$uri] ?? '';
			if ($fault === 'throw') { throw new \RuntimeException('private diagnostic must not escape'); }
			if ($fault === 'missing') { return null; }
			if ($row !== null && $fault === 'deleted') { $row['deleted'] = true; }
			if ($row !== null && $fault === 'invalid') { $row['data'] = 'not a calendar'; }
			if ($row !== null && $fault === 'different') { $row['data'] = str_replace('SUMMARY:', 'SUMMARY:Changed ', $row['data']); }
			if ($row !== null && $fault === 'wrong-uri') { $row['uri'] = 'unrelated.ics'; }
			if ($row !== null && $fault === 'no-etag') { $row['etag'] = ''; }
			if ($uri === $this->context->uri && $this->afterNewRead !== null) {
				$hook = $this->afterNewRead; $this->afterNewRead = null; $hook();
			}
			return $row;
		});
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturnCallback(fn (string $actor, string $module, string $operation): bool => $this->unreadable
			? throw new PolicyUnavailable('private policy failure') : $actor === 'alice' && $module === 'calendar' && in_array($operation, $this->allowed, true));
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(fn () => $this->actorSession === null ? null : $this->users()->get($this->actorSession));
		$gate = $this->createMock(SplitExclusionGate::class);
		$gate->method('assertSplitAllowed')->willReturnCallback(function (EventRuleSnapshot $policy, string $actor, string $owner, string $uid): void {
			$this->steps[] = 'admit-old';
			$this->gateSnapshots[] = $policy;
			$this->gateCalls[] = ['actor' => $actor, 'owner' => $owner, 'uid' => $uid];
			if ($this->protected) { throw CalendarException::notFound(); }
			(new PolicySplitExclusionGate())->assertSplitAllowed($policy, $actor, $owner, $uid);
		});
		$capacity = $this->createMock(RecurrenceCapacity::class);
		$capacity->method('assertWritable')->willReturnCallback(function (string $actor, string $after, ?string $before, array $principals, bool $notify): void {
			$this->capacityCalls[] = [$after, $before, $principals, $notify];
		});
		$range = $this->createMock(IndexedRange::class);
		$range->method('range')->willReturnCallback(function (string $data): array {
			$this->indexReads++; return $this->narrowIndex ? ['first' => 0, 'last' => 0] : ['first' => PHP_INT_MIN, 'last' => PHP_INT_MAX];
		});
		$events = new EventRepository($reads, new Classification(), EventRuleDoubles::fromRaw($this, fn (): ?string => $this->eventPolicyRaw));
		$this->readmission = new SeriesSplitReadmission(new Session($session), ScopeStub::access($this->store, $this->scope), new SharedGuard($this->users()),
			$events, new SeriesSplitPolicy($grants, new AttendeeResolver($this->users())), $gate, $capacity, new SplitIndexCoverage($range));
		$this->readback = new SeriesSplitReadback($reads, $events, new Classification(), $this->readmission);
		$dav = $this->createMock(CalendarDav::class);
		$dav->method('put')->willReturnCallback(function (string $actor, string $calendar, string $uri, string $ics, bool $notify): DavResult {
			$this->steps[] = 'put-new';
			$result = $this->dav->put($actor, $calendar, $uri, $ics, $notify);
			if ($this->afterCreate !== null) { ($this->afterCreate)(); }
			if ($this->loseCreateResponse) { throw new \RuntimeException('lost create response'); }
			return $result;
		});
		$dav->method('update')->willReturnCallback(function (string $actor, string $calendar, string $uri, string $etag, string $ics, bool $notify): DavResult {
			$this->steps[] = 'put-old';
			if ($this->beforeUpdate !== null) { ($this->beforeUpdate)(); }
			$result = $this->dav->update($actor, $calendar, $uri, $etag, $ics, $notify);
			if ($this->loseUpdateResponse) { throw new \RuntimeException('lost update response'); }
			return $result;
		});
		foreach (['delete', 'move', 'mkcalendar', 'deleteCalendar', 'probeWrite'] as $method) { $dav->expects(self::never())->method($method); }
		$this->writer = new SeriesSplitWrite($dav, $this->readback, $this->readmission);
	}

	/** @param bool $shared Whether the original calendar is Bob's writable shared one. @return void Build two prepared documents without publishing the split argument. */
	protected function prepareFixture(bool $shared = false): void {
		$id = $shared ? 3 : 1; $path = $shared ? self::TEAM : self::PERSONAL;
		if ($shared) { $this->store->addObject(3, 'split.ics', SeriesSplitCalendars::weekly()); }
		$this->source = ScopeStub::access($this->store, $this->scope)->resolveWritable('alice', $path);
		$row = $this->store->object($id, 'split.ics');
		$this->original = new StoredEvent($row['id'], $row['uri'], $row['etag'], SeriesSplitCalendars::read($row['data']), EventRuleSnapshot::fromRaw($this->eventPolicyRaw));
		$cut = OccurrenceId::parse(SeriesSplitCalendars::CUT, $this->original->master(), $this->original->vcalendar, 'splitFrom');
		$parts = SeriesPartitionTest::partition()->split($this->original->vcalendar, $cut, 'new-split', new \DateTimeImmutable(self::NOW));
		$this->truncated = $parts->old;
		$message = static fn (string $uid): array => [['uid' => $uid, 'method' => 'REQUEST', 'sender' => 'mailto:alice@example.invalid',
			'recipient' => 'mailto:bob@example.invalid', 'instances' => ['series'], 'significantChange' => true]];
		$this->context = new SeriesSplitContext($cut, $parts->new, 'new-split', 'new-split.ics',
			['exceptions' => $parts->exceptions, 'additionalDates' => $parts->additionalDates, 'exceptDates' => $parts->exceptDates, 'requestedDates' => 0, 'requestedExceptDates' => 0],
			$message('new-split'), $message('split'), [$this->source->ownerPrincipal, self::ALICE], false, clone $parts->new);
	}

	/** @param bool $notify Whether both writes request native scheduling. @return array<string, mixed> Actual public-style result; no forecast is dispatched by the test. */
	protected function runSplit(bool $notify = false): array {
		$c = $this->context;
		$context = new SeriesSplitContext($c->cut, $c->series, $c->uid, $c->uri, $c->migrated, $c->newSeriesMessages, $c->oldSeriesMessages, $c->principals, $notify, $c->migratedSeries);
		return $this->writer->write($this->source, $this->original, $this->truncated, $context,
			['calendar' => $this->source->path, 'uid' => 'split', 'splitFrom' => SeriesSplitCalendars::CUT, 'confirm_shared' => true, 'send_invitations' => $notify], 'alice');
	}
	/** @param array<string, mixed> $result Actual split response. @return array<string, mixed> Receipt with the exact success/error envelope for its stage status. */
	protected static function splitResult(array $result): array {
		$item = $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($item);
		self::assertArrayHasKey('splitReceipt', $item);
		$status = $item['splitReceipt']['status'];
		self::assertContains($status, ['applied', 'partial', 'rejected', 'uncertain']);
		if ($status === 'applied') { self::assertArrayNotHasKey('isError', $result); }
		else { self::assertSame(true, $result['isError'] ?? null, 'Every incomplete split is a tool error, with its measured receipt'); }
		return $item;
	}

}
