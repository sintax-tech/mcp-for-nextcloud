<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Calendar\Presentation\AvailabilityView;
use PHPUnit\Framework\TestCase;

/** View output reuses privacy-filtered verdicts and moves through the requested calendar timezone. */
final class AvailabilityViewTest extends TestCase {
	/** @return void preserve the legacy text envelope and omit participant data from the view */
	public function testProjectionPreservesTextAndUsesUtcWithoutDisclosingAccounts(): void {
		$zone = new DateTimeZone('Asia/Kolkata');
		$start = new DateTimeImmutable('tomorrow 00:15', $zone);
		$end = $start->modify('+30 minutes');
		$rows = [['participant' => 'teammate', 'status' => 'busy'], ['participant' => 'external@example.invalid', 'status' => 'unknown']];
		$text = ['start' => $start->format(DATE_ATOM), 'end' => $end->format(DATE_ATOM), 'timezone' => $zone->getName(),
			'participants' => $rows, 'complete' => false];
		$slot = AvailabilityView::slot($start->setTimezone(new DateTimeZone('UTC')), $end, $rows, $zone);
		$result = AvailabilityView::result($text, $start, $end, $zone, [$slot], false);
		self::assertSame(ToolResult::json($text)['content'], $result['content']);
		$view = $result['structuredContent']['calendarAvailability'];
		self::assertSame('check', $view['mode']);
		self::assertSame('Asia/Kolkata', $view['timezone']);
		self::assertSame('18:45:00Z', substr($view['start'], 11));
		self::assertSame([['start' => $view['start'], 'end' => $view['end'],
			'localStart' => $start->format(DATE_ATOM), 'localEnd' => $end->format(DATE_ATOM), 'status' => 'busy']], $view['slots']);
		self::assertFalse($view['actorIncluded']);
		self::assertStringNotContainsString('teammate', json_encode($view, JSON_THROW_ON_ERROR));
		self::assertStringNotContainsString('external@', json_encode($view, JSON_THROW_ON_ERROR));
		self::assertSame('unknown', AvailabilityView::slot($start, $end, [$rows[1]], $zone)['status']);
		self::assertSame('free', AvailabilityView::slot($start, $end, [['participant' => 'teammate', 'status' => 'free']], $zone)['status']);
	}

	/** @return void across a spring transition, day navigation preserves wall start and the exact check duration */
	public function testDayNavigationAcrossDaylightSaving(): void {
		$zone = new DateTimeZone('Europe/Berlin');
		$start = $this->spring($zone)->modify('-1 day')->setTime(9, 15);
		$end = $start->modify('+45 minutes');
		$view = AvailabilityView::result([], $start, $end, $zone, [], true)['structuredContent']['calendarAvailability'];
		$next = $view['navigation']['next'];
		$from = new DateTimeImmutable($next['start']);
		$to = new DateTimeImmutable($next['end']);
		self::assertSame(1, $view['navigation']['days']);
		self::assertSame('09:15', $from->setTimezone($zone)->format('H:i'));
		self::assertSame($start->modify('+1 day')->format('Y-m-d'), $from->setTimezone($zone)->format('Y-m-d'));
		self::assertSame(23 * 3600, $from->getTimestamp() - $start->getTimestamp());
		self::assertSame(45 * 60, $to->getTimestamp() - $from->getTimestamp());
	}

	/** @return void a seven-day search moves seven local dates and remains a valid search horizon */
	public function testWeekNavigationKeepsTheSearchWithinSevenLocalDays(): void {
		$zone = new DateTimeZone('Europe/Berlin');
		$start = $this->spring($zone)->modify('-8 days')->setTime(0, 0);
		$end = $start->modify('+7 days');
		$view = AvailabilityView::result([], $start, $end, $zone, [], true, true, 32)['structuredContent']['calendarAvailability'];
		$next = $view['navigation']['next'];
		$from = (new DateTimeImmutable($next['start']))->setTimezone($zone);
		$to = new DateTimeImmutable($next['end']);
		self::assertSame('suggest', $view['mode']);
		self::assertSame(32, $view['nextIndex']);
		self::assertSame(7, $view['navigation']['days']);
		self::assertSame($end->getTimestamp(), $from->getTimestamp());
		self::assertSame($from->modify('+7 days')->getTimestamp(), $to->getTimestamp());
		self::assertSame(167 * 3600, $to->getTimestamp() - $from->getTimestamp());
	}

	/** @return void a three-day search does not repeat dates and retains its civil length across a DST transition */
	public function testShortSearchNavigationStartsAtTheCurrentEndAndEndsAtTheCurrentStart(): void {
		$zone = new DateTimeZone('Europe/Berlin');
		$start = $this->spring($zone)->modify('-5 days')->setTime(9, 15);
		$end = $start->modify('+3 days');
		$view = AvailabilityView::result([], $start, $end, $zone, [], true, true)['structuredContent']['calendarAvailability'];
		$nav = $view['navigation'];
		self::assertNull($nav['days']);
		self::assertSame($view['end'], $nav['next']['start']);
		self::assertSame($view['start'], $nav['previous']['end']);
		self::assertSame($end->modify('+3 days')->getTimestamp(), strtotime($nav['next']['end']));
		self::assertSame($start->modify('-3 days')->getTimestamp(), strtotime($nav['previous']['start']));
		self::assertSame(71 * 3600, strtotime($nav['next']['end']) - strtotime($nav['next']['start']));
	}

	/** @return void a daytime search moves to the same local hours on adjacent dates and Today */
	public function testDaytimeSearchNavigationUsesTheDisplayTimezone(): void {
		$zone = new DateTimeZone('America/Sao_Paulo');
		$today = new DateTimeImmutable('today', $zone);
		$start = $today->modify('+4 days')->setTime(8, 0);
		$end = $start->setTime(18, 0);
		$view = AvailabilityView::result([], $start, $end, $zone, [], true, true)['structuredContent']['calendarAvailability'];
		$nav = $view['navigation'];
		self::assertSame(1, $nav['days']);
		foreach (['previous' => $start->modify('-1 day'), 'today' => $today->setTime(8, 0), 'next' => $start->modify('+1 day')] as $direction => $date) {
			self::assertSame($date->getTimestamp(), strtotime($nav[$direction]['start']));
			self::assertSame($date->setTime(18, 0)->getTimestamp(), strtotime($nav[$direction]['end']));
		}
	}

	/**
	 * @param DateTimeZone $zone European timezone with daylight-saving changes
	 * @return DateTimeImmutable next forward transition in that zone, independent of the runner timezone and year
	 */
	private function spring(DateTimeZone $zone): DateTimeImmutable {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$offset = $zone->getOffset($now);
		foreach ($zone->getTransitions($now->getTimestamp(), $now->modify('+2 years')->getTimestamp()) as $transition) {
			if ($transition['offset'] > $offset) {
				return (new DateTimeImmutable('@' . $transition['ts']))->setTimezone($zone);
			}
			$offset = $transition['offset'];
		}
		self::fail('No forward timezone transition in the next two years.');
	}
}
