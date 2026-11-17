<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk\TalkSourceShapes as Shapes;
use RuntimeException;

/**
 * Facts of the Talk sources about what creating, joining and leaving a file room sets off: the listeners Application
 * registers, the system messages, the Files listener, the join, the leave with its call reset, the signaling and the
 * caches. Each reader takes the source text of the Talk files it names (paths under spreed/lib) and throws when an
 * expected shape or registration is missing.
 */
final class TalkJoinFacts {
	/** Listener registrations the chain relies on, in both pinned releases; a missing one stops the generator. */
	public const REQUIRED_LISTENERS = [
		'RoomCreatedEvent' => ['SystemMessageListener'],
		'BeforeUserJoinedRoomEvent' => ['FilesListener', 'PublicShareAuthListener'],
		'AttendeesAddedEvent' => ['ActivityListener', 'SystemMessageListener', 'ReferenceInvalidationListener', 'ResourceListener', 'NotificationListener', 'SignalingListener'],
		'UserJoinedRoomEvent' => ['NotificationListener', 'SignalingListener'],
		'BeforeSessionLeftRoomEvent' => ['SignalingListener'],
		'SessionLeftRoomEvent' => ['SignalingListener', 'PublicShareAuthListener'],
		'CallEndedEvent' => ['ActivityListener', 'RecordingListener', 'TalkV1RoomModifiedListener'],
	];

	/** Not instantiable: static readers only. */
	private function __construct() {
	}

	/**
	 * The listeners of each event of the chain, once every required registration is found.
	 *
	 * @param string $application AppInfo/Application.php
	 * @return array<string, list<string>> event short name => listener aliases, in registration order
	 * @throws RuntimeException when a required registration is missing
	 */
	public static function listeners(string $application): array {
		$registrations = Shapes::registrations($application);
		$listeners = [];
		foreach (self::REQUIRED_LISTENERS as $event => $required) {
			$listeners[$event] = $registrations[$event] ?? [];
			foreach ($required as $listener) {
				Shapes::must(in_array($listener, $listeners[$event], true), "$event => $listener registration");
			}
		}
		return $listeners;
	}

	/**
	 * The system messages of the chain: conversation created, user added to a file room, and who they come from.
	 *
	 * @param string $systemMessages Chat/SystemMessage/Listener.php
	 * @return array{RoomCreatedEvent:string, fileRoomUserAdded:string, actorFromUserSession:bool}
	 * @throws RuntimeException when a shape is missing
	 */
	public static function systemMessages(string $systemMessages): array {
		$created = Shapes::match("/\\\$this->sendSystemMessage\\(\\\$event->getRoom\\(\\), '(\\w+)'\\);\\s*}/",
			Shapes::method($systemMessages, 'sendSystemMessageAboutConversationCreated'), 'conversation created message');
		$userAdded = Shapes::method($systemMessages, 'addSystemMessageUserAdded');
		Shapes::match('/\$userJoinedFileRoom = \$room->getObjectType\(\) === Room::OBJECT_TYPE_FILE && \$attendee->getParticipantType\(\) !== Participant::USER_SELF_JOINED;/',
			$userAdded, 'file room user added');
		Shapes::match("/'user_added',/", $userAdded, 'user_added message');
		Shapes::must(str_contains(Shapes::method($systemMessages, 'sendSystemMessage'), '$user = $this->userSession->getUser();'), 'system message actor');
		return ['RoomCreatedEvent' => $created[1], 'fileRoomUserAdded' => 'user_added', 'actorFromUserSession' => true];
	}

