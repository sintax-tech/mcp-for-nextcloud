<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use OCA\Mcp\Access\ResourceScope\ScopeActivation;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Real Basic/Bearer calls, native policy writes and independent Talk rows in the pinned NC34/35 cells. */
#[Group('talk')]
final class ScopedTalkHttpTest extends IntegrationTestCase {
	private ?TalkScopeHttpScene $scene = null;
	/** @return void Requires the completed slice; missing activation/app is a failed gate, not a hidden skip. */
	protected function setUp(): void {
		parent::setUp();
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('spreed'), 'The pinned Talk app must be installed in this cell');
		self::assertTrue(Server::get(ScopeActivation::class)->isActive('talk'), 'Activate only after composing and proving every Talk consumer');
		$this->scene = new TalkScopeHttpScene();
		try { $this->scene->seed(); } catch (\Throwable $error) { $this->scene->close(); $this->scene = null; throw $error; }
	}
	/** @return void No synthetic user, room, share or policy override is left to another test. */
	protected function tearDown(): void { try { $this->scene?->close(); } finally { $this->scene = null; parent::tearDown(); } }

	/** @return void Both supported credentials omit excluded metadata without changing native rows. */
	public function testBothLoginsOmitHiddenRoomsBeforeUnreadAndReadWithoutChangingTalk(): void {
		$s = $this->scene;
		$selected = (string)$s->group('Selected scope group')->getToken();
		$hidden = (string)$s->group('Hidden scope group must not appear')->getToken();
		$fileRoom = $s->fileRoom(); $fileToken = (string)$fileRoom->getToken();
		$tokens = [$selected, $hidden, $fileToken]; $noRoom = [];
		$s->select($s->actor, [$selected]);
		foreach (['basic', 'bearer'] as $kind) {
			$client = $s->client($s->actor, $kind);
			$before = $this->states($tokens);
			foreach (['talk_list_conversations', 'talk_list_unread'] as $tool) {
				$reply = $client->tool($tool);
				self::assertTrue($reply->ok(), $reply->describe());
				self::assertSame([$selected], array_column($reply->json()['conversations'], 'token'));
				self::assertStringNotContainsString($hidden, $reply->raw);
				self::assertStringNotContainsString($fileToken, $reply->raw);
				self::assertStringNotContainsString('Hidden scope group', $reply->raw);
			}
			foreach (['talk_read_messages', 'talk_read_unread'] as $tool) {
				$denied = $client->tool($tool, ['conversation_token' => $hidden]);
				$absent = $client->tool($tool, ['conversation_token' => 'absent' . bin2hex(random_bytes(5))]);
				self::assertTrue($denied->isError(), $denied->describe());
				self::assertSame($absent->fingerprint(), $denied->fingerprint());
			}
			$noRoom[$kind] = $client->tool('talk_resolve_file_conversation', ['path' => $s->filePath]);
			self::assertTrue($noRoom[$kind]->ok(), $noRoom[$kind]->describe());
			self::assertSame('none', $noRoom[$kind]->json()['status']);
			self::assertNull($noRoom[$kind]->json()['conversation']);
			self::assertStringNotContainsString($fileToken, $noRoom[$kind]->raw);
			$read = $client->tool('talk_read_messages', ['conversation_token' => $selected]);
			self::assertTrue($read->ok(), $read->describe());
			// The reader uses getHistory, not the native receive/read-marker path: keep the complete state oracle.
			self::assertSame($before, $this->states($tokens));
		}
		// Change fixture state explicitly, outside the observed calls, then compare absence for the very same file.
		$s->removeRoom($fileRoom);
		foreach (['basic', 'bearer'] as $kind) {
			$before = $this->states($tokens);
			$absent = $s->client($s->actor, $kind)->tool('talk_resolve_file_conversation', ['path' => $s->filePath]);
			self::assertSame($absent->fingerprint(), $noRoom[$kind]->fingerprint());
			self::assertSame($before, $this->states($tokens));
		}
	}
	/** @return void An existing selected DM is reused; preview and an absent pair never create rooms. */
	public function testRestrictedDirectReusesOnlyTheSelectedPairAndNeverCreatesDuringPreviewOrRefusal(): void {
		$s = $this->scene;
		$token = (string)$s->direct()->getToken();
		$s->select($s->actor, [$token]);
		$client = $s->client($s->actor);
		$before = $this->states([$token]); $rooms = $s->roomCount();
		$plan = $client->tool('talk_message_user', ['user' => $s->peer, 'message' => 'Selected existing pair']);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		self::assertSame($before, $this->states([$token]));
		self::assertSame($rooms, $s->roomCount());
		foreach ([[$token], []] as $selection) {
			$s->select($s->actor, $selection);
			foreach ([false, true] as $confirm) {
				$reply = $client->tool('talk_message_user', ['user' => $s->owner, 'message' => 'No room may be created', 'confirm' => $confirm]);
				self::assertTrue($reply->isError(), $reply->describe());
				self::assertSame($rooms, $s->roomCount());
				self::assertSame($before, $this->states([$token]));
			}
		}
		$s->select($s->actor, [$token]);
		$sent = $client->write('talk_message_user', ['user' => $s->peer, 'message' => 'Selected existing pair']);
		self::assertTrue($sent->ok(), $sent->describe());
		self::assertSame($rooms, $s->roomCount());
	}
	/** @return void Restricted creation and hidden writes are generic and inert, including scope revocation. */
	public function testCreationAndHiddenWritesRefuseAndRevocationBetweenPlanAndEffectChangesNothing(): void {
		$s = $this->scene;
		$token = (string)$s->group('Selected writes')->getToken();
		$hidden = (string)$s->group('Excluded writes')->getToken();
		$client = $s->client($s->actor, 'bearer');
		$rooms = $s->roomCount();
		$filePath = $s->actorFile();
		$refusals = [];
		foreach ([[$token], []] as $selection) {
			$s->select($s->actor, $selection);
			$before = $this->states([$token, $hidden]);
			foreach ([
				['talk_create_group', ['name' => 'No new room', 'participants' => [$s->owner]]],
				['talk_initialize_file_conversation', ['path' => $filePath]],
				['talk_reply', ['conversation_token' => $hidden, 'message' => 'Must not be sent']],
				['talk_send_batch', ['conversation_token' => $hidden, 'messages' => [['message' => 'Must not be sent']]]],
				['talk_attach_file', ['conversation_token' => $hidden, 'path' => $filePath]],
				['talk_quote_file', ['conversation_token' => $hidden, 'attachment_id' => 999999]],
			] as [$tool, $args]) {
				foreach ([false, true] as $confirm) {
					$reply = $client->tool($tool, $args + ['confirm' => $confirm]);
					self::assertTrue($reply->isError(), $reply->describe());
					$key = $tool . ':' . (int)$confirm;
					$refusals[$key] ??= $reply->fingerprint();
					self::assertSame($refusals[$key], $reply->fingerprint(), 'Empty and nonempty scopes give the same refusal');
					self::assertSame($before, $this->states([$token, $hidden]), $tool);
					self::assertSame($rooms, $s->roomCount());
				}
			}
		}
		$s->select($s->actor, [$token]);
		$args = ['conversation_token' => $token, 'message' => 'Approved then revoked'];
		$plan = $client->tool('talk_reply', $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$s->select($s->actor, []);
		$before = $this->states([$token, $hidden]);
		$refused = $client->write('talk_reply', $args);
		self::assertTrue($refused->isError(), $refused->describe());
		self::assertSame($before, $this->states([$token, $hidden]));
	}
	/** @return void Native inbox and room shares omit whole excluded entries before projection and pagination. */
	public function testNotificationsAndWholeRoomSharesAreFilteredBeforeTheSharedProjection(): void {
		$s = $this->scene;
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForAnyone('notifications'));
		$selected = $s->group('Visible references'); $hidden = $s->group('Hidden references');
		$s->roomShares($selected, $hidden);
		$token = (string)$selected->getToken(); $hiddenToken = (string)$hidden->getToken();
		$s->select($s->actor, [$token]);
		$client = $s->client($s->actor);
		$own = $s->notification($token);
		$excluded = $s->notification($hiddenToken);
		$s->notification($token, 'unknown_producer');
		$before = $this->states([$token, $hiddenToken]);
		$list = $client->tool('notifications_list', ['limit' => 1]);
		self::assertTrue($list->ok(), $list->describe());
		self::assertSame([$own], array_column($list->json()['items'], 'id'));
		self::assertStringNotContainsString($token, $list->raw);
		self::assertStringNotContainsString($hiddenToken, $list->raw);
		$plan = $client->tool('notifications_dismiss', ['id' => $excluded]);
		self::assertFalse($plan->structured()['found'] ?? true, $plan->describe());
		$receipt = $client->write('notifications_dismiss', ['id' => $excluded]);
		self::assertTrue($receipt->ok(), $receipt->describe());
		self::assertSame('absent', $receipt->json()['outcome']);
		$shares = $client->tool('files_list_shares');
		self::assertTrue($shares->ok(), $shares->describe());
		self::assertCount(1, $shares->json()['shares']);
		self::assertFalse($shares->json()['hasMore']);
		self::assertStringNotContainsString($hiddenToken, $shares->raw);
		self::assertSame($before, $this->states([$token, $hiddenToken]));
	}
	/** @return void A preselected file room joins through the native path and a revoked selection has no effect. */
	public function testSelectedFileJoinAndRevocationUseTheNativePathWithoutEnrollingAnotherToken(): void {
		$s = $this->scene; $room = $s->fileRoom(); $token = (string)$room->getToken();
		$s->select($s->actor, [$token]);
		$s->removeActor($room);
		$client = $s->client($s->actor); $args = ['path' => $s->filePath];
		$before = $this->states([$token]);
		$plan = $client->tool('talk_join_file_conversation', $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		self::assertSame($before, $this->states([$token]));
		$joined = $client->write('talk_join_file_conversation', $args);
		self::assertTrue($joined->ok(), $joined->describe());
		self::assertSame('joined', $joined->json()['status']);
		self::assertSame($token, $joined->json()['conversation']['token']);
		$s->removeActor($room);
		$plan = $client->tool('talk_join_file_conversation', $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$s->select($s->actor, []);
		$before = $this->states([$token]);
		$refused = $client->write('talk_join_file_conversation', $args);
		self::assertTrue($refused->isError(), $refused->describe());
		self::assertSame($before, $this->states([$token]));
	}
	/** @return void A new room bound to the same accessible file is not admitted by the old token. */
	public function testAReplacedFileRoomIsNotAdmittedByTheOldSelectedToken(): void {
		$s = $this->scene; $old = $s->fileRoom(); $token = (string)$old->getToken();
		$s->select($s->actor, [$token]); $s->removeActor($old);
		$client = $s->client($s->actor); $args = ['path' => $s->filePath];
		$plan = $client->tool('talk_join_file_conversation', $args);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$new = $s->replaceFileRoom($old); $replacement = (string)$new->getToken();
		self::assertNotSame($token, $replacement);
		self::assertSame($s->file->getId(), Server::get(IRootFolder::class)->getUserFolder($s->actor)->get($s->filePath)->getId(), 'direct Files access remains');
		$before = $this->states([$replacement]);
		$refused = $client->write('talk_join_file_conversation', $args);
		self::assertTrue($refused->isError(), $refused->describe());
		self::assertStringNotContainsString($replacement, $refused->raw);
		self::assertSame($before, $this->states([$replacement]));
	}
	/** @param list<string> $tokens Fixture rooms. @return array<string,array<string,mixed>> Independent complete native state, including all actor sessions/notifications. */
	private function states(array $tokens): array {
		$state = new FileConversationState($this->official(), $this->scene->actor);
		$rows = [];
		foreach ($tokens as $token) $rows[$token] = $state->read((int)($this->scene->file?->getId() ?? 0), $token);
		return $rows;
	}
}
