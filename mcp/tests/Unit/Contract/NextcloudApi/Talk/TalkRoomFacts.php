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
 * Facts of the Talk sources about finding and creating the room of a file: the creating GET /file route, the
 * read-only lookup, the Files\Util checks the route applies and the creation with its effects. Each reader takes the
 * source text of the Talk files it names (paths under spreed/lib) and throws when an expected shape is missing.
 */
final class TalkRoomFacts {
	/** Not instantiable: static readers only. */
	private function __construct() {
	}

	/**
	 * FilesIntegrationController::getRoomByFileId(): its route, the files switch, the checks before the lookup, and the
	 * creation it runs when the lookup misses.
	 *
	 * @param string $controller Controller/FilesIntegrationController.php
	 * @param string $config Config.php
	 * @param string $lexicon ConfigLexicon.php, or '' when the release has none
	 * @return array<string, mixed> fileRoute, filesSwitch, routeChecksAccessibleNode, routeSharedPrecondition, createArguments
	 * @throws RuntimeException when a shape is missing
	 */
	public static function route(string $controller, string $config, string $lexicon): array {
		$attribute = Shapes::match("/#\\[ApiRoute\\(verb: '(\\w+)', url: '([^']+)', requirements: \\[[^\\]]*\\]\\)\\]\\s*public function getRoomByFileId\\(/",
			$controller, 'getRoomByFileId route');
		$route = Shapes::method($controller, 'getRoomByFileId');
		if (str_contains($route, "if (\$this->config->getAppValue('spreed', 'conversations_files', '1') !== '1') {")) {
			$switch = ['key' => 'conversations_files', 'default' => true, 'reader' => 'IConfig::getAppValue'];
		} else {
			Shapes::must(str_contains($route, 'if (!$this->appConfig->getAppValueBool(Config::CONVERSATIONS_FILES)) {')
				&& str_contains($config, "public const string CONVERSATIONS_FILES = 'conversations_files';")
				&& str_contains($lexicon, 'new Entry(Config::CONVERSATIONS_FILES, ValueType::BOOL, true,'), 'route files switch');
			$switch = ['key' => 'conversations_files', 'default' => true, 'reader' => 'IAppConfig::getAppValueBool'];
		}
		Shapes::match('/\$node = \$this->util->getAnyNodeOfFileAccessibleByUser\(\$fileId, \$currentUser->getUID\(\)\);\s*if \(\$node === null\) \{\s*throw new OCSNotFoundException/',
			$route, 'route accessible node');
		Shapes::match('/\$users = \$this->util->getUsersWithAccessFile\(\$fileId, \$currentUser->getUID\(\)\);\s*if \(count\(\$users\) <= 1 && !\$this->util->canGuestsAccessFile\(\$fileId\)\) \{\s*throw new OCSNotFoundException/',
			$route, 'route shared precondition');
		$created = Shapes::match('/catch \(RoomNotFoundException\) \{\s*\$name = \$node->getName\(\);\s*\$name = \$this->roomService->prepareConversationName\(\$name\);'
			. '\s*\$room = \$this->roomService->createConversation\(\s*([^;]*?),?\s*\);/s', $route, 'route creation');
		return [
			'fileRoute' => ['verb' => $attribute[1], 'url' => $attribute[2], 'method' => 'getRoomByFileId', 'createsWhenMissing' => true],
			'filesSwitch' => $switch,
			'routeChecksAccessibleNode' => true,
			'routeSharedPrecondition' => true,
			'createArguments' => array_map('trim', explode(',', (string)preg_replace('/\s+/', ' ', $created[1]))),
		];
	}

	/**
	 * Manager::getRoomByObject(): the table, the order, the misses, and whether its body writes or dispatches.
	 *
	 * @param string $manager Manager.php
	 * @return array{table:string, order:string, writes:bool, missing:list<string>}
	 * @throws RuntimeException when a shape is missing
	 */
	public static function lookup(string $manager): array {
		$lookup = Shapes::method($manager, 'getRoomByObject');
		Shapes::match("/->from\\('talk_rooms', 'r'\\).*->orderBy\\('r\\.id', 'ASC'\\)/s", $lookup, 'getRoomByObject query');
		Shapes::match('/if \(\$row === false\) \{\s*throw new RoomNotFoundException\(\);\s*}\s*if \(\$row\[\'token\'\] === null\) \{.*?throw new RoomNotFoundException\(\);/s',
			$lookup, 'getRoomByObject misses');
		return [
			'table' => 'talk_rooms',
			'order' => 'r.id ASC',
			'writes' => preg_match('/->(?:insert|update|delete|executeStatement|dispatch\w*|setValue|set)\(/', $lookup) === 1,
			'missing' => ['no row', 'null token'],
		];
	}

