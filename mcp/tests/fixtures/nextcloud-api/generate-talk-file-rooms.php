<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Fills tests/fixtures/nextcloud-api/talk-file-rooms.json: for each official Talk (spreed) release pinned there (URL and
 * SHA256, the same pins as the integration harness), what the file conversation tools rely on in the native chain:
 * - `fileRoute`: the GET /file/{fileId} route of FilesIntegrationController and whether it creates the room when the
 *   lookup misses (so it is never a read);
 * - `filesSwitch`, `routeChecksAccessibleNode`, `routeSharedPrecondition`: the app switch the route reads, the direct
 *   access check and the "shared with someone else or publicly" precondition it applies before the lookup;
 * - `createArguments` and `conversationName`: how the route creates the room and names it after the file;
 * - `lookup`: Manager::getRoomByObject() reads talk_rooms only (no write, no event), oldest room first;
 * - `accessibleNodeFilesOnly`: Util::getAnyNodeOfFileAccessibleByUser() keeps regular files only;
 * - `constants`: the Room and Participant values the chain compares with;
 * - `creation`: RoomService::createConversation() refuses a public room without password when passwords are forced,
 *   adds nobody without owner, and Manager::createRoom() inserts the room and dispatches RoomCreatedEvent;
 * - `listeners`: the listeners Application registers for the room, join, attendee and session events;
 * - `systemMessages`: the system messages the chain leaves (conversation created, user added in a file room);
 * - `join`: the order of ParticipantService::joinRoom(), the removal it runs when a listener cancels, what the Files
 *   listener checks and adds, and what addUsers() and UserJoinedRoomEvent mark as read;
 * - `leave`: ParticipantService::leaveRoomAsSession() deletes the session and removes only self-joined attendees.
 * A missing method, route, switch, step or listener stops the generator; every other fact is recorded as found, and
 * TalkFileRoomsContractTest checks the release pins and every recorded fact. The archives are checked against their
 * SHA256 first and only read as text, never executed or unpacked to disk.
 *
 * Usage: php -d memory_limit=1G tests/fixtures/nextcloud-api/generate-talk-file-rooms.php <archive directory>
 *
 * <archive directory> holds spreed-<version>.tar.gz of every release of the file.
 */

[, $archives] = $argv + [null, null];
if (!is_dir((string)$archives)) {
	fwrite(STDERR, "usage: php generate-talk-file-rooms.php <archive directory>\n");
	exit(2);
}
$file = __DIR__ . '/talk-file-rooms.json';
$releases = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

/**
 * Stops the generator unless the shape was found.
 *
 * @param bool $found whether the expected source shape matched
 * @param string $what the shape, for the message
 * @return void
 * @throws RuntimeException when the shape is missing
 */
$must = static function (bool $found, string $what): void {
	if (!$found) {
		throw new RuntimeException('Unknown Talk source shape: ' . $what);
	}
};

/**
 * The body of one method, from its signature to the closing brace at class indentation.
 *
 * @param string $source PHP source of the class
 * @param string $name method name
 * @return string the method source
 * @throws RuntimeException when the method is missing
 */
$method = static function (string $source, string $name) use ($must): string {
	$found = preg_match('/\n\t(?:#\[[^\n]*\n\t)*(?:public|protected|private) function ' . $name . '\(.*?\n\t}\n/s', $source, $match);
	$must($found === 1, $name . '()');
	return $match[0];
};

/**
 * The value of one constant of a class source, as an int or a string.
 *
 * @param string $source PHP source of the class
 * @param string $name constant name
 * @return int|string the value
 * @throws RuntimeException when the constant is missing
 */
$constant = static function (string $source, string $name) use ($must): int|string {
	$found = preg_match('/public const (?:\w+ )?' . $name . " = (?:(\\d+)|'([^']*)');/", $source, $match);
	$must($found === 1, 'const ' . $name);
	return ($match[2] ?? '') !== '' ? $match[2] : (int)$match[1];
};

/**
 * Positions of the given needles in a source, which must all exist and appear in that order.
 *
 * @param string $source source to search
 * @param array<string, string> $steps step name => exact source fragment
 * @return list<string> the step names, in source order
 * @throws RuntimeException when a step is missing or out of order
 */
$order = static function (string $source, array $steps) use ($must): array {
	$at = -1;
	foreach ($steps as $step => $needle) {
		$position = strpos($source, $needle);
		$must($position !== false && $position > $at, 'step ' . $step);
		$at = $position;
	}
	return array_keys($steps);
};

