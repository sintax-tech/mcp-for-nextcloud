<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * talk_initialize_file_conversation starts the conversation of a file the way Talk's Files sidebar does, without the
 * route that creates on a read: the Files gate first, then Talk's own preconditions (file conversations on, a file of
 * the actor's tree, shared with someone else or by a public link, no forced password), the lookup right before
 * createConversation(TYPE_PUBLIC, name, no owner, 'file', fileId), and an honest read back. The plan changes nothing;
 * the confirmed call creates at most one room, once, and never deletes or retries.
 */
final class InitializeFileConversationTest extends TestCase {
	/** The not-found answer, the same for a missing, hidden or Files-refused file. */
	private const NOT_FOUND = 'file not found or not accessible';

	/** Talk's preconditions, in the order the route checks them, before the lookup. */
	private const PRECONDITIONS = ['config:spreed.conversations_files', 'accessibleNode:42:alice', 'usersWithAccess:42:alice', 'passwordEnforced'];

	/** @var FileRoomCreationWorld alice's tree and Talk, with every native call recorded */
	private FileRoomCreationWorld $world;

	/** @return void alice's /Projects/Proposal.docx, file 42, shared with one more account and without a room */
	protected function setUp(): void {
		parent::setUp();
		$this->world = new FileRoomCreationWorld($this);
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
	private function initialize(): array {
		return $this->world->handler()->handle(['path' => '/Projects/Proposal.docx'], 'alice');
	}

	/** @return array<string,mixed> the plan */
	private function plan(): array {
		return $this->world->preview()->plan(['path' => '/Projects/Proposal.docx'], 'alice');
	}

	/** @return void the plan names the file and the room Talk will create, and creates nothing */
	public function testThePlanNamesTheFileAndCreatesNothing(): void {
		$plan = $this->plan();

		$this->assertTrue($plan['requiresConfirmation']);
		$this->assertSame('talk_initialize_file_conversation', $plan['action']);
		$this->assertSame(['file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'], 'name' => 'Proposal.docx'], $plan['draft']);
		$this->assertSame([...self::PRECONDITIONS, 'getRoomByObject:file:42'], $this->world->talkCalls());
	}

	/** @return void the confirmed call looks up right before creating the public room of the file, then reads it back */
	public function testTheConfirmedCallCreatesThePublicRoomOfTheFileOnce(): void {
		$answer = $this->initialize();

		$this->assertSame([
			'status' => 'created',
			'file' => ['fileId' => 42, 'name' => 'Proposal.docx', 'path' => '/Projects/Proposal.docx'],
			'conversation' => ['name' => 'Proposal.docx', 'participant' => false],
		], self::content($answer));
		$this->assertSame([...self::PRECONDITIONS, 'getRoomByObject:file:42', 'createConversation:3:Proposal.docx:no-owner:file:42', 'getRoomByObject:file:42'],
			$this->world->talkCalls());
		$this->assertStringNotContainsString('newroom1', json_encode($answer, JSON_THROW_ON_ERROR), 'no token before the actor takes part');
	}

	/** @return void a public link is sharing enough for Talk, as it is for the route */
	public function testAPublicLinkIsSharingEnough(): void {
		$this->world->usersWithAccess = 1;
		$this->world->guests = true;
		$this->assertSame('created', self::content($this->initialize())['status']);
	}

	/** @return void a file nobody else reaches is refused by plan and call alike, before any lookup */
	public function testAFileNotSharedIsRefused(): void {
		$this->world->usersWithAccess = 1;
		$this->assertRefused('Talk starts a conversation only for a file shared with someone else');
		$this->assertNotContains('getRoomByObject:file:42', $this->world->talkCalls());
	}

	/** @return void with file conversations off, nothing else of Talk is asked */
	public function testFileConversationsTurnedOffAreRefused(): void {
		$this->world->enabled = false;
		$this->assertRefused('conversations on files are turned off in Talk on this server');
		$this->assertSame(['config:spreed.conversations_files', 'config:spreed.conversations_files'], $this->world->talkCalls());
	}