	/**
	 * Files\Listener: BeforeUserJoinedRoomEvent reaches the access check and then the persistent participant, a refusal
	 * cancels the join, both act on file rooms only, and the participant is added without type unless already there.
	 *
	 * @param string $listener Files/Listener.php
	 * @return array{handler:string, steps:list<string>}
	 * @throws RuntimeException when a shape is missing
	 */
	public static function filesListener(string $listener): array {
		$handler = Shapes::matchArms(Shapes::method($listener, 'handle'))['BeforeUserJoinedRoomEvent'] ?? '';
		Shapes::must($handler === 'beforeUserJoinedRoomEvent', 'Files listener BeforeUserJoinedRoomEvent handler');
		$steps = Shapes::order(Shapes::method($listener, $handler), [
			'preventUsersWithoutAccessToTheFileFromJoining' => '$this->preventUsersWithoutAccessToTheFileFromJoining($event->getRoom(), $event->getUser()->getUID());',
			'addUserAsPersistentParticipant' => '$this->addUserAsPersistentParticipant($event->getRoom(), $event->getUser()->getUID());',
			'setCancelJoin' => "} catch (UnauthorizedException) {\n\t\t\t\$event->setCancelJoin(true);",
		]);
		$prevent = Shapes::method($listener, 'preventUsersWithoutAccessToTheFileFromJoining');
		$add = Shapes::method($listener, 'addUserAsPersistentParticipant');
		foreach ([$prevent, $add] as $method) {
			Shapes::match("/\\{\\s*if \\(\\\$room->getObjectType\\(\\) !== 'file'\\) \\{\\s*return;/", $method, 'file rooms only');
		}
		Shapes::match('/\$node = \$this->util->getAnyNodeOfFileAccessibleByUser\(\$room->getObjectId\(\), \$userId\);\s*if \(\$node === null\) \{\s*throw new UnauthorizedException/',
			$prevent, 'refusal without node');
		Shapes::match('/if \(\$this->util->getAnyNodeOfFileAccessibleByUser\(\$room->getObjectId\(\), \$userId\) === null\) \{\s*return;\s*}\s*try \{\s*\$this->participantService->getParticipant\(\$room, \$userId, false\);\s*} catch \(ParticipantNotFoundException\) \{/',
			$add, 'existing attendee skipped');
		Shapes::match("/->addUsers\\(\\\$room, \\[\\[\\s*'actorType' => Attendee::ACTOR_USERS,\\s*'actorId' => \\\$userId,\\s*'displayName' => [^\\n]+\\s*\\]\\]\\);/",
			$add, 'persistent attendee without type');
		return ['handler' => $handler, 'steps' => $steps];
	}

	/**
	 * ParticipantService::joinRoom() and what it sets off for a new attendee and for the session it opens.
	 *
	 * @param string $participants Service/ParticipantService.php
	 * @param string $sessions Service/SessionService.php
	 * @param string $notifications Notification/Listener.php
	 * @param string $activity Activity/Listener.php
	 * @return array<string, mixed>
	 * @throws RuntimeException when a shape is missing
	 */
	public static function join(string $participants, string $sessions, string $notifications, string $activity): array {
		$join = Shapes::method($participants, 'joinRoom');
		$order = Shapes::order($join, [
			'BeforeUserJoinedRoomEvent' => 'new BeforeUserJoinedRoomEvent(',
			'cancel' => 'if ($event->getCancelJoin() === true) {',
			'findAttendee' => '$this->attendeeMapper->findByActor(',
			'createSession' => '$this->sessionService->createSessionForAttendee($attendee);',
			'UserJoinedRoomEvent' => 'new UserJoinedRoomEvent(',
		]);
		Shapes::match('/if \(\$event->getCancelJoin\(\) === true\) \{\s*\$this->removeUser\(\$room, \$user, AAttendeeRemovedEvent::REASON_LEFT\);\s*throw new UnauthorizedException/',
			$join, 'cancelled join removal');
		$addUsers = Shapes::method($participants, 'addUsers');
		Shapes::must(str_contains($addUsers, "\$attendee->setParticipantType(\$participant['participantType'] ?? Participant::USER);"), 'default participant type');
		Shapes::match('/if \(\$room->getLastMessage\(\) instanceof IComment\) \{\s*\$lastMessage = \(int\)\$room->getLastMessage\(\)->getId\(\);/', $addUsers, 'last message id');
		Shapes::must(str_contains($addUsers, "\$attendee->setLastReadMessage(\$participant['lastReadMessage'] ?? \$lastMessage);"), 'read marker of new attendee');
		Shapes::must(str_contains(Shapes::method($sessions, 'createSessionForAttendee'), '$session->setInCall(Participant::FLAG_DISCONNECTED);'), 'session not in call');
		Shapes::match('/if \(\$room->getObjectType\(\) === Room::OBJECT_TYPE_FILE\) \{\s*return;/', Shapes::method($notifications, 'generateInvitation'), 'no invitation in file rooms');
		$marks = Shapes::match('/\$this->(markInvitationRead)\([^;]*;\s*\$this->(markReactionNotificationsRead)\(/',
			Shapes::method($notifications, 'handleUserJoinedRoomEvent'), 'notifications read on join');
		Shapes::match('/if \(\$actorId === \$attendee->getActorId\(\)\) \{\s*\/\/ No activity for self-joining and the creator\s*continue;/',
			Shapes::method($activity, 'generateInvitationActivity'), 'no activity for self-joining');
		return [
			'order' => $order,
			'cancelRemovesUser' => true,
			'addUsersDefaultType' => 'Participant::USER',
			'addUsersLastRead' => 'room last message',
			'sessionNotInCall' => true,
			'invitationSkipsFileRooms' => true,
			'activitySkipsSelf' => true,
			'joinedMarksRead' => [$marks[1], $marks[2]],
		];
	}

