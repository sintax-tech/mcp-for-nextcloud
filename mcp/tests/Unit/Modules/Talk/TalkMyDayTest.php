<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use PHPUnit\Framework\TestCase;

/**
 * TalkMyDay inspects unread conversations/messages read-only: never marks read, detects mentions,
 * and sets mentionScanLimited whenever inspection hits room/message caps or skips a federated room.
 */
final class TalkMyDayTest extends TestCase {
	use MyDayTalkFixture;

	public function testMentionDetectionNeverMarksAsReadAndPrioritizesMentions(): void {
		$roomA = $this->room('room1111', 'Equipe TI', 200);
		$roomB = $this->room('room2222', 'Geral', 300);
		$comments = [
			'room1111' => [
				$this->comment(10, 'bob', '@alice já leu isto'),
				$this->comment(21, 'bob', 'Oi @alice pode revisar?'),
				$this->comment(22, 'alice', 'Ignorar @alice proprio'),
			],
			'room2222' => [
				$this->comment(31, 'carol', 'Sem mencao aqui'),
			],
		];

		$talk = $this->buildTalkMyDay([$roomA, $roomB], $comments, granted: true);
		$result = $talk->unread('alice', 5);

		self::assertNotNull($result);
		self::assertSame(0, $this->writes);
		self::assertSame(2, $result['unreadConversations']);
		self::assertTrue($result['conversationsExact']);
		self::assertSame(1, $result['mentionCount']);
		self::assertFalse($result['mentionScanLimited']);
		self::assertSame(['Equipe TI', 'Geral'], array_column($result['conversations'], 'roomName'));
		self::assertSame(1, $result['conversations'][0]['mentions']);
		self::assertSame('Bruno', $result['conversations'][0]['author']);
		self::assertStringContainsString('@alice', (string)$result['conversations'][0]['preview']);
	}

	public function testMentionScanLimitedTriggersWhenUnreadMessagesExceedCapOrFederated(): void {
		$roomFed = $this->room('fed11111', 'Remota', 400, federated: true);
		$roomBig = $this->room('big11111', 'Grande', 300);
		$bigComments = [];
		for ($i = 1; $i <= 7; $i++) {
			$bigComments[] = $this->comment(100 + $i, 'bob', $i === 7 ? "Mensagem $i @alice" : "Mensagem $i");
		}
		$talk = $this->buildTalkMyDay([$roomFed, $roomBig], ['big11111' => $bigComments], granted: true);
		$result = $talk->unread('alice', 5);

		self::assertNotNull($result);
		self::assertSame(0, $this->writes);
		self::assertSame(1, $result['mentionCount']);
		self::assertTrue($result['mentionScanLimited']);
		self::assertTrue($result['conversations'][0]['inspected']);
		self::assertSame('Mensagem 7 @alice', $result['conversations'][0]['preview']);
		self::assertFalse($result['conversations'][1]['inspected']);
	}

	public function testOnlyTheTwentyMostRecentRoomsCanBeCounted(): void {
		$rooms = [];
		foreach (range(1, 21) as $activity) {
			$rooms[] = $this->room('room' . sprintf('%04d', $activity), 'Room ' . $activity, $activity);
		}
		$talk = $this->buildTalkMyDay($rooms, ['room0001' => [$this->comment(21, 'bob', '@alice na conversa mais antiga')]], granted: true);
		$result = $talk->unread('alice', 5);

		self::assertCount(20, $this->countedRooms);
		self::assertNotContains('room0001', $this->countedRooms);
		self::assertSame([], $this->historySizes);
		self::assertSame([], $result['conversations']);
		self::assertFalse($result['conversationsExact']);
		self::assertTrue($result['mentionScanLimited']);
	}

	public function testDeniedGrantReturnsNullWithoutTouchingTalk(): void {
		$talk = $this->buildTalkMyDay([], [], granted: false);
		self::assertNull($talk->unread('alice', 5));
		self::assertSame(0, $this->roomListings);
	}
}
