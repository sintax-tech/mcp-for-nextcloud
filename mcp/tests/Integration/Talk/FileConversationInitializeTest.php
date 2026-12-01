<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\PolicyCellSnapshot;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\Server;

/**
 * talk_initialize_file_conversation over the real Talk of the cell (24.0.6 on Nextcloud 34, 25.0.6 on 35).
 *
 * Alice's file shared with Bob gets its room only from the confirmed call: the plan leaves Alice's whole Talk state as
 * it was; the confirmation creates exactly one public room bound to the file, named after it, without password and
 * without any attendee, whose only message is Talk's "conversation created" in Alice's name; no token is answered and
 * a second confirmation is refused. A file shared with nobody, a share revoked between plan and confirmation, file
 * conversations turned off, a forced password and a missing talk.file.initialize grant create nothing.
 */
final class FileConversationInitializeTest extends IntegrationTestCase {
	use FileChatScene;

	/** The tool under test. */
	private const TOOL = 'talk_initialize_file_conversation';

	/** Talk settings the run changes, removed again afterwards. */
	private const SETTINGS = ['conversations_files', 'force_passwords'];

	/** Raw policy cells the run changes, written back afterwards. */
	private ?PolicyCellSnapshot $policy = null;

	/** Folder of Alice holding the run's files. */
	private Folder $folder;

	/** @var array<string, bool> Talk settings present before the run, by key */
	private array $settings = [];

