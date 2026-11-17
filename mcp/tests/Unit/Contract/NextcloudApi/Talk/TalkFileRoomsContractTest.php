<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use OCA\Mcp\Platform\Compat\AppEnablement;
use PHPUnit\Framework\TestCase;

/**
 * The native chain of Talk file conversations, as the Talk releases of the integration harness ship it
 * (talk-file-rooms.json, generate-talk-file-rooms.php; the full list of effects is in TALK-FILE-ROOMS.md):
 * - the GET /file/{fileId} route creates the room when it is missing, so it is never a read, and MCP code never
 *   names it;
 * - Manager::getRoomByObject('file', fileId) only reads talk_rooms and grants nothing;
 * - the creation needs the files switch, direct access and a file shared with someone else or publicly, makes a
 *   public room without owner bound to the file and leaves a system message;
 * - joinRoom() lets the Files listener refuse users without direct access or add them as persistent participants,
 *   with all the effects of a new attendee and of a joined session;
 * - leaveRoomAsSession() deletes the session, keeps the persistent participant and may end a call nobody is in.
 * Every list recorded by the generator is asserted whole, per release.
 */
final class TalkFileRoomsContractTest extends TestCase {
	/** The fixture with the facts of each pinned release. */
	private const FIXTURE = __DIR__ . '/../../../../fixtures/nextcloud-api/talk-file-rooms.json';

	/** The integration harness, whose Talk pins the fixture must follow. */
	private const HARNESS = __DIR__ . '/../../../../Integration/ci/harness.sh';

	/** The production code that must never reach the creating route. */
	private const LIB = __DIR__ . '/../../../../../lib';