	/**
	 * ParticipantService::leaveRoomAsSession(): the session deletion, the removal of self-joined attendees only, and
	 * the call reset it runs otherwise, with RoomService::resetActiveSince() and the call-ended effects.
	 *
	 * @param string $participants Service/ParticipantService.php
	 * @param string $rooms Service/RoomService.php
	 * @param string $activity Activity/Listener.php
	 * @return array<string, mixed>
	 * @throws RuntimeException when a shape is missing
	 */
	public static function leave(string $participants, string $rooms, string $activity): array {
		$leave = Shapes::method($participants, 'leaveRoomAsSession');
		Shapes::match('/if \(\$session instanceof Session\) \{.*?\$this->sessionMapper->delete\(\$session\);\s*} else \{\s*\$this->sessionMapper->deleteByAttendeeId\(/s', $leave, 'session deletion');
		Shapes::match('/if \(\$participant->getAttendee\(\)->getParticipantType\(\) === Participant::USER_SELF_JOINED\s*&& empty\(\$this->sessionMapper->findByAttendeeId\(\$participant->getAttendee\(\)->getId\(\)\)\)\) \{.*?\$this->removeUser\(\$room, \$user, AAttendeeRemovedEvent::REASON_LEFT\);\s*} else \{\s*\$this->resetCallStateWhenNeeded\(\$room\);/s',
			$leave, 'self-joined removal or call reset');
		Shapes::must(substr_count($leave, '->removeUser(') === 1, 'single removal in leave');
		$skips = Shapes::order(Shapes::method($participants, 'resetCallStateWhenNeeded'), [
			'noCall' => "if (\$room->getCallFlag() === Participant::FLAG_DISCONNECTED) {\n\t\t\t// No call\n\t\t\treturn;",
			'activeCallSessions' => "if (\$this->hasActiveSessionsInCall(\$room)) {\n\t\t\t// Still others there\n\t\t\treturn;",
			'resetActiveSince' => '$roomService->resetActiveSince($room, null);',
		]);
		Shapes::match("/->andWhere\\(\\\$query->expr\\(\\)->neq\\('s\\.in_call', \\\$query->createNamedParameter\\(Participant::FLAG_DISCONNECTED\\)\\)\\)\\s*->andWhere\\(\\\$query->expr\\(\\)->gte\\('s\\.last_ping', \\\$query->createNamedParameter\\(\\\$this->timeFactory->getTime\\(\\) - Session::SESSION_TIMEOUT/",
			Shapes::method($participants, 'hasActiveSessionsInCall'), 'active call sessions');
		$reset = Shapes::order(Shapes::method($rooms, 'resetActiveSince'), [
			'BeforeCallEndedEvent' => 'new BeforeCallEndedEvent(',
			'update' => '$result = $this->resetActiveSinceInDatabaseOnly($room);',
			'lostRace' => "if (!\$result) {\n\t\t\t// Lost the race, someone else updated the database\n\t\t\treturn;",
			'CallEndedEvent' => 'new CallEndedEvent(',
		]);
		preg_match_all("/->set\\('(\\w+)', /", Shapes::method($rooms, 'resetActiveSinceInDatabaseOnly'), $cleared);
		Shapes::must($cleared[1] === ['active_since', 'call_flag', 'call_permissions'], 'cleared call columns');
		$ended = Shapes::method($activity, 'generateCallActivity');
		Shapes::must(str_contains($ended, "\$message = 'call_ended';") && str_contains($ended, '$this->chatManager->addSystemMessage(')
			&& str_contains($ended, "->setSubject('call', ["), 'call ended message and activity');
		return [
			'deletesSession' => true,
			'removesOnlySelfJoined' => true,
			'otherwiseResetsCall' => $skips,
			'activeCallSession' => 'in_call other than FLAG_DISCONNECTED, last_ping within Session::SESSION_TIMEOUT',
			'callReset' => $reset,
			'callResetClears' => $cleared[1],
			'callEnded' => ['systemMessage' => 'call_ended', 'activity' => 'call'],
		];
	}

