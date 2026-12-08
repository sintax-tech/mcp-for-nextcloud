<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Tasks;
use OCA\Mcp\Tests\Unit\Tools\Tasks\Handler\TaskListingCase;
use OCA\Mcp\Platform\Dav\DavResult;
/** Reminder previews and receipts through the published task writes. */
final class TaskAlarmWritesTest extends TaskListingCase {
	/** @return void A preview has no effect and the receipt describes the stored object. */
	public function testPreviewAndReadback(): void {
		$args=['calendar'=>self::PATH,'summary'=>'Reminder','due'=>'2026-12-02','alarms'=>[['minutesBefore'=>15]]];
		$plan=$this->module->preview('tasks_create_task',$args,'alice');
		self::assertSame([], $plan['alarmChange']['before']);
		self::assertCount(1,$plan['alarmChange']['after']);
		$this->dav->expects(self::once())->method('put')->willReturnCallback(function ($user,$calendar,$uri,$data) {
			// Simulate a server dropping reminders: the response must report the observed difference.
			$parsed=(new \OCA\Mcp\Modules\Tasks\Composing\TaskData())->parse($data);
			unset($parsed->VTODO->VALARM);
			$this->tasks[basename($uri,'.ics')]=$parsed->serialize();
			return new DavResult(201);
		});
		$result=$this->json($this->module->call('tasks_create_task',$args+['confirm'=>true],'alice'));
		self::assertSame('unverified',$result['alarmReceipt']['status']);
		self::assertSame([],$result['alarmReceipt']['observed']);
		self::assertFalse($result['alarmReceipt']['notificationDeliveryVerified']);
	}
	/** @return void Alarm-only edits are accepted and replace all foreign components explicitly. */
	public function testAlarmOnlyEdit(): void {
		$this->tasks['t1']=$this->task('t1','Task',"DUE:20261202T120000Z\r\nBEGIN:VALARM\r\nACTION:AUDIO\r\nTRIGGER:-PT5M\r\nEND:VALARM\r\n");
		$args=['calendar'=>self::PATH,'uid'=>'t1','alarms'=>[]];
		$plan=$this->module->preview('tasks_edit_task',$args,'alice');
		self::assertSame('AUDIO',$plan['alarmChange']['before'][0]['action']);
		self::assertSame([],$plan['alarmChange']['after']);
		$this->dav->expects(self::once())->method('update')->willReturnCallback(function ($user,$calendar,$uri,$etag,$data) {
			$this->tasks['t1']=$data;
			return new DavResult(204);
		});
		$result=$this->json($this->module->call('tasks_edit_task',$args+['confirm'=>true],'alice'));
		self::assertSame('applied',$result['alarmReceipt']['status']);
	}
}
