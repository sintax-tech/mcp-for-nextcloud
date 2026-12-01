<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{McpClient, OAuthWriteLifecycle};
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\Share\{IManager, IShare};
use PHPUnit\Framework\Attributes\Group;

/** Actual HTTP OAuth starts the native room of a file once, without joining it or returning its token. */
#[Group('talk')]
final class InitializeOAuthHttpTest extends OAuthTalkTestCase {
	/** @return void Grant and native precondition revocation refuse with no effect; the authorized call has independent native readback. */
	public function testOAuthInitializationCreatesOnlyTheFileRoomAndNeverJoins(): void {
		$this->withTalk(function (McpClient $client, string $other, string $common, string $private, Closure $snapshot): void {
			$home = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			// The unique owner namespace also lets the native room cleanup discover a creation without a receipt.
			$file = $home->newFile('Q3 ' . $this->uid . ' initialize.md', 'Q3 file conversation original');
			$fileId = (int)$file->getId();
			$args = ['path' => '/' . $file->getName()];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'read', true);
			$policy->setGrant($this->uid, 'talk', 'file.initialize', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('talk_initialize_file_conversation', $args), 'A file with nobody else allowed has no native room precondition');
			self::assertSame($before, $snapshot());
			$shares = Server::get(IManager::class);
			$share = $shares->createShare($shares->newShare()->setNode($file)->setShareType(IShare::TYPE_USER)
				->setSharedBy($this->uid)->setSharedWith($other)->setPermissions(Constants::PERMISSION_READ));
			$before = $snapshot();
			$plan = $client->tool('talk_initialize_file_conversation', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
			self::assertSame($before, $snapshot());
			$policy->setGrant($this->uid, 'files', 'read', false);
			try {
				OAuthRefusal::tool($client->tool('talk_initialize_file_conversation', $args + ['confirm' => true]));
				self::assertSame($before, $snapshot(), 'Withdrawing files.read after preview creates no room');
			} finally { $policy->setGrant($this->uid, 'files', 'read', true); }
			$plan = $client->tool('talk_initialize_file_conversation', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$shares->deleteShare($share);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('talk_initialize_file_conversation', $args + ['confirm' => true]));
			self::assertSame($before, $snapshot(), 'A lost native sharing precondition after preview creates no room');
			// Explicit fixture setup restores shared access; the effect still needs another full preview/confirmation cycle.
			$shares->createShare($shares->newShare()->setNode($file)->setShareType(IShare::TYPE_USER)
				->setSharedBy($this->uid)->setSharedWith($other)->setPermissions(Constants::PERMISSION_READ));
			$filesBefore = array_slice($snapshot(), 1);
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('talk_initialize_file_conversation', $args, 'talk', 'file.initialize', $snapshot);
			self::assertSame('created', $done->json()['status']);
			self::assertSame(['name' => $file->getName(), 'participant' => false], $done->json()['conversation']);
			$rooms = array_values(array_filter(OAuthTalkFixture::rows('talk_rooms', 'object_id', (string)$fileId), static fn (array $r): bool => $r['object_type'] === 'file'));
			self::assertCount(1, $rooms);
			$room = $rooms[0];
			self::assertSame(\OCA\Talk\Room::TYPE_PUBLIC, (int)$room['type']);
			self::assertSame($file->getName(), $room['name']);
			self::assertSame('', $room['password']);
			self::assertFalse(str_contains($done->raw, $room['token']), 'Creation must not expose a room token before native participation');
			self::assertSame([], OAuthTalkFixture::attendees($room['token']), 'Initialization never adds a participant or session');
			$messages = OAuthTalkFixture::messages($room['token']);
			self::assertCount(1, $messages);
			self::assertSame(['system', 'users', $this->uid], [$messages[0]['verb'], $messages[0]['actor_type'], $messages[0]['actor_id']]);
			self::assertSame('conversation_created', json_decode($messages[0]['message'], true, flags: JSON_THROW_ON_ERROR)['message']);
			self::assertSame($filesBefore, array_slice($snapshot(), 1), 'Both native Files trees retain their identity, bytes and ETags');
			$policy->setGrant($this->uid, 'talk', 'file.initialize', true);
			$before = $snapshot();
			$duplicate = $client->tool('talk_initialize_file_conversation', $args);
			OAuthRefusal::tool($duplicate, 'The preview refuses an already initialized file; this is not an effect retry');
			self::assertFalse(str_contains($duplicate->raw, $room['token']), 'A duplicate preview must not expose a room token');
			self::assertSame($before, $snapshot());
		});
	}
}
