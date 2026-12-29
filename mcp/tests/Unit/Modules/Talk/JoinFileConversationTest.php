<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * talk_join_file_conversation joins the existing conversation of a file the way Talk does when a user opens it in the
 * Files sidebar: the Files gate first, then Talk's own check of direct access (the one its Files listener applies, so
 * the listener never has to cancel the join), the room of the file and the actor's participation, and on confirmation
 * joinRoom() — whose Files listener adds the persistent participant — then leaveRoomAsSession() for the session the
 * join opened, and a read back. The plan changes nothing; the confirmed call joins once, never retries and never
 * removes a participant or a room.
 */
final class JoinFileConversationTest extends TestCase {
	/** The not-found answer, the same for a missing, hidden or Files-refused file. */
	private const NOT_FOUND = 'file not found or not accessible';

	/** Talk's checks, in order, before anything changes. */
	private const CHECKS = ['accessibleNode:42:alice', 'getRoomByObject:file:42', 'getParticipant:abcd1234:alice'];

	/** The join, its session leave and the read back of the confirmed call, from the database and not Talk's cache. */
	private const EFFECT = ['joinRoom:abcd1234:alice:no-password:not-passed', 'leaveRoomAsSession:abcd1234', 'currentParticipant:abcd1234:alice'];

	/** @var FileRoomJoinWorld alice's tree and Talk, with every native call recorded */
	private FileRoomJoinWorld $world;