	/**
	 * What the remaining listeners of the chain do: signaling per mode, the reference and resource caches, the public
	 * share listener (video verification rooms only), the recording and federation listeners of the call end, and the
	 * classified-room listener of Talk 25 that skips rooms bound to an object.
	 *
	 * @param array{signaling:string, references:string, resources:string, publicShare:string, recording:string, federation:string, classified:string} $sources
	 *        Signaling/Listener.php, Collaboration/Reference/ReferenceInvalidationListener.php, Collaboration/Resources/Listener.php,
	 *        PublicShareAuth/Listener.php, Recording/Listener.php, Federation/Proxy/TalkV1/Notifier/RoomModifiedListener.php and
	 *        Listener/ClassifiedRoomAutoDeleteListener.php ('' when the release has none)
	 * @return array<string, mixed>
	 * @throws RuntimeException when a shape is missing
	 */
	public static function listenerEffects(array $sources): array {
		['signaling' => $signaling, 'references' => $references, 'resources' => $resources, 'classified' => $classified] = $sources;
		Shapes::match('/if \(\$this->talkConfig->getSignalingMode\(\) === Config::SIGNALING_INTERNAL\) \{\s*\$this->handleInternalSignaling\(\$event\);\s*} else \{\s*\$this->handleExternalSignaling\(\$event\);/',
			Shapes::method($signaling, 'handle'), 'signaling mode');
		$internal = Shapes::matchArms(Shapes::method($signaling, 'handleInternalSignaling'));
		$external = Shapes::matchArms(Shapes::method($signaling, 'handleExternalSignaling'));
		$modes = [];
		foreach (['AttendeesAddedEvent', 'UserJoinedRoomEvent', 'BeforeSessionLeftRoomEvent', 'SessionLeftRoomEvent'] as $event) {
			$modes[$event] = ['internal' => $internal[$event] ?? null, 'external' => $external[$event] ?? null];
		}
		$references = Shapes::method($references, 'handle');
		Shapes::must(str_contains($references, '$event instanceof AttendeesAddedEvent') && str_contains($references, '$this->referenceManager->invalidateCache($event->getRoom()->getToken());'),
			'reference cache invalidation');
		$resources = Shapes::method($resources, 'handle');
		Shapes::must(str_contains($resources, '$event instanceof AttendeesAddedEvent') && str_contains($resources, '$this->resourceManager->invalidateAccessCacheForResource($resource);'),
			'resource access cache invalidation');
		foreach (['preventExtraUsersFromJoining', 'destroyRoomOnParticipantLeave'] as $guarded) {
			Shapes::match('/\{\s*if \(\$room->getObjectType\(\) !== Room::OBJECT_TYPE_VIDEO_VERIFICATION\) \{\s*return;/',
				Shapes::method($sources['publicShare'], $guarded), 'public share listener on video verification rooms only');
		}
		Shapes::match('/if \(\$callRecording !== Room::RECORDING_NONE && \$callRecording !== Room::RECORDING_FAILED\) \{\s*\$this->recordingService->stop\(\$event->getRoom\(\)\);/',
			Shapes::method($sources['recording'], 'endRecordingOnCallEnd'), 'recording stopped on call end');
		Shapes::match('/\$participants = \$this->participantService->getParticipantsByActorType\(\$event->getRoom\(\), Attendee::ACTOR_FEDERATED_USERS\);.*?'
			. '\$success = \$this->notifyCallEnded\(.*?if \(\$success === null\) \{\s*\$this->participantService->removeAttendee\(/s',
			Shapes::method($sources['federation'], 'handle'), 'federated attendees told of the call end');
		$skipsObjectRooms = null;
		if ($classified !== '') {
			Shapes::match("/if \\(!\\\$room->isClassified\\(\\)\\s*\\|\\| \\\$room->getObjectType\\(\\) !== ''\\) \\{\\s*return;/", Shapes::method($classified, 'handle'), 'classified rooms only');
			$skipsObjectRooms = true;
		}
		return [
			'signaling' => $modes,
			'AttendeesAddedEvent' => ['ReferenceInvalidationListener' => 'invalidateCache', 'ResourceListener' => 'invalidateAccessCacheForResource'],
			'PublicShareAuthListener' => 'video verification rooms only',
			'CallEndedEvent' => ['RecordingListener' => 'stops a running recording',
				'TalkV1RoomModifiedListener' => 'notifies federated attendees; a failed delivery removes that attendee'],
			'classifiedSkipsObjectRooms' => $skipsObjectRooms,
		];
	}
}