	/** @return void Talk on, admission, files.read and talk.file.initialize for Alice and Bob, a fresh folder */
	protected function setUp(): void {
		parent::setUp();
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'spreed')) {
			$this->markTestSkipped('The Talk app is not enabled in this cell; see provision.log in its artifact');
		}
		$appConfig = Server::get(IAppConfig::class);
		foreach (self::SETTINGS as $key) {
			$this->assertFalse($appConfig->hasKey('spreed', $key), "spreed $key starts at its default");
		}
		$grants = [['files', 'read'], ['talk', 'file.initialize']];
		$this->policy = PolicyCellSnapshot::capture([Fixtures::ALICE, Fixtures::BOB], $grants);
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([Fixtures::ALICE, Fixtures::BOB] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach ($grants as [$module, $operation]) {
				$policy->setGrant($uid, $module, $operation, true);
			}
		}
		$this->folder = Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE)->newFolder('mcp-tk3a-' . bin2hex(random_bytes(4)));
	}

	/** @return void Talk settings, policy cells, then shares, then the parent cleanup, each one even when an earlier one fails */
	protected function tearDown(): void {
		try {
			foreach (self::SETTINGS as $key) {
				Server::get(IAppConfig::class)->deleteKey('spreed', $key);
			}
		} finally {
			try {
				$this->policy?->restore();
			} finally {
				try {
					$this->removeShares();
				} finally {
					parent::tearDown();
				}
			}
		}
	}

	/** @return void the plan changes nothing; the confirmation creates the one room of the file, the way Files does */
	public function testThePlanChangesNothingAndTheConfirmationCreatesTheRoomOfTheFile(): void {
		$file = $this->folder->newFile('initialize.md', 'initialize');
		$this->share($file);
		$path = '/' . $this->folder->getName() . '/initialize.md';
		$client = $this->client(Fixtures::ALICE);
		$state = new FileConversationState($this->official(), Fixtures::ALICE);
		$before = $state->read((int)$file->getId(), null);

		$plan = $client->tool(self::TOOL, ['path' => $path]);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$this->assertSame('initialize.md', $plan->structured()['draft']['name'] ?? null, $plan->describe());
		$this->assertSame($before, $state->read((int)$file->getId(), null), 'the plan changes nothing of Alice');

		$created = $client->write(self::TOOL, ['path' => $path]);
		$this->assertTrue($created->ok(), $created->describe());
		$this->assertSame('created', $created->json()['status'] ?? null, $created->describe());
		$this->assertSame(['name' => 'initialize.md', 'participant' => false], $created->json()['conversation'] ?? null, $created->describe());

		$rooms = $this->roomsOf($file);
		$this->assertCount(1, $rooms, 'one room is bound to the file');
		[$room] = $rooms;
		$this->assertSame(['type' => '3', 'name' => 'initialize.md', 'object_type' => 'file', 'object_id' => (string)$file->getId(), 'password' => ''],
			self::columns($room, ['type', 'name', 'object_type', 'object_id', 'password']), 'a public room of the file, as Files creates it');
		$this->assertStringNotContainsString($room['token'], $created->raw, 'no token before Alice takes part');
		$this->assertSame([], $this->attendeesOf((int)$room['id']), 'nobody is added to the room');
		$messages = (new FileConversationState($this->official(), Fixtures::ALICE))->read(0, $room['token'])['messages'];
		$this->assertCount(1, $messages);
		$this->assertSame(['verb' => 'system', 'actor_type' => 'users', 'actor_id' => Fixtures::ALICE],
			self::columns($messages[0], ['verb', 'actor_type', 'actor_id']));
		$this->assertSame('conversation_created', json_decode((string)$messages[0]['message'], true)['message'] ?? null);

		$again = $client->write(self::TOOL, ['path' => $path]);
		$this->assertStringContainsString('the file already has a Talk conversation', $again->raw, $again->describe());
		$this->assertStringNotContainsString($room['token'], $again->raw);
		$this->assertCount(1, $this->roomsOf($file), 'a second confirmation creates nothing');
	}

	/** @return void a file shared with nobody gets no room */
	public function testAFileSharedWithNobodyIsRefused(): void {
		$file = $this->folder->newFile('alone.md', 'alone');
		$this->assertNothingCreated($file, [$this->client(Fixtures::ALICE)->write(self::TOOL, ['path' => '/' . $this->folder->getName() . '/alone.md'])],
			'Talk starts a conversation only for a file shared with someone else');
	}

	/** @return void after a valid plan of Bob, revoking his share refuses the confirmation like a missing file */
	public function testARevokedShareBetweenPlanAndConfirmationRefuses(): void {
		$file = $this->folder->newFile('revoked.md', 'revoked');
		$share = $this->share($file);
		$bob = $this->client(Fixtures::BOB);
		$plan = $bob->tool(self::TOOL, ['path' => '/revoked.md']);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());

		$this->revoke($share);

		$this->assertNothingCreated($file, [$bob->write(self::TOOL, ['path' => '/revoked.md'])], 'file not found or not accessible');
	}

	/** @return void with Talk's conversations on files turned off, or a password forced on public rooms, nothing is created */
	public function testTalkSettingsThatForbidTheRoomAreRespected(): void {
		$file = $this->folder->newFile('settings.md', 'settings');
		$this->share($file);
		$path = '/' . $this->folder->getName() . '/settings.md';
		$appConfig = Server::get(IAppConfig::class);

		$appConfig->setValueBool('spreed', 'conversations_files', false);
		$this->assertNothingCreated($file, [$this->client(Fixtures::ALICE)->write(self::TOOL, ['path' => $path])],
			'conversations on files are turned off in Talk on this server');
		$appConfig->deleteKey('spreed', 'conversations_files');

		$appConfig->setValueBool('spreed', 'force_passwords', true);
		$this->assertNothingCreated($file, [$this->client(Fixtures::ALICE)->write(self::TOOL, ['path' => $path])],
			'Talk requires a password for public conversations on this server, so it cannot start the conversation of a file');
	}

	/** @return void without talk.file.initialize the tool is unknown to Alice, whatever she holds of Talk and Files */
	public function testWithoutTheGrantTheToolIsUnknown(): void {
		$file = $this->folder->newFile('grant.md', 'grant');
		$this->share($file);
		Server::get(GrantPolicy::class)->setGrant(Fixtures::ALICE, 'talk', 'file.initialize', false);
		$reply = $this->client(Fixtures::ALICE)->write(self::TOOL, ['path' => '/' . $this->folder->getName() . '/grant.md']);
		$this->assertFalse($reply->ok(), $reply->describe());
		$this->assertSame('Unknown tool', $reply->body['error']['message'] ?? null, $reply->describe());
		$this->assertSame([], $this->roomsOf($file));
	}

	/**
	 * @param array<string, string|null> $row a database row
	 * @param list<string> $columns the columns to keep
	 * @return array<string, string|null> those columns, in the order asked, whatever the order of the table
	 */
	private static function columns(array $row, array $columns): array {
		return array_combine($columns, array_map(static fn (string $column): ?string => $row[$column] ?? null, $columns));
	}

	/**
	 * @param File $file the file
	 * @param list<ToolReply> $replies the refused calls
	 * @param string $refusal the refusal each one gives
	 * @return void no room of the file exists afterwards
	 */
	private function assertNothingCreated(File $file, array $replies, string $refusal): void {
		foreach ($replies as $reply) {
			$this->assertStringContainsString($refusal, $reply->raw, $reply->describe());
		}
		$this->assertSame([], $this->roomsOf($file), 'no room of the file');
	}

	/**
	 * @param File $file the file
	 * @return list<array<string, string|null>> the talk_rooms rows bound to it, whole, oldest first
	 */
	private function roomsOf(File $file): array {
		$query = $this->official()->getQueryBuilder();
		$query->select('*')->from('talk_rooms')
			->where($query->expr()->eq('object_type', $query->createNamedParameter('file')))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter((string)$file->getId())))->orderBy('id');
		return $this->rows($query);
	}

	/**
	 * @param int $roomId the room
	 * @return list<array<string, string|null>> its attendee rows, whole
	 */
	private function attendeesOf(int $roomId): array {
		$query = $this->official()->getQueryBuilder();
		$query->select('*')->from('talk_attendees')
			->where($query->expr()->eq('room_id', $query->createNamedParameter($roomId, IQueryBuilder::PARAM_INT)))->orderBy('id');
		return $this->rows($query);
	}

	/**
	 * @param IQueryBuilder $query a select
	 * @return list<array<string, string|null>> its rows, every value as text
	 */
	private function rows(IQueryBuilder $query): array {
		$result = $query->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = array_map(static fn ($value): ?string => $value === null ? null : (string)$value, $row);
		}
		$result->closeCursor();
		return $rows;
	}
}