	/** @return void alice's /Projects/Proposal.docx, file 42, whose room abcd1234 she does not take part in yet */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileRoomJoinWorld($this);
		$this->world->files->files[42] = [['path' => '/Projects/Proposal.docx', 'visible' => true, 'readable' => true]];
	}

	/**
	 * @param array<string,mixed> $answer tool answer
	 * @return array<string,mixed> its structured content
	 */
	private static function content(array $answer): array {
		return $answer['structuredContent'] ?? json_decode($answer['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string,mixed> $answer tool answer
	 * @return string|null the refusal text of an error answer, null for a success
	 */
	private static function refusal(array $answer): ?string {
		return ($answer['isError'] ?? false) === true ? $answer['content'][0]['text'] : null;
	}

	/** @return array<string,mixed> the confirmed call's answer */
	private function join(): array {
		return $this->world->handler()->handle(['path' => '/Projects/Proposal.docx'], 'alice');
	}

	/** @return array<string,mixed> the plan */
	private function plan(): array {
		return $this->world->preview()->plan(['path' => '/Projects/Proposal.docx'], 'alice');
	}

	/** @return void the plan names the file and what joining does, without the token and without any change */
	public function testThePlanNamesTheFileAndJoinsNothing(): void {
		$plan = $this->plan();

		$this->assertTrue($plan['requiresConfirmation']);
		$this->assertSame('talk_join_file_conversation', $plan['action']);
		$this->assertSame(['file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx']], $plan['draft']);
		$this->assertStringNotContainsString('abcd1234', json_encode($plan, JSON_THROW_ON_ERROR));
		$this->assertSame(self::CHECKS, $this->world->talkCalls());
	}

	/** @return void the confirmed call joins through joinRoom(), closes the session it opened and answers the token */
	public function testTheConfirmedCallJoinsOnceAndLeavesTheSession(): void {
		$answer = $this->join();

		$this->assertSame([
			'status' => 'joined',
			'file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'],
			'conversation' => ['token' => 'abcd1234', 'participant' => true],
			'session' => 'closed',
		], self::content($answer));
		$this->assertSame([...self::CHECKS, ...self::EFFECT], $this->world->talkCalls());
	}

	/** @return void a room the actor already takes part in is refused without any join and without its token */
	public function testAnActorAlreadyInTheRoomIsRefused(): void {
		$this->world->participant = true;
		foreach ($this->assertRefused('you already take part in the conversation of this file') as $raw) {
			$this->assertStringNotContainsString('abcd1234', $raw);
		}
	}

	/** @return void a file without a room is refused, pointing to starting it */
	public function testAFileWithoutARoomIsRefused(): void {
		$this->world->room = null;
		$this->assertRefused('the file has no Talk conversation yet');
		$this->assertNotContains('getParticipant:abcd1234:alice', $this->world->talkCalls());
	}

	/** @return void a file the actor reaches only indirectly is refused before Talk's listener could cancel and remove */
	public function testAFileWithoutDirectAccessIsRefusedBeforeTheRoom(): void {
		$this->world->direct = false;
		$this->assertRefused(self::NOT_FOUND);
		$this->assertSame(['accessibleNode:42:alice', 'accessibleNode:42:alice'], $this->world->talkCalls());
	}

	/** @return void Talk's listener refusing the join in between is a refusal, with nothing left to undo */
	public function testTalkRefusingTheJoinIsARefusal(): void {
		$this->world->joinFailure = new \OCA\Talk\Exceptions\UnauthorizedException('Participant is not allowed to join');

		$answer = $this->join();

		$this->assertSame('Talk did not let you join the conversation of this file', self::refusal($answer));
		$this->assertNotContains('leaveRoomAsSession:abcd1234', $this->world->talkCalls());
	}

	/**
	 * @return void any other failure of joinRoom() is uncertain, whether alice was added before it or not: no token, no
	 *     leave, no read back, one attempt, the cause only in the server log
	 */
	public function testAnyOtherFailureOfTheJoinIsUncertain(): void {
		foreach ([false, true] as $afterAdd) {
			$this->setUp();
			$this->world->joinFailure = new RuntimeException('native detail');
			$this->world->failAfterAdd = $afterAdd;

			$answer = $this->join();

			$content = self::content($answer);
			$this->assertSame('uncertain', $content['status']);
			$this->assertSame(['participant' => null], $content['conversation']);
			$this->assertStringContainsString('may', $content['message']);
			$this->assertStringNotContainsString('native detail', json_encode($answer, JSON_THROW_ON_ERROR));
			$this->assertStringNotContainsString('abcd1234', json_encode($answer, JSON_THROW_ON_ERROR));
			$this->assertSame([...self::CHECKS, 'joinRoom:abcd1234:alice:no-password:not-passed'], $this->world->talkCalls());
			$this->assertCount(1, $this->world->warnings);
		}
	}

	/** @return void a session Talk could not close is reported open, the join still stands, and nothing is retried */
	public function testASessionNotClosedIsReported(): void {
		$this->world->leaveFailure = new RuntimeException('native detail');

		$content = self::content($this->join());

		$this->assertSame('joined', $content['status']);
		$this->assertSame('open', $content['session']);
		$this->assertTrue($content['partial']);
		$this->assertStringContainsString('session', $content['message']);
		$this->assertSame([...self::CHECKS, ...self::EFFECT], $this->world->talkCalls());
		$this->assertCount(1, $this->world->warnings);
	}

	/** @return void a current read back that fails leaves the join unverified, without the token, whatever Talk's cache holds */
	public function testAFailedReadBackIsUnverified(): void {
		$this->world->readbackFails = true;

		$answer = $this->join();

		$this->assertSame('unverified', self::content($answer)['status']);
		$this->assertStringNotContainsString('abcd1234', json_encode($answer, JSON_THROW_ON_ERROR));
		$this->assertSame([...self::CHECKS, ...self::EFFECT], $this->world->talkCalls());
	}

	/**
	 * @return void a participant Talk's actor cache still holds but the database no longer has is not taken for a join:
	 *     the read back asks the database, so the answer is unverified, without the token
	 */
	public function testACachedParticipantGoneFromTheDatabaseIsUnverified(): void {
		$this->world->removedAfterJoin = true;

		$answer = $this->join();

		$this->assertSame('unverified', self::content($answer)['status']);
		$this->assertStringNotContainsString('abcd1234', json_encode($answer, JSON_THROW_ON_ERROR));
		$this->assertSame([...self::CHECKS, ...self::EFFECT], $this->world->talkCalls());
	}

	/** @return void without files.read, Guests or the alias, the answer is the not-found one, before Talk */
	public function testTheFilesGateAnswersLikeAMissingFile(): void {
		$cases = [
			'files.read' => fn () => $this->world->files->filesGranted = false,
			'guests' => fn () => $this->world->files->guestsAllow = false,
			'hidden alias' => fn () => $this->world->files->files[42][0]['visible'] = false,
			'missing' => fn () => $this->world->files->files = [],
		];
		foreach ($cases as $case => $setUp) {
			$this->setUp();
			$setUp();
			$this->assertRefused(self::NOT_FOUND);
			$this->assertSame([], $this->world->talkCalls(), $case);
		}
	}

	/** @return void an unreadable Files scope is the 503 of the policy, for the plan and the call */
	public function testAnUnreadableScopeReachesTheCaller(): void {
		$failure = new PolicyUnavailable('scope');
		$this->world->files->scopeFailure = $failure;
		foreach ([fn () => $this->plan(), fn () => $this->join()] as $call) {
			try {
				$call();
				$this->fail('The unreadable scope must reach the caller.');
			} catch (PolicyUnavailable $caught) {
				$this->assertSame($failure, $caught);
			}
		}
		$this->assertSame([], $this->world->talkCalls());
	}

	/**
	 * @param string $message the refusal both must give
	 * @return list<string> the raw plan failure and call answer
	 */
	private function assertRefused(string $message): array {
		try {
			$this->plan();
			$this->fail('The plan must refuse.');
		} catch (ToolFailure $failure) {
			$this->assertSame($message, $failure->getMessage());
		}
		$answer = $this->join();
		$this->assertSame($message, self::refusal($answer));
		$this->assertSame([], array_values(array_filter($this->world->talkCalls(), static fn (string $call): bool => str_starts_with($call, 'joinRoom:'))));
		return [$failure->getMessage(), json_encode($answer, JSON_THROW_ON_ERROR)];
	}
}
