<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Textual shape of the SHA-pinned native IMip source; the independent CalDAV tests prove its runtime effects. */
final class RecurrenceImipSourcesTest extends TestCase {
	/** @return iterable<string, array{string}> Both supported native server pins. */
	public static function pins(): iterable {
		yield 'NC34' => ['34'];
		yield 'NC35' => ['35'];
	}

	/**
	 * @param string $major Pinned Nextcloud major.
	 * @return void The native mail attempt overwrites local status; non-significant changes retain an existing status.
	 */
	#[DataProvider('pins')]
	public function testPinnedImipScheduleCanOverwriteTheLocalStatus(string $major): void {
		$root = __DIR__ . '/../../../fixtures/calendar-recurrence-native';
		$relative = 'apps/dav/lib/CalDAV/Schedule/IMipPlugin.php';
		$pin = json_decode((string)file_get_contents($root . '/sources.json'), true, 512, JSON_THROW_ON_ERROR)['server'][$major];
		$source = (string)file_get_contents($root . '/' . $major . '/' . $relative);
		self::assertSame($pin['files'][$relative]['sha256'], hash('sha256', $source));
		self::assertSame('https://raw.githubusercontent.com/nextcloud/server/' . $pin['tag'] . '/' . $relative, $pin['files'][$relative]['source']);
		$start = strpos($source, 'public function schedule(Message $iTipMessage)');
		self::assertIsInt($start);
		$end = strpos($source, 'private function getSenderNameFor(', $start);
		self::assertIsInt($end);
		$schedule = substr($source, $start, $end - $start);
		self::assertStringContainsString("if (!\$iTipMessage->significantChange) {\n\t\t\tif (!\$iTipMessage->scheduleStatus) {", $schedule);
		self::assertStringContainsString("\$iTipMessage->scheduleStatus = '1.1; Scheduling message is sent via iMip';", $schedule);
		self::assertSame(4, substr_count($schedule, "\$iTipMessage->scheduleStatus = '5.0; EMail delivery failed';"));
		self::assertStringContainsString('if (!empty($failed)) {', $schedule);
		self::assertStringContainsString('} catch (\\Exception $ex) {', $schedule);
		self::assertStringContainsString('if ($lastOccurrence < $currentTime) {', $schedule);
		// The inherited initialize() supplies IMip's priority; the pinned Sabre release is shared by both NC pins.
		$vendor = __DIR__ . '/../../../../vendor/sabre/dav/lib/CalDAV/Schedule/';
		self::assertStringContainsString("\$server->on('schedule', [\$this, 'schedule'], 120)", (string)file_get_contents($vendor . 'IMipPlugin.php'));
		self::assertStringContainsString("\$server->on('schedule', [\$this, 'scheduleLocalDelivery']);", (string)file_get_contents($vendor . 'Plugin.php'));
		self::assertStringContainsString('function on(string $eventName, callable $callBack, int $priority = 100)',
			(string)file_get_contents(__DIR__ . '/../../../../vendor/sabre/event/lib/EmitterTrait.php'));
	}

	/**
	 * @param string $major Pinned Nextcloud major.
	 * @return void The pinned collaborators explain which changed component reaches IMip and how past events are excluded.
	 */
	#[DataProvider('pins')]
	public function testPinnedComparisonAndLastOccurrenceGuards(string $major): void {
		$root = __DIR__ . '/../../../fixtures/calendar-recurrence-native/' . $major . '/apps/dav/lib/CalDAV/';
		$comparison = (string)file_get_contents($root . 'EventComparisonService.php');
		self::assertMatchesRegularExpression("/private const (?:array )?EVENT_DIFF = \\[\\s*'RECURRENCE-ID',\\s*'RRULE',\\s*'SEQUENCE',\\s*'LAST-MODIFIED'\\s*\\];/", $comparison);
		self::assertStringContainsString('public function findModified(VCalendar $new, ?VCalendar $old): array', $comparison);
		self::assertStringContainsString('if ($this->removeIfUnchanged($event, $newEventComponents)) {', $comparison);
		self::assertStringContainsString("IMipService::readPropertyWithDefault(\$filterEvent, \$eventDiff, '')", $comparison);
		$imip = (string)file_get_contents($root . 'Schedule/IMipService.php');
		$start = strpos($imip, 'public function getLastOccurrence(VCalendar $vObject)');
		self::assertIsInt($start);
		$lastOccurrence = substr($imip, $start);
		self::assertStringContainsString('new EventIterator($vObject, (string)$component->UID)', $lastOccurrence);
		self::assertStringContainsString('new \\DateTime(IMipPlugin::MAX_DATE)', $lastOccurrence);
		self::assertStringContainsString("if (\$it->isInfinite()) {\n\t\t\t\treturn \$maxDate->getTimestamp();", $lastOccurrence);
		self::assertStringContainsString('while ($it->valid() && $end < $maxDate) {', $lastOccurrence);
		self::assertStringContainsString('return $end->getTimestamp();', $lastOccurrence);
	}
}
