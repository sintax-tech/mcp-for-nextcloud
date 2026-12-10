<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tasks;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Modules\Tasks\Composing\TaskData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VTodo;
use Throwable;

/** Pins the release's admission behavior for VALARMs that an edit preserves. */
final class PreservedTaskAlarmMatrixTest extends TestCase {
	/** @return iterable<string, array{string, string, array<string, string|null>}> Dates, raw RELATED and edit. */
	public static function scenarios(): iterable {
		$fields = [
			'DTSTART' => "DTSTART;VALUE=DATE:20261201\r\n",
			'DUE' => "DUE;VALUE=DATE:20261202\r\n",
			'DURATION' => "DURATION:P1D\r\n",
		];
		$anchors = ['', ';RELATED=START', ';RELATED=END', ';RELATED=START,END', ';RELATED=X-UNKNOWN'];
		$edits = [
			'new due' => ['due' => '2026-12-03'],
			'clear due' => ['due' => null],
			'new start' => ['start' => '2026-11-30'],
			'clear start' => ['start' => null],
			'summary only' => ['summary' => 'Edited'],
		];
		$combinations = [[], ['DTSTART'], ['DUE'], ['DURATION'], ['DTSTART', 'DUE'], ['DTSTART', 'DURATION'], ['DUE', 'DURATION'], array_keys($fields)];
		foreach ($combinations as $dates) {
			$properties = implode('', array_intersect_key($fields, array_flip($dates)));
			foreach ($anchors as $related) {
				foreach ($edits as $edit => $patch) {
					$name = (implode('+', $dates) ?: 'no dates') . ' / ' . ($related ?: 'implicit START') . ' / ' . $edit;
					if ($related === ';RELATED=END' && $dates === ['DTSTART', 'DUE'] && $edit === 'clear due') {
						$name = '4a END falls back to DTSTART after clearing DUE';
					}
					if ($related === ';RELATED=END' && $dates === ['DTSTART'] && $edit === 'new start') {
						$name = '4b END follows the edited DTSTART without DUE';
					}
					yield $name => [$properties, $related, $patch];
				}
			}
		}
	}

	/**
	 * @param string $dates Original iCalendar date properties.
	 * @param string $related Original trigger parameter.
	 * @param array<string, string|null> $patch Edited fields.
	 * @return void Admission follows the release oracle, and accepted alarms retain their bytes.
	 */
	#[DataProvider('scenarios')]
	public function testPreservedReminderCompatibility(string $dates, string $related, array $patch): void {
		$data = new TaskData();
		$now = new DateTimeImmutable('2026-12-01T10:00:00Z');
		$alarm = "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Foreign\r\nTRIGGER" . $related . ":-PT5M\r\nEND:VALARM\r\n";
		$prefix = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:foreign\r\nSUMMARY:Original\r\n" . $dates;
		$suffix = "END:VTODO\r\nEND:VCALENDAR\r\n";
		$original = $data->parse($prefix . $alarm . $suffix);
		$bytes = $data->master($original)->VALARM->serialize();

		$expected = null;
		try {
			// Date rules are independent of reminders. Install the unmodified alarm on the final dates for the release check.
			$result = $data->patch($data->parse($prefix . $suffix), $patch, $now);
			if (!array_key_exists('summary', $patch)) {
				$result = $data->parse(str_replace("END:VTODO\r\n", $alarm . "END:VTODO\r\n", $result->serialize()));
				if (!self::releaseAllows($data->master($result), $related)) {
					$expected = 'The task dates are required by a relative reminder. Keep a date for the reminder.';
				}
			}
		} catch (InvalidArgumentException $e) {
			$expected = $e->getMessage();
		}

		$actual = null;
		try {
			$written = $data->patch($original, $patch, $now);
			self::assertSame($bytes, $data->master($written)->VALARM->serialize());
		} catch (InvalidArgumentException $e) {
			$actual = $e->getMessage();
		}
		self::assertSame($expected, $actual);
	}

	/** @return iterable<string, array{string}> Triggers unsuitable for the DTSTART fallback. */
	public static function invalidStartTriggers(): iterable {
		yield 'P' => ['P'];
		yield 'PT' => ['PT'];
		yield '-P' => ['-P'];
		yield 'duplicate TRIGGER' => ["-PT5M\r\nTRIGGER;RELATED=START:-PT10M"];
	}

	/** @param string $trigger Raw trigger payload. @return void The fallback still refuses malformed or ambiguous triggers. */
	#[DataProvider('invalidStartTriggers')]
	public function testStartFallbackRequiresOneValidDuration(string $trigger): void {
		$data = new TaskData();
		$calendar = $data->parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:foreign\r\n"
			. "DTSTART;VALUE=DATE:20261201\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Foreign\r\n"
			. "TRIGGER;RELATED=START:" . $trigger . "\r\nEND:VALARM\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('The task dates are required by a relative reminder.');
		$data->patch($calendar, ['start' => '2026-11-30'], new DateTimeImmutable());
	}

	/** @param VTodo $task Resulting task. @param string $related Raw fixture parameter. @return bool Released admission plus the approved START relaxation. */
	private static function releaseAllows(VTodo $task, string $related): bool {
		try {
			$task->VALARM->getEffectiveTriggerTime();
			return true;
		} catch (Throwable) {
			return in_array($related, ['', ';RELATED=START'], true) && isset($task->DTSTART);
		}
	}
}
