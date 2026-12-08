<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** The public cancellation endpoint keeps the series, uses one conditional PUT and refuses non-confirmations, missing grants and Guests. */
final class CalendarCancellationEffectsContractTest extends TestCase {
	/** Existing Calendar store, ACL and DAV request recorder. */
	private CalendarWritesScene $scene;
	/** Real endpoint with the same mutable grants read again by the draft. */
	private EffectsGate $gate;

	/** @return void One imported finite series, no guests and no trash dependency. */
	protected function setUp(): void {
		$this->scene = new CalendarWritesScene(); $this->gate = new EffectsGate($this);
		$this->gate->data()->user[EffectsGate::USER]['core']['timezone'] = 'UTC';
		$this->scene->event(1, 'cancel-series', 'Stored series');
		$row = $this->scene->store->objects[1]['cancel-series.ics'];
		$this->scene->store->addObject(1, 'cancel-series.ics', str_replace('SEQUENCE:0', "RRULE:FREQ=DAILY;COUNT=4\r\nX-CLIENT:preserved\r\nSEQUENCE:0", $row['data']));
		$users = CalendarWritesScene::users($this);
		$this->gate->serve(fn (): array => [CalendarEffectsWiring::module($this, $this->scene->store, $this->scene->dav,
			$this->gate->config(), $users, $this->gate->policy())]);
	}

	/** @return void The ordinary flow invariants and the concrete cancellation effect are both asserted independently of the transcript. */
	public function testCancellingOneOccurrence(): void {
		$before = $this->scene->store->objects[1]['cancel-series.ics'];
		$flow = (new CriticalFlow('cancel-occurrence', 'calendar_cancel_occurrence', 'calendar', 'delete', function (): array {
			// After the effect, every refusal still targets another live instance and would otherwise write.
			$written = str_contains($this->scene->store->objects[1]['cancel-series.ics']['data'], 'EXDATE:20261002T120000Z');
			return ['calendar' => CalendarWritesScene::PERSONAL, 'uid' => 'cancel-series',
				'recurrenceId' => $written ? '2026-10-03T12:00:00Z' : '2026-10-02T12:00:00Z'];
		}, fn (): array => $this->scene->state()))
			->confirmingWith(static fn (mixed $plan, array $arguments): array => $arguments + ['confirm' => true, 'etag' => $plan->result->structuredContent->etag])
			->withoutPlanChanged('Calendar uses the ETag from the preview and If-Match at confirmation instead of a stored plan fingerprint.')
			->withoutVisibility(CalendarWritesScene::NO_VISIBILITY);
		(new FlowRunner($this, $this->gate, 'calendar'))->run($flow);
		$state = $this->scene->state(); $row = $this->scene->store->objects[1]['cancel-series.ics'];
		self::assertSame(1, $this->scene->calendarOf('cancel-series'));
		self::assertSame([], $state['trash']);
		self::assertCount(1, $state['dav']);
		self::assertSame('update', $state['dav'][0]['operation']);
		self::assertSame($before['etag'], $state['dav'][0]['etag']);
		self::assertSame(false, $state['dav'][0]['scheduling']);
		$calendar = Reader::read($row['data']);
		self::assertSame('20261002T120000Z', (string)$calendar->VEVENT->EXDATE);
		self::assertSame('FREQ=DAILY;COUNT=4', (string)$calendar->VEVENT->RRULE);
		self::assertSame('preserved', (string)$calendar->VEVENT->{'X-CLIENT'});
		self::assertSame([], $this->scene->scheduled);
	}
}
