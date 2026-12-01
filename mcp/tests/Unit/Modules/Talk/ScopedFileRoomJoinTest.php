<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Talk\Presentation\Messages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Scope admission of the existing file room precedes participation, preview projection and the native join. */
final class ScopedFileRoomJoinTest extends TestCase {
	private const PATH = '/Projects/Proposal.docx';
	/** @return array<string,array{list<string>,?string}> Empty/nonempty scope with absent/excluded room. */
	public static function hiddenRooms(): array {
		return ['empty missing' => [[], null], 'empty existing' => [[], 'abcd1234'],
			'nonempty missing' => [['other123'], null], 'nonempty existing' => [['other123'], 'abcd1234']];
	}
	/** @param list<string> $tokens Selection. @param string|null $room Native binding. @return void */
	#[DataProvider('hiddenRooms')]
	public function testHiddenAndMissingRoomsGiveTheSameRefusalBeforeParticipation(array $tokens, ?string $room): void {
		$world = $this->world();
		$world->talkScope = $tokens;
		$world->room = $room;
		$world->participant = true;
		$this->assertRefused($world);
		$this->assertSame(['accessibleNode:42:alice', 'getRoomByObject:file:42', 'accessibleNode:42:alice', 'getRoomByObject:file:42'], $world->talkCalls());
	}
	/** @return void Selected room joins once; the preview only checks and direct access is not duplicated. */
	public function testSelectedRoomUsesTheNativeJoinOnlyAfterThePlan(): void {
		$world = $this->world();
		$world->talkScope = ['abcd1234'];
		$world->preview()->plan(['path' => self::PATH], 'alice');
		$this->assertFalse($world->participant);
		$this->assertSame(['accessibleNode:42:alice', 'getRoomByObject:file:42', 'getParticipant:abcd1234:alice'], $world->talkCalls());
		$world->files->calls = [];
		$answer = $world->handler()->handle(['path' => self::PATH], 'alice');
		$this->assertFalse($answer['isError'] ?? false);
		$this->assertSame('joined', json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['status']);
		$this->assertSame(['accessibleNode:42:alice', 'getRoomByObject:file:42', 'getParticipant:abcd1234:alice',
			'joinRoom:abcd1234:alice:no-password:not-passed', 'leaveRoomAsSession:abcd1234', 'currentParticipant:abcd1234:alice'], $world->talkCalls());
	}
	/** @return void A confirmed call gets a fresh policy and native file-room binding. */
	public function testRevocationOrAReplacedRoomBetweenPlanAndEffectDoesNotJoin(): void {
		foreach (['revoked', 'replaced'] as $change) {
			$world = $this->world();
			$world->talkScope = ['abcd1234'];
			$world->preview()->plan(['path' => self::PATH], 'alice');
			$world->files->calls = [];
			if ($change === 'revoked') $world->talkScope = [];
			else $world->room = 'newroom1';
			$answer = $world->handler()->handle(['path' => self::PATH], 'alice');
			$this->assertSame(true, $answer['isError'] ?? false);
			$this->assertSame(Messages::conversationNotFound(), $answer['content'][0]['text']);
			$this->assertSame(['accessibleNode:42:alice', 'getRoomByObject:file:42'], $world->talkCalls());
			$this->assertFalse($world->participant);
		}
	}
	/** @return void Policy failure remains unavailable in preview/effect, without probing membership or joining. */
	public function testUnreadableTalkScopePropagatesBeforeParticipationOrEffect(): void {
		$world = $this->world();
		$failure = new PolicyUnavailable('unreadable Talk scope');
		$world->talkScope = $failure;
		foreach ([fn () => $world->preview()->plan(['path' => self::PATH], 'alice'), fn () => $world->handler()->handle(['path' => self::PATH], 'alice')] as $call) {
			try { $call(); $this->fail('Unavailable policy was accepted.'); }
			catch (PolicyUnavailable $caught) { $this->assertSame($failure, $caught); }
		}
		$this->assertSame(['accessibleNode:42:alice', 'getRoomByObject:file:42', 'accessibleNode:42:alice', 'getRoomByObject:file:42'], $world->talkCalls());
		$this->assertFalse($world->participant);
	}
	/** @return void Files stays the first independent authority; Talk is not asked about denied file aliases. */
	public function testFilesRefusalStillPrecedesTalkAndAnUnreadableTalkScope(): void {
		$world = $this->world();
		$world->files->filesGranted = false;
		$world->talkScope = new PolicyUnavailable('Talk must not be read');
		$this->assertRefused($world, Messages::fileNotFound());
		$this->assertSame([], $world->talkCalls());
	}
	/** @return FileRoomJoinWorld Actor with direct access to file42, not yet a participant of its room. */
	private function world(): FileRoomJoinWorld {
		$world = new FileRoomJoinWorld($this);
		$world->files->files[42] = [['path' => self::PATH, 'visible' => true, 'readable' => true]];
		return $world;
	}
	/** @param FileRoomJoinWorld $world Native calls and live policy. @param string|null $message Expected public refusal. @return void */
	private function assertRefused(FileRoomJoinWorld $world, ?string $message = null): void {
		$message ??= Messages::conversationNotFound();
		try { $world->preview()->plan(['path' => self::PATH], 'alice'); $this->fail('Preview admitted a hidden room.'); }
		catch (ToolFailure $failure) { $this->assertSame($message, $failure->getMessage()); }
		$answer = $world->handler()->handle(['path' => self::PATH], 'alice');
		$this->assertSame(true, $answer['isError'] ?? false);
		$this->assertSame($message, $answer['content'][0]['text']);
	}
}