foreach ($releases as $version => $release) {
	$archive = $archives . '/spreed-' . $version . '.tar.gz';
	if (!is_file($archive) || hash_file('sha256', $archive) !== $release['sha256']) {
		throw new RuntimeException('Source SHA256 mismatch: ' . $archive);
	}
	$phar = new PharData($archive);
	if ((string)simplexml_load_string((string)$phar['spreed/appinfo/info.xml']->getContent())->version !== $version) {
		throw new RuntimeException('Source app version mismatch in ' . $archive);
	}
	/**
	 * One source file of the Talk app in the archive.
	 *
	 * @param string $path path under spreed/lib
	 * @return string the file content
	 */
	$read = static fn (string $path): string => (string)$phar['spreed/lib/' . $path]->getContent();
	$controller = $read('Controller/FilesIntegrationController.php');
	$manager = $read('Manager.php');
	$rooms = $read('Service/RoomService.php');
	$participants = $read('Service/ParticipantService.php');
	$listener = $read('Files/Listener.php');
	$util = $read('Files/Util.php');
	$room = $read('Room.php');
	$participant = $read('Participant.php');
	$application = $read('AppInfo/Application.php');
	$systemMessages = $read('Chat/SystemMessage/Listener.php');
	$notifications = $read('Notification/Listener.php');

	$route = $method($controller, 'getRoomByFileId');
	$must(preg_match("/#\\[ApiRoute\\(verb: '(\\w+)', url: '([^']+)', requirements: \\[[^\\]]*\\]\\)\\]\\s*public function getRoomByFileId\\(/", $controller, $attribute) === 1, 'getRoomByFileId route');
	$config = $read('Config.php');
	if (str_contains($route, "if (\$this->config->getAppValue('spreed', 'conversations_files', '1') !== '1') {")) {
		$switch = ['key' => 'conversations_files', 'default' => true, 'reader' => 'IConfig::getAppValue'];
	} else {
		$must(str_contains($route, 'if (!$this->appConfig->getAppValueBool(Config::CONVERSATIONS_FILES)) {')
			&& str_contains($config, "public const string CONVERSATIONS_FILES = 'conversations_files';")
			&& str_contains($read('ConfigLexicon.php'), 'new Entry(Config::CONVERSATIONS_FILES, ValueType::BOOL, true,'), 'route files switch');
		$switch = ['key' => 'conversations_files', 'default' => true, 'reader' => 'IAppConfig::getAppValueBool'];
	}
	$create = preg_match('/catch \(RoomNotFoundException\) \{\s*\$name = \$node->getName\(\);\s*\$name = \$this->roomService->prepareConversationName\(\$name\);'
		. '\s*\$room = \$this->roomService->createConversation\(\s*([^;]*?),?\s*\);/s', $route, $created);
	$must($create === 1, 'route creation');
	$lookup = $method($manager, 'getRoomByObject');
	$must(preg_match("/->from\\('talk_rooms', 'r'\\).*->orderBy\\('r\\.id', 'ASC'\\)/s", $lookup) === 1, 'getRoomByObject query');
	$creation = $method($rooms, 'createConversation');
	$createRoom = $method($manager, 'createRoom');
	$must(preg_match("/public const (?:string )?FORCE_PASSWORDS = 'force_passwords';|getAppValueBool\\('force_passwords'\\)/", $config) === 1, 'force_passwords');
	$accessible = $method($util, 'getAnyNodeOfFileAccessibleByUser');
	$join = $method($participants, 'joinRoom');
	$leave = $method($participants, 'leaveRoomAsSession');
	$addUsers = $method($participants, 'addUsers');
	$userAdded = $method($systemMessages, 'addSystemMessageUserAdded');

	preg_match_all('/registerEventListener\((\w+)::class, (\w+)::class\);/', $application, $registrations, PREG_SET_ORDER);
	$listeners = [];
	foreach (['RoomCreatedEvent', 'BeforeUserJoinedRoomEvent', 'AttendeesAddedEvent', 'UserJoinedRoomEvent', 'BeforeSessionLeftRoomEvent', 'SessionLeftRoomEvent'] as $event) {
		$listeners[$event] = array_values(array_map(static fn (array $one): string => $one[2],
			array_filter($registrations, static fn (array $one): bool => $one[1] === $event)));
		$must($listeners[$event] !== [], 'listeners of ' . $event);
	}

	$releases[$version]['fileRoute'] = [
		'verb' => $attribute[1],
		'url' => $attribute[2],
		'method' => 'getRoomByFileId',
		'createsWhenMissing' => true,
	];
	$releases[$version]['filesSwitch'] = $switch;
	$releases[$version]['routeChecksAccessibleNode'] = preg_match('/\$node = \$this->util->getAnyNodeOfFileAccessibleByUser\(\$fileId, \$currentUser->getUID\(\)\);\s*if \(\$node === null\) \{\s*throw new OCSNotFoundException/', $route) === 1;
	$releases[$version]['routeSharedPrecondition'] = preg_match('/\$users = \$this->util->getUsersWithAccessFile\(\$fileId, \$currentUser->getUID\(\)\);\s*if \(count\(\$users\) <= 1 && !\$this->util->canGuestsAccessFile\(\$fileId\)\) \{\s*throw new OCSNotFoundException/', $route) === 1;
	$releases[$version]['createArguments'] = array_map('trim', explode(',', preg_replace('/\s+/', ' ', $created[1])));
	$releases[$version]['conversationName'] = preg_match('/function prepareConversationName\(string \$objectName\): string \{\s*return (rtrim\(mb_substr\(ltrim\(\$objectName\), 0, 64\)\));/', $rooms, $name) === 1 ? $name[1] : null;
	$releases[$version]['lookup'] = [
		'table' => 'talk_rooms',
		'order' => 'r.id ASC',
		'writes' => preg_match('/->(?:insert|update|delete|executeStatement|dispatch\w*|setValue|set)\(/', $lookup) === 1,
		'missing' => preg_match('/if \(\$row === false\) \{\s*throw new RoomNotFoundException\(\);\s*}\s*if \(\$row\[\'token\'\] === null\) \{.*?throw new RoomNotFoundException\(\);/s', $lookup) === 1
			? ['no row', 'null token'] : null,
	];
	$releases[$version]['accessibleNodeFilesOnly'] = preg_match('/\$nodes = \$userFolder->getById\(\(int\)\$fileId\);\s*\$nodes = array_filter\(\$nodes, static fn \(Node \$node\) => \$node->getType\(\) === FileInfo::TYPE_FILE\);/', $accessible) === 1;
	$releases[$version]['constants'] = [
		'Room::TYPE_PUBLIC' => $constant($room, 'TYPE_PUBLIC'),
		'Room::OBJECT_TYPE_FILE' => $constant($room, 'OBJECT_TYPE_FILE'),
		'Participant::USER' => $constant($participant, 'USER'),
		'Participant::USER_SELF_JOINED' => $constant($participant, 'USER_SELF_JOINED'),
	];
	$releases[$version]['creation'] = [
		'publicNeedsPasswordWhenForced' => preg_match('/if \(\$type === Room::TYPE_PUBLIC && \$password === \'\' && \$this->config->isPasswordEnforced\(\)\) \{\s*throw new PasswordException/', $creation) === 1,
		'notListableWithoutPassword' => preg_match('/string \$password = \'\',\s*int \$readOnly = Room::READ_WRITE,\s*int \$listable = Room::LISTABLE_NONE,/', $creation) === 1,
		'fileObjectTypeAllowed' => preg_match('/if \(\$allowInternalTypes\) \{.*?\$objectTypes\[\] = Room::OBJECT_TYPE_FILE;/s', $creation) === 1,
		'ownerOnly' => preg_match('/if \(\$owner instanceof IUser\) \{\s*\$this->participantService->addUsers\(/', $creation) === 1
			&& substr_count($creation, '->addUsers(') === 1,
		'insertsRoomThenDispatches' => $order($createRoom, ['insert' => "->insert('talk_rooms')", 'execute' => '$insert->executeStatement();', 'RoomCreatedEvent' => 'new RoomCreatedEvent($room);']),
	];
	$releases[$version]['listeners'] = $listeners;
	$releases[$version]['systemMessages'] = [
		'RoomCreatedEvent' => preg_match("/sendSystemMessageAboutConversationCreated\\(RoomCreatedEvent \\\$event\\): void \\{.*?\\\$this->sendSystemMessage\\(\\\$event->getRoom\\(\\), '(\\w+)'\\);\\s*}/s", $systemMessages, $createdMessage) === 1 ? $createdMessage[1] : null,
		'fileRoomUserAdded' => preg_match('/\$userJoinedFileRoom = \$room->getObjectType\(\) === Room::OBJECT_TYPE_FILE && \$attendee->getParticipantType\(\) !== Participant::USER_SELF_JOINED;/', $userAdded) === 1
			&& preg_match("/'user_added',/", $userAdded) === 1 ? 'user_added' : null,
		'actorFromUserSession' => str_contains($method($systemMessages, 'sendSystemMessage'), '$user = $this->userSession->getUser();'),
	];
	$releases[$version]['join'] = [
		'order' => $order($join, [
			'BeforeUserJoinedRoomEvent' => 'new BeforeUserJoinedRoomEvent(',
			'cancel' => 'if ($event->getCancelJoin() === true) {',
			'findAttendee' => '$this->attendeeMapper->findByActor(',
			'createSession' => '$this->sessionService->createSessionForAttendee($attendee);',
			'UserJoinedRoomEvent' => 'new UserJoinedRoomEvent(',
		]),
		'cancelRemovesUser' => preg_match('/if \(\$event->getCancelJoin\(\) === true\) \{\s*\$this->removeUser\(\$room, \$user, AAttendeeRemovedEvent::REASON_LEFT\);\s*throw new UnauthorizedException/', $join) === 1,
		'filesListenerFileRoomsOnly' => substr_count($listener, "if (\$room->getObjectType() !== 'file') {\n\t\t\treturn;") === 3,
		'filesListenerDeniesWithoutNode' => preg_match('/\$node = \$this->util->getAnyNodeOfFileAccessibleByUser\(\$room->getObjectId\(\), \$userId\);\s*if \(\$node === null\) \{\s*throw new UnauthorizedException/', $listener) === 1,
		'filesListenerAddsWithoutType' => preg_match("/catch \\(ParticipantNotFoundException\\) \\{.*?->addUsers\\(\\\$room, \\[\\[\\s*'actorType' => Attendee::ACTOR_USERS,\\s*'actorId' => \\\$userId,\\s*'displayName' => [^\\n]+\\s*\\]\\]\\);/s", $listener) === 1,
		'filesListenerSkipsAttendees' => preg_match('/try \\{\\s*\\$this->participantService->getParticipant\\(\\$room, \\$userId, false\\);\\s*\\} catch \\(ParticipantNotFoundException\\) \\{/', $listener) === 1,
		'addUsersDefaultType' => str_contains($addUsers, "\$attendee->setParticipantType(\$participant['participantType'] ?? Participant::USER);") ? 'Participant::USER' : null,
		'addUsersLastRead' => preg_match('/if \(\$room->getLastMessage\(\) instanceof IComment\) \{\s*\$lastMessage = \(int\)\$room->getLastMessage\(\)->getId\(\);/', $addUsers) === 1
			&& str_contains($addUsers, "\$attendee->setLastReadMessage(\$participant['lastReadMessage'] ?? \$lastMessage);") ? 'room last message' : null,
		'invitationSkipsFileRooms' => preg_match('/function generateInvitation\(Room \$room, array \$attendees\): void \{.*?if \(\$room->getObjectType\(\) === Room::OBJECT_TYPE_FILE\) \{\s*return;/s', $notifications) === 1,
		'activitySkipsSelf' => preg_match('/function generateInvitationActivity\\(.*?if \\(\\$actorId === \\$attendee->getActorId\\(\\)\\) \\{\\s*\\/\\/ No activity for self-joining and the creator\\s*continue;/s', $read('Activity/Listener.php')) === 1,
		'joinedMarksRead' => preg_match('/function handleUserJoinedRoomEvent\(UserJoinedRoomEvent \$event\): void \{\s*\$this->(markInvitationRead)\([^;]*;\s*\$this->(markReactionNotificationsRead)\(/', $notifications, $marks) === 1
			? [$marks[1], $marks[2]] : null,
	];
	$releases[$version]['leave'] = [
		'deletesSession' => preg_match('/if \(\$session instanceof Session\) \{.*?\$this->sessionMapper->delete\(\$session\);\s*} else \{\s*\$this->sessionMapper->deleteByAttendeeId\(/s', $leave) === 1,
		'removesOnlySelfJoined' => preg_match('/if \(\$participant->getAttendee\(\)->getParticipantType\(\) === Participant::USER_SELF_JOINED\s*&& empty\(\$this->sessionMapper->findByAttendeeId\(\$participant->getAttendee\(\)->getId\(\)\)\)\) \{.*?\$this->removeUser\(\$room, \$user, AAttendeeRemovedEvent::REASON_LEFT\);/s', $leave) === 1
			&& substr_count($leave, '->removeUser(') === 1,
	];
}
file_put_contents($file, json_encode($releases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'Read the file conversation chain of Talk ' . implode(', ', array_keys($releases)) . "\n";
