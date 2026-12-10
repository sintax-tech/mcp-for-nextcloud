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
use PHPUnit\Framework\TestCase;
/** Task reminder composition and preservation. */
final class TaskAlarmsTest extends TestCase {
	/** @return void Relative due reminders survive serialization. */
	public function testCreateReplaceAndPreserve(): void {
		$data = new TaskData();
		$now = new DateTimeImmutable('2026-12-01T00:00:00Z');
		$original = $data->create(['summary'=>'Task','due'=>'2026-12-02','alarms'=>[['minutesBefore'=>15]]], $now);
		$task = $data->master($original);
		self::assertCount(1, $task->select('VALARM'));
		self::assertSame('END', (string)$task->VALARM->TRIGGER['RELATED']);
		self::assertSame('-PT15M', (string)$task->VALARM->TRIGGER);
		$foreign = $task->add('VALARM', ['ACTION'=>'AUDIO','TRIGGER'=>'-PT5M','X-CUSTOM'=>'untouched']);
		$bytes = $foreign->serialize();
		$preserved = $data->patch($original,['summary'=>'Changed'],$now);
		self::assertSame($bytes, $data->master($preserved)->select('VALARM')[1]->serialize());
		$cleared = $data->patch($original,['alarms'=>[],'due'=>null],$now);
		self::assertCount(0,$data->master($cleared)->select('VALARM'));
		$absolute = $data->patch($cleared,['alarms'=>[['at'=>'2026-12-03T12:00:00.123+02:00']]],$now);
		self::assertSame('20261203T100000Z',(string)$data->master($absolute)->VALARM->TRIGGER);
	}
	/** @return void An absent anchor is refused before a write. */
	public function testMissingAnchor(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TaskData())->create(['summary'=>'Task','alarms'=>[['minutesBefore'=>0]]],new DateTimeImmutable());
	}
	/** @return void Start reminders require the explicit start. */
	public function testStartAnchor(): void {
		$data=new TaskData();
		$cal=$data->create(['summary'=>'Task','start'=>'2026-12-02','alarms'=>[['minutesBefore'=>0,'related'=>'DTSTART']]],new DateTimeImmutable());
		self::assertSame('START',(string)$data->master($cal)->VALARM->TRIGGER['RELATED']);
		$this->expectException(InvalidArgumentException::class);
		$data->patch($cal,['start'=>null],new DateTimeImmutable());
	}
	/** @return void Invalid combinations and bounds fail closed. */
	public function testInvalidInput(): void {
		foreach ([[['at'=>'2026-12-01T12:00:00Z','minutesBefore'=>0]],[['at'=>'2026-12-01T12:00:00Z','related'=>'DUE']],[['at'=>'2026-02-30T12:00:00Z']],[['at'=>'2026-12-01T12:00:00+99:99']],[['at'=>'2026-12-01T12:00:00']],[[]],[['minutesBefore'=>-1]],[['minutesBefore'=>40321]],[['minutesBefore'=>1.5]],[['minutesBefore'=>0,'related'=>'END']],array_fill(0,6,['minutesBefore'=>0])] as $alarms) {
			try {
				(new TaskData())->create(['summary'=>'Task','due'=>'2026-12-02','alarms'=>$alarms],new DateTimeImmutable());
				self::fail('Invalid reminder accepted');
			} catch (\InvalidArgumentException|\OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException $e) {
				self::assertNotSame('', $e->getMessage());
			}
		}
	}
	/** @return void Existing due alarms forbid clearing their date when alarms is omitted. */
	public function testExistingDueAlarmRequiresDue(): void {
		$data = new TaskData();
		$now = new DateTimeImmutable();
		$calendar = $data->create(['summary'=>'Task','due'=>'2026-12-02','alarms'=>[['minutesBefore'=>0]]], $now);
		$this->expectException(InvalidArgumentException::class);
		$data->patch($calendar, ['due'=>null], $now);
	}
	/** @return void A START alarm remains usable when DUE is cleared. */
	public function testStartAlarmDoesNotDependOnDue(): void {
		$data = new TaskData();
		$now = new DateTimeImmutable();
		$calendar = $data->create(['summary'=>'Task','start'=>'2026-12-01','due'=>'2026-12-02','alarms'=>[['minutesBefore'=>0,'related'=>'DTSTART']]], $now);
		$after = $data->master($data->patch($calendar, ['due'=>null], $now));
		self::assertFalse(isset($after->DUE));
		self::assertSame('START', (string)$after->VALARM->TRIGGER['RELATED']);
	}
	/** @return void Ambiguous foreign RELATED keeps Sabre's legacy DUE fallback without rewriting the alarm. */
	public function testAmbiguousForeignAnchorPreservesLegacyFallback(): void {
		$data = new TaskData();
		$now = new DateTimeImmutable();
		$calendar = $data->create(['summary'=>'Task','due'=>'2026-12-02'], $now);
		$task = $data->master($calendar);
		$task->add('VALARM', ['ACTION'=>'AUDIO','TRIGGER'=>'-PT5M']);
		$task->VALARM->TRIGGER['RELATED'] = ['START','END'];
		$bytes = $task->VALARM->serialize();
		$after = $data->master($data->patch($calendar, ['due'=>'2026-12-03'], $now));
		self::assertSame($bytes, $after->VALARM->serialize());
	}
	/** @return void An untitled task still receives a valid DISPLAY description. */
	public function testUntitledTaskReminderFallback(): void {
		$data = new TaskData();
		$now = new DateTimeImmutable();
		$calendar = $data->create(['summary'=>'Task','due'=>'2026-12-02'], $now);
		unset($calendar->VTODO->SUMMARY);
		$after = $data->master($data->patch($calendar, ['alarms'=>[['minutesBefore'=>0]]], $now));
		self::assertSame('Task reminder', (string)$after->VALARM->DESCRIPTION);
	}
	/** @return void RFC3339 permits lowercase date/time separators. */
	public function testLowercaseAbsoluteReminder(): void {
		$data = new TaskData();
		$calendar = $data->create(['summary'=>'Task','alarms'=>[['at'=>'2026-12-02t12:00:00.123z']]], new DateTimeImmutable());
		self::assertSame('20261202T120000Z', (string)$data->master($calendar)->VALARM->TRIGGER);
	}
	/** @return void The untitled fallback and every reminder anchor label follow the request locale. */
	public function testLocalizedFallbackAndLabels(): void {
		$cases = [
			'pt_BR'=>['Lembrete da tarefa','Lembrete absoluto','Data de vencimento','Data inicial','Lembrete não reconhecido'],
			'es'=>['Recordatorio de la tarea','Recordatorio absoluto','Fecha de vencimiento','Fecha de inicio','Recordatorio no reconocido'],
			'de'=>['Aufgabenerinnerung','Absolute Erinnerung','Fälligkeitsdatum','Startdatum','Nicht erkannte Erinnerung'],
		];
		try {
			foreach ($cases as $locale=>$labels) {
				\OCA\Mcp\L10n\Translator::use(new \OCA\Mcp\Tests\Unit\L10n\JsonL10n($locale));
				$data = new TaskData();
				$calendar = $data->create(['summary'=>'','due'=>'2026-12-02','start'=>'2026-12-01','alarms'=>[
					['at'=>'2026-12-02t12:00:00z'],['minutesBefore'=>0],['minutesBefore'=>0,'related'=>'DTSTART'],
				]], new DateTimeImmutable());
				$task = $data->master($calendar);
				self::assertSame($labels[0], (string)$task->VALARM->DESCRIPTION);
				$task->add('VALARM', ['ACTION'=>'DISPLAY','TRIGGER'=>'-P1DT']);
				$rows = \OCA\Mcp\Modules\Tasks\Composing\TaskAlarms::inspect($task);
				$text = \OCA\Mcp\Modules\Tasks\Presentation\TaskAlarmPlan::text(['alarmChange'=>['before'=>[],'after'=>$rows]]);
				foreach (array_slice($labels,1) as $label) { self::assertStringContainsString($label, $text); }
			}
		} finally {
			\OCA\Mcp\L10n\Translator::reset();
		}
	}
	/** @return void New DUE reminders require DUE even when DTSTART and DURATION are available. */
	public function testNewDueReminderCannotUseLegacyStartFallback(): void {
		$data = new TaskData();
		$calendar = $data->parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:foreign\r\n"
			. "DTSTART;VALUE=DATE:20261201\r\nDURATION:P1D\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
		$this->expectException(InvalidArgumentException::class);
		$data->patch($calendar, ['alarms' => [['minutesBefore' => 5]]], new DateTimeImmutable());
	}
	/** @return void New START reminders require DTSTART even when DUE is available. */
	public function testNewStartReminderCannotUseLegacyDueFallback(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TaskData())->create(['summary'=>'Task','due'=>'2026-12-02','alarms'=>[['minutesBefore'=>0,'related'=>'DTSTART']]], new DateTimeImmutable());
	}
	/** @return iterable<string,array{string}> Foreign START spellings already accepted by the released task writes. */
	public static function foreignStartSpellings(): iterable {
		yield 'implicit START' => [''];
		yield 'explicit START' => [';RELATED=START'];
	}
	/** @param string $related Raw trigger parameter. @return void Editing DUE preserves foreign START alarms without DTSTART. */
	#[\PHPUnit\Framework\Attributes\DataProvider('foreignStartSpellings')]
	public function testForeignStartWithoutDtstartKeepsDueFallback(string $related): void {
		$data = new TaskData();
		$calendar = $this->foreignDueOnlyTask($related);
		$bytes = $data->master($calendar)->VALARM->serialize();
		$after = $data->master($data->patch($calendar, ['due'=>'2026-12-03'], new DateTimeImmutable()));
		self::assertSame('20261203', (string)$after->DUE);
		self::assertFalse(isset($after->DTSTART));
		self::assertSame($bytes, $after->VALARM->serialize());
	}
	/** @param string $related Raw trigger parameter. @return void Removing the effective DUE anchor is still refused. */
	#[\PHPUnit\Framework\Attributes\DataProvider('foreignStartSpellings')]
	public function testForeignStartWithoutDtstartCannotLoseDue(string $related): void {
		$data = new TaskData();
		$calendar = $this->foreignDueOnlyTask($related);
		$bytes = $data->master($calendar)->VALARM->serialize();
		try {
			$data->patch($calendar, ['due'=>null], new DateTimeImmutable());
			self::fail('Removing the only effective reminder anchor was accepted');
		} catch (InvalidArgumentException $e) {
			self::assertStringContainsString('relative reminder', $e->getMessage());
			self::assertSame($bytes, $data->master($calendar)->VALARM->serialize());
		}
	}
	/** @param string $related Raw trigger parameter. @return \Sabre\VObject\Component\VCalendar Due-only task from another client. */
	private function foreignDueOnlyTask(string $related): \Sabre\VObject\Component\VCalendar {
		return (new TaskData())->parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\nUID:foreign\r\nDUE;VALUE=DATE:20261202\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Foreign\r\nTRIGGER".$related.":-PT5M\r\nEND:VALARM\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
	}
}