	/**
	 * The Files\Util methods the route and the Files listener consume, with their parameters, and whether the
	 * accessible node is a regular file of the user's own folder.
	 *
	 * @param string $util Files/Util.php
	 * @return array{methods:array<string, string>, accessibleNodeFilesOnly:bool}
	 * @throws RuntimeException when a method or the file filter is missing
	 */
	public static function util(string $util): array {
		$methods = [];
		foreach (['getUsersWithAccessFile', 'canGuestsAccessFile', 'getAnyNodeOfFileAccessibleByUser'] as $name) {
			$methods[$name] = Shapes::parameters($util, $name);
		}
		Shapes::match('/\$nodes = \$userFolder->getById\(\(int\)\$fileId\);\s*\$nodes = array_filter\(\$nodes, static fn \(Node \$node\) => \$node->getType\(\) === FileInfo::TYPE_FILE\);/',
			Shapes::method($util, 'getAnyNodeOfFileAccessibleByUser'), 'accessible node file filter');
		return ['methods' => $methods, 'accessibleNodeFilesOnly' => true];
	}

	/**
	 * RoomService::createConversation() and Manager::createRoom() for a file room: name, defaults, refusals, owner and
	 * the order of insert and RoomCreatedEvent.
	 *
	 * @param string $rooms Service/RoomService.php
	 * @param string $manager Manager.php
	 * @param string $config Config.php
	 * @return array{conversationName:string, creation:array<string, mixed>}
	 * @throws RuntimeException when a shape is missing
	 */
	public static function creation(string $rooms, string $manager, string $config): array {
		$name = Shapes::match('/function prepareConversationName\(string \$objectName\): string \{\s*return (rtrim\(mb_substr\(ltrim\(\$objectName\), 0, 64\)\));/',
			$rooms, 'prepareConversationName');
		$creation = Shapes::method($rooms, 'createConversation');
		Shapes::match("/public const (?:string )?FORCE_PASSWORDS = 'force_passwords';|getAppValueBool\\('force_passwords'\\)/", $config, 'force_passwords');
		Shapes::match('/if \(\$type === Room::TYPE_PUBLIC && \$password === \'\' && \$this->config->isPasswordEnforced\(\)\) \{\s*throw new PasswordException/',
			$creation, 'forced password refusal');
		Shapes::match('/string \$password = \'\',\s*int \$readOnly = Room::READ_WRITE,\s*int \$listable = Room::LISTABLE_NONE,/', $creation, 'creation defaults');
		Shapes::match('/if \(\$allowInternalTypes\) \{.*?\$objectTypes\[\] = Room::OBJECT_TYPE_FILE;/s', $creation, 'file object type');
		Shapes::match('/if \(\$owner instanceof IUser\) \{\s*\$this->participantService->addUsers\(/', $creation, 'owner attendee');
		Shapes::must(substr_count($creation, '->addUsers(') === 1, 'single addUsers in createConversation');
		$order = Shapes::order(Shapes::method($manager, 'createRoom'),
			['insert' => "->insert('talk_rooms')", 'execute' => '$insert->executeStatement();', 'RoomCreatedEvent' => 'new RoomCreatedEvent($room);']);
		return [
			'conversationName' => $name[1],
			'creation' => [
				'publicNeedsPasswordWhenForced' => true,
				'notListableWithoutPassword' => true,
				'fileObjectTypeAllowed' => true,
				'ownerOnly' => true,
				'insertsRoomThenDispatches' => $order,
			],
		];
	}

	/**
	 * The Room and Participant values the chain compares with.
	 *
	 * @param string $room Room.php
	 * @param string $participant Participant.php
	 * @return array<string, int|string>
	 * @throws RuntimeException when a constant is missing
	 */
	public static function constants(string $room, string $participant): array {
		return [
			'Room::TYPE_PUBLIC' => Shapes::constant($room, 'TYPE_PUBLIC'),
			'Room::OBJECT_TYPE_FILE' => Shapes::constant($room, 'OBJECT_TYPE_FILE'),
			'Participant::USER' => Shapes::constant($participant, 'USER'),
			'Participant::USER_SELF_JOINED' => Shapes::constant($participant, 'USER_SELF_JOINED'),
			'Participant::FLAG_DISCONNECTED' => Shapes::constant($participant, 'FLAG_DISCONNECTED'),
		];
	}
}