	/** Listener registrations shared by both releases. */
	private const LISTENERS = [
		'RoomCreatedEvent' => ['SystemMessageListener'],
		'BeforeUserJoinedRoomEvent' => ['FilesListener', 'PublicShareAuthListener'],
		'AttendeesAddedEvent' => ['ActivityListener', 'SystemMessageListener', 'ReferenceInvalidationListener', 'ResourceListener', 'NotificationListener', 'SignalingListener'],
		'UserJoinedRoomEvent' => ['NotificationListener', 'SignalingListener'],
		'BeforeSessionLeftRoomEvent' => ['SignalingListener'],
		'SessionLeftRoomEvent' => ['SignalingListener', 'PublicShareAuthListener'],
	];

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
		$sections = ['url', 'sha256', 'fileRoute', 'filesSwitch', 'routeChecksAccessibleNode', 'routeSharedPrecondition', 'createArguments', 'conversationName',
			'creation', 'lookup', 'util', 'constants', 'listeners', 'systemMessages', 'filesListener', 'join', 'leave', 'listenerEffects'];
		foreach (self::releases() as $version => $release) {
			$this->assertSame($sections, array_keys($release), "$version: run generate-talk-file-rooms.php");
			$this->assertSame($harness[$version], $release['sha256'], "Talk $version");
			$this->assertSame("https://github.com/nextcloud-releases/spreed/releases/download/v$version/spreed-v$version.tar.gz", $release['url']);
			$this->assertTrue(version_compare($version, AppEnablement::MINIMUM_VERSIONS['spreed'], '>='), "Talk $version");
		}
	}

	/**
	 * GET /file/{fileId} creates the room when the lookup misses; no MCP code names its controller, its actions or the
	 * literal paths of the creating routes.
	 *
	 * @return void
	 */
	public function testTheFileRouteCreatesAndIsNeverUsed(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['verb' => 'GET', 'url' => '/api/{apiVersion}/file/{fileId}', 'method' => 'getRoomByFileId', 'createsWhenMissing' => true],
				$release['fileRoute'], "Talk $version");
		}
		$this->assertSame([], TalkFileRouteUse::filesUnder(self::LIB));
	}

	/**
	 * The route scan catches symbols and literal paths, with a fixed or a parametrized API version, and leaves the
	 * other Talk routes alone.
	 *
	 * @return void
	 */
	public function testTheRouteScanCatchesSymbolsAndLiteralPaths(): void {
		foreach (['$client->get("/ocs/v2.php/apps/spreed/api/v1/file/123")', "'/ocs/v2.php/apps/spreed/api/v1/file/' . \$fileId",
			'"/apps/spreed/api/{$version}/file/{$id}"', "'api/{apiVersion}/file/{fileId}'", "'/ocs/v2.php/apps/spreed/api/v1/publicshare/' . \$token",
			'use OCA\Talk\Controller\FilesIntegrationController;', '$controller->getRoomByFileId($id)'] as $source) {
			$this->assertTrue(TalkFileRouteUse::in($source), $source);
		}
		foreach (['$client->get("/ocs/v2.php/apps/spreed/api/v4/room")', "'/ocs/v2.php/apps/spreed/api/v1/chat/' . \$token", '$manager->getRoomByObject(\'file\', $id)'] as $source) {
			$this->assertFalse(TalkFileRouteUse::in($source), $source);
		}
	}

	/**
	 * The lookup reads the oldest room bound to the object, misses on no row or a null token, and writes nothing; the
	 * route checks the files switch, direct access to a regular file and a file shared with someone else or publicly.
	 *
	 * @return void
	 */
	public function testTheLookupAndTheCreationPreconditions(): void {
		$readers = ['24.0.6' => 'IConfig::getAppValue', '25.0.6' => 'IAppConfig::getAppValueBool'];
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['table' => 'talk_rooms', 'order' => 'r.id ASC', 'writes' => false, 'missing' => ['no row', 'null token']], $release['lookup'], "Talk $version");
			$this->assertSame(['key' => 'conversations_files', 'default' => true, 'reader' => $readers[$version]], $release['filesSwitch'], "Talk $version");
			$this->assertTrue($release['routeChecksAccessibleNode'], "Talk $version");
			$this->assertTrue($release['routeSharedPrecondition'], "Talk $version");
			$this->assertSame(['methods' => ['getUsersWithAccessFile' => 'string $fileId, string $userId', 'canGuestsAccessFile' => 'string $fileId',
				'getAnyNodeOfFileAccessibleByUser' => 'string $fileId, string $userId'], 'accessibleNodeFilesOnly' => true], $release['util'], "Talk $version");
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
			$this->assertSame(['RoomCreatedEvent' => 'conversation_created', 'fileRoomUserAdded' => 'user_added', 'actorFromUserSession' => true],
				$release['systemMessages'], "Talk $version");
			$this->assertSame(['Room::TYPE_PUBLIC' => 3, 'Room::OBJECT_TYPE_FILE' => 'file', 'Participant::USER' => 3, 'Participant::USER_SELF_JOINED' => 5,
				'Participant::FLAG_DISCONNECTED' => 0], $release['constants'], "Talk $version");
		}
	}

	/**
	 * Every listener registration of the chain, whole: Talk 25 adds only the classified-room listener on CallEndedEvent,
	 * which skips rooms bound to an object such as a file.
	 *
	 * @return void
	 */
	public function testTheListenersOfTheChain(): void {
		$callEnded = [
			'24.0.6' => ['ActivityListener', 'RecordingListener', 'TalkV1RoomModifiedListener'],
			'25.0.6' => ['ActivityListener', 'ClassifiedRoomAutoDeleteListener', 'RecordingListener', 'TalkV1RoomModifiedListener'],
		];
		$classified = ['24.0.6' => null, '25.0.6' => true];
		foreach (self::releases() as $version => $release) {
			$this->assertSame([...self::LISTENERS, 'CallEndedEvent' => $callEnded[$version]], $release['listeners'], "Talk $version");
			$this->assertSame([
				'signaling' => [
					'AttendeesAddedEvent' => ['internal' => null, 'external' => 'notifyAttendeesAdded'],
					'UserJoinedRoomEvent' => ['internal' => 'refreshParticipantList', 'external' => null],
					'BeforeSessionLeftRoomEvent' => ['internal' => 'refreshParticipantList', 'external' => null],
					'SessionLeftRoomEvent' => ['internal' => null, 'external' => 'notifySessionLeftRoom'],
				],
				'AttendeesAddedEvent' => ['ReferenceInvalidationListener' => 'invalidateCache', 'ResourceListener' => 'invalidateAccessCacheForResource'],
				'PublicShareAuthListener' => 'video verification rooms only',
				'CallEndedEvent' => ['RecordingListener' => 'stops a running recording',
					'TalkV1RoomModifiedListener' => 'notifies federated attendees; a failed delivery removes that attendee'],
				'classifiedSkipsObjectRooms' => $classified[$version],
			], $release['listenerEffects'], "Talk $version");
		}
	}

	/**
	 * joinRoom() asks the Files listener first (access check, then persistent participant, cancel on refusal); a
	 * cancelled join removes the attendee and refuses, otherwise the user gets a persistent attendee (history read up to
	 * the room's last message, "user added" system message, no invitation, no activity), a session out of the call, and
	 * the invitation and reaction notifications read.
	 *
	 * @return void
	 */
	public function testTheJoinChain(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame(['handler' => 'beforeUserJoinedRoomEvent',
				'steps' => ['preventUsersWithoutAccessToTheFileFromJoining', 'addUserAsPersistentParticipant', 'setCancelJoin']], $release['filesListener'], "Talk $version");
			$this->assertSame([
				'order' => ['BeforeUserJoinedRoomEvent', 'cancel', 'findAttendee', 'createSession', 'UserJoinedRoomEvent'],
				'cancelRemovesUser' => true,
				'addUsersDefaultType' => 'Participant::USER',
				'addUsersLastRead' => 'room last message',
				'sessionNotInCall' => true,
				'invitationSkipsFileRooms' => true,
				'activitySkipsSelf' => true,
				'joinedMarksRead' => ['markInvitationRead', 'markReactionNotificationsRead'],
			], $release['join'], "Talk $version");
		}
	}

	/**
	 * leaveRoomAsSession() deletes the session and removes only self-joined attendees, so the persistent participant
	 * stays; for that participant it resets the call state when the room has a call flag and no session is actively in
	 * the call: active_since, call_flag and call_permissions are cleared and the call ends with its system message and
	 * activity.
	 *
	 * @return void
	 */
	public function testLeavingKeepsTheParticipantAndMayEndAStaleCall(): void {
		foreach (self::releases() as $version => $release) {
			$this->assertSame([
				'deletesSession' => true,
				'removesOnlySelfJoined' => true,
				'otherwiseResetsCall' => ['noCall', 'activeCallSessions', 'resetActiveSince'],
				'activeCallSession' => 'in_call other than FLAG_DISCONNECTED, last_ping within Session::SESSION_TIMEOUT',
				'callReset' => ['BeforeCallEndedEvent', 'update', 'lostRace', 'CallEndedEvent'],
				'callResetClears' => ['active_since', 'call_flag', 'call_permissions'],
				'callEnded' => ['systemMessage' => 'call_ended', 'activity' => 'call'],
			], $release['leave'], "Talk $version");
		}
	}
}
