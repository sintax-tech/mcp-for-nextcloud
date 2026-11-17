<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use OCA\Mcp\Platform\Compat\AppEnablement;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The native chain of Talk file conversations, as the Talk releases of the integration harness ship it
 * (talk-file-rooms.json, generate-talk-file-rooms.php; the full list of effects is in TALK-FILE-ROOMS.md):
 * - the GET /file/{fileId} route creates the room when it is missing, so it is never a read;
 * - Manager::getRoomByObject('file', fileId) only reads talk_rooms, and grants nothing: the file and the Talk
 *   participation are checked apart;
 * - the route creates the room only for a file the user reaches directly that is shared with someone else or
 *   publicly, as a public room without owner bound to the file, and that creation leaves a system message;
 * - joinRoom() lets the Files listener refuse users without direct access or add them as persistent participants
 *   (whose history is then marked read and who get a "user added" system message), opens a session and marks the
 *   room's invitation and reaction notifications read;
 * - leaveRoomAsSession() deletes the session and keeps the persistent participant.
 */
final class TalkFileRoomsContractTest extends TestCase {
	/** The fixture with the facts of each pinned release. */
	private const FIXTURE = __DIR__ . '/../../../../fixtures/nextcloud-api/talk-file-rooms.json';

	/** The integration harness, whose Talk pins the fixture must follow. */
	private const HARNESS = __DIR__ . '/../../../../Integration/ci/harness.sh';

	/** The production code that must never reach the creating route. */
	private const LIB = __DIR__ . '/../../../../../lib';

	/**
	 * The checked releases, by version.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function releases(): array {
		return json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * The fixture covers exactly the Talk releases the harness installs, with the same archive hashes, all accepted by
	 * MCP and all read by the generator.
	 *
	 * @return void
	 */
	public function testTheReleasesAreTheHarnessPins(): void {
		preg_match_all('/TALK_TAG=v([\d.]+); TALK_SHA=([0-9a-f]{64})/', (string)file_get_contents(self::HARNESS), $pins, PREG_SET_ORDER);
		$harness = [];
		foreach ($pins as [, $version, $sha]) {
			$harness[$version] = $sha;
		}
		$this->assertSame(['24.0.6', '25.0.6'], array_keys($harness));
		$this->assertSame(array_keys($harness), array_keys(self::releases()));
		foreach (self::releases() as $version => $release) {
			$this->assertSame($harness[$version], $release['sha256'], "Talk $version");
			$this->assertSame("https://github.com/nextcloud-releases/spreed/releases/download/v$version/spreed-v$version.tar.gz", $release['url']);
			$this->assertTrue(version_compare($version, AppEnablement::MINIMUM_VERSIONS['spreed'], '>='), "Talk $version");
			$this->assertIsArray($release['fileRoute'] ?? null, "$version: run generate-talk-file-rooms.php");
		}
	}

