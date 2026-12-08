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
}