	/** @return void a forced password is reported, never set to get around it */
	public function testAForcedPasswordIsRefusedWithoutCreating(): void {
		$this->world->passwordsEnforced = true;
		$this->assertRefused('Talk requires a password for public conversations on this server, so it cannot start the conversation of a file');
	}

	/** @return void an existing room is refused without its token, whether the actor takes part in it or not */
	public function testAnExistingRoomIsRefusedWithoutItsToken(): void {
		$this->world->existing = 'oldroom1';
		$answers = $this->assertRefused('the file already has a Talk conversation');
		foreach ($answers as $raw) {
			$this->assertStringNotContainsString('oldroom1', $raw);
		}
	}

	/** @return void a room that appears between the plan and the confirmation is not duplicated */
	public function testARoomCreatedAfterThePlanIsNotDuplicated(): void {
		$this->plan();
		$this->world->existing = 'oldroom1';

		$this->assertSame('the file already has a Talk conversation', self::refusal($this->initialize()));
		$this->assertNotContains('createConversation:3:Proposal.docx:no-owner:file:42', $this->world->talkCalls());
	}

	/** @return void a concurrent creation is reported as it is read back, nothing deleted and nothing retried */
	public function testAConcurrentCreationIsReportedAsReadBack(): void {
		$this->world->readback = 'oldroom1';

		$answer = $this->initialize();

		$this->assertSame('concurrent', self::content($answer)['status']);
		$this->assertSame(WriteOutcome::Incomplete, (new WriteOutcomeReader())->result($answer), 'the extra room this call created stays');
		$this->assertStringNotContainsString('oldroom1', json_encode($answer, JSON_THROW_ON_ERROR));
		$this->assertCount(1, array_filter($this->world->talkCalls(), static fn (string $call): bool => str_starts_with($call, 'createConversation:')));
	}

	/**
	 * @return void a createConversation() that fails once called is uncertain, whether Talk stored the room before its
	 *     listener failed or not: one attempt, no lookup that could take a concurrent room for this one, no token, and
	 *     Talk's message only in the server log
	 */
	public function testAFailureOfTheCreationIsUncertainAndOneAttempt(): void {
		foreach ([false, true] as $afterInsert) {
			$this->setUp();
			$this->world->createFailure = new RuntimeException('native detail');
			$this->world->failAfterInsert = $afterInsert;

			$answer = $this->initialize();

			$content = self::content($answer);
			$this->assertNull(self::refusal($answer));
			$this->assertSame('uncertain', $content['status']);
			$this->assertSame(['name' => 'Proposal.docx', 'participant' => false], $content['conversation']);
			$this->assertStringContainsString('may exist', $content['message']);
			$this->assertStringNotContainsString('native detail', json_encode($answer, JSON_THROW_ON_ERROR));
			$this->assertStringNotContainsString('newroom1', json_encode($answer, JSON_THROW_ON_ERROR));
			$this->assertSame([...self::PRECONDITIONS, 'getRoomByObject:file:42', 'createConversation:3:Proposal.docx:no-owner:file:42'], $this->world->talkCalls());
			$this->assertCount(1, $this->world->warnings);
			$this->assertStringContainsString('RuntimeException', $this->world->warnings[0]);
		}
	}

	/** @return void without files.read, Guests, the alias or a file of Talk's own, the answer is the not-found one, before Talk */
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
		$this->setUp();
		$this->world->direct = false;
		$this->assertRefused(self::NOT_FOUND);
	}

	/** @return void an unreadable Files scope is the 503 of the policy, for the plan and the call */
	public function testAnUnreadableScopeReachesTheCaller(): void {
		$failure = new PolicyUnavailable('scope');
		$this->world->files->scopeFailure = $failure;
		foreach ([fn () => $this->plan(), fn () => $this->initialize()] as $call) {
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
		$answer = $this->initialize();
		$this->assertSame($message, self::refusal($answer));
		$this->assertNotContains('createConversation:3:Proposal.docx:no-owner:file:42', $this->world->talkCalls());
		return [$failure->getMessage(), json_encode($answer, JSON_THROW_ON_ERROR)];
	}
}