	/**
	 * GET /file/{fileId} creates the room when the lookup misses; MCP code never names that controller or action.
	 *
	 * @return void
	 */
	public function testTheFileRouteCreatesAndIsNeverUsed(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['verb' => 'GET', 'url' => '/api/{apiVersion}/file/{fileId}', 'method' => 'getRoomByFileId', 'createsWhenMissing' => true],
				$release['fileRoute'], "Talk $version");
		}
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::LIB, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$source = (string)file_get_contents($file->getPathname());
			$this->assertDoesNotMatchRegularExpression('/FilesIntegrationController|getRoomByFileId|getRoomByShareToken/', $source, $file->getPathname());
		}
	}

	/**
	 * The lookup reads the oldest room bound to the object, misses on no row or a null token, and writes nothing.
	 *
	 * @return void
	 */
	public function testTheLookupOnlyReads(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['table' => 'talk_rooms', 'order' => 'r.id ASC', 'writes' => false, 'missing' => ['no row', 'null token']],
				$release['lookup'], "Talk $version");
		}
	}

	/**
	 * Before it creates, the route needs the Files integration switch, a regular file the user reaches directly and a
	 * file shared with at least one other user or publicly; the same preconditions bind MCP initialization.
	 *
	 * @return void
	 */
	public function testTheCreationPreconditions(): void {
		$readers = ['24.0.6' => 'IConfig::getAppValue', '25.0.6' => 'IAppConfig::getAppValueBool'];
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['key' => 'conversations_files', 'default' => true, 'reader' => $readers[$version]], $release['filesSwitch'], "Talk $version");
			$this->assertTrue($release['routeChecksAccessibleNode'], "Talk $version");
			$this->assertTrue($release['routeSharedPrecondition'], "Talk $version");
			$this->assertTrue($release['accessibleNodeFilesOnly'], "Talk $version");
		}
	}

	/**
	 * The room is public, without owner, bound to the file and named after it; a forced password refuses it, and the
	 * creation dispatches RoomCreatedEvent after the insert, which leaves the "conversation created" system message.
	 *
	 * @return void
	 */
	public function testTheCreationAndItsEffects(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['Room::TYPE_PUBLIC', '$name', 'null', 'Room::OBJECT_TYPE_FILE', '$fileId'], $release['createArguments'], "Talk $version");
			$this->assertSame('rtrim(mb_substr(ltrim($objectName), 0, 64))', $release['conversationName'], "Talk $version");
			$this->assertSame(['publicNeedsPasswordWhenForced' => true, 'notListableWithoutPassword' => true, 'fileObjectTypeAllowed' => true, 'ownerOnly' => true,
				'insertsRoomThenDispatches' => ['insert', 'execute', 'RoomCreatedEvent']], $release['creation'], "Talk $version");
			$this->assertSame(['SystemMessageListener'], $release['listeners']['RoomCreatedEvent'], "Talk $version");
			$this->assertSame('conversation_created', $release['systemMessages']['RoomCreatedEvent'], "Talk $version");
			$this->assertTrue($release['systemMessages']['actorFromUserSession'], "Talk $version");
			$this->assertSame(['Room::TYPE_PUBLIC' => 3, 'Room::OBJECT_TYPE_FILE' => 'file', 'Participant::USER' => 3, 'Participant::USER_SELF_JOINED' => 5],
				$release['constants'], "Talk $version");
		}
	}

	/**
	 * joinRoom() asks the Files listener first; a cancelled join removes the attendee and refuses, otherwise the user
	 * gets a persistent attendee (history read up to the room's last message, "user added" system message, no
	 * invitation), a session, and the invitation and reaction notifications read.
	 *
	 * @return void
	 */
	public function testTheJoinChain(): void {
		foreach (self::releases() as $version => $release) {
			$join = $release['join'];
			$this->assertSame(['BeforeUserJoinedRoomEvent', 'cancel', 'findAttendee', 'createSession', 'UserJoinedRoomEvent'], $join['order'], "Talk $version");
			$this->assertSame('FilesListener', $release['listeners']['BeforeUserJoinedRoomEvent'][0], "Talk $version");
			foreach (['cancelRemovesUser', 'filesListenerFileRoomsOnly', 'filesListenerDeniesWithoutNode', 'filesListenerSkipsAttendees', 'filesListenerAddsWithoutType',
				'invitationSkipsFileRooms', 'activitySkipsSelf'] as $fact) {
				$this->assertTrue($join[$fact], "Talk $version: $fact");
			}
			$this->assertSame('Participant::USER', $join['addUsersDefaultType'], "Talk $version");
			$this->assertSame('room last message', $join['addUsersLastRead'], "Talk $version");
			$this->assertSame('user_added', $release['systemMessages']['fileRoomUserAdded'], "Talk $version");
			$this->assertSame(['markInvitationRead', 'markReactionNotificationsRead'], $join['joinedMarksRead'], "Talk $version");
			foreach (['ActivityListener', 'SystemMessageListener', 'NotificationListener'] as $listener) {
				$this->assertContains($listener, $release['listeners']['AttendeesAddedEvent'], "Talk $version");
			}
			$this->assertContains('NotificationListener', $release['listeners']['UserJoinedRoomEvent'], "Talk $version");
		}
	}

	/**
	 * leaveRoomAsSession() deletes the session and removes only self-joined attendees, so the persistent participant
	 * the Files listener added (Participant::USER) stays.
	 *
	 * @return void
	 */
	public function testLeavingKeepsThePersistentParticipant(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['deletesSession' => true, 'removesOnlySelfJoined' => true], $release['leave'], "Talk $version");
			$this->assertNotSame($release['constants']['Participant::USER'], $release['constants']['Participant::USER_SELF_JOINED'], "Talk $version");
			$this->assertSame(['SignalingListener'], $release['listeners']['BeforeSessionLeftRoomEvent'], "Talk $version");
			$this->assertSame(['SignalingListener', 'PublicShareAuthListener'], $release['listeners']['SessionLeftRoomEvent'], "Talk $version");
		}
	}
}
