<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Activity;

use OCA\Mcp\Access\Grants\{GrantCatalog, GrantPolicy};
use OCA\Mcp\Mcp\Activity\{ActivityEventLink, ActivityReference, WriteActivity, WriteActivitySetting};
use OCA\Mcp\Mcp\Tools\Results\{ToolResult, UncertainWriteFailure};
use OCA\Mcp\Mcp\Tools\{ToolModule, ToolRegistry, WriteRecords};
use OCA\Mcp\Tests\Integration\Forms\OAuthFormsFixture;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{AdminWebSession, Credential, Http, LoginFactory, McpClient, NativeAppConfigSnapshot, ToolReply};
use OCA\Mcp\Tests\Integration\Tables\OAuthTablesFixture;
use OCP\App\IAppManager;
use OCP\{IAppConfig, IConfig, IDBConnection, IUser, IUserManager, Server};
use Psr\Log\LoggerInterface;

/** MCP writes in the real Activity app: opt-in, one event per write, only for the actor, and without private text. */
final class WriteActivityHttpTest extends IntegrationTestCase {
	use AdminWebSession;
	use WriteActivityAppTargets;

	/** Text present in everything the test writes, and forbidden in every event. */
	private const PRIVATE = 'Segredo';
	private const MODULES = ['deck', 'forms', 'tables', 'files', 'notes', 'calendar'];

	/** @var list<IUser> disposable accounts */
	private array $actors = [];
	private ?NativeAppConfigSnapshot $settings = null;
	private ?OAuthFormsFixture $forms = null;
	private ?OAuthTablesFixture $tables = null;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new NativeAppConfigSnapshot(Server::get(IAppConfig::class), Server::get(IConfig::class), 'mcp');
	}

	protected function tearDown(): void {
		try {
			$this->forms?->close(null);
			$this->tables?->close(null);
		} finally {
			foreach ($this->actors as $actor) {
				$actor->delete();
			}
			Server::get(IAppConfig::class)->clearCache();
			$this->settings?->restore();
			parent::tearDown();
		}
	}

	/** The whole path of a person: the administrator turns it on, each app gains one line, and nothing else is told. */
	public function testEachWriteIsOneEventOfItsActorOnlyWhileTheSwitchIsOn(): void {
		$actor = $this->actor();
		$other = $this->actor();
		$client = new McpClient(LoginFactory::basic($actor));
		$feed = LoginFactory::basic($actor);
		$this->forms = new OAuthFormsFixture([$actor]);
		$this->tables = new OAuthTablesFixture([$actor]);
		Server::get(IAppConfig::class)->deleteKey('mcp', WriteActivitySetting::CONFIG_KEY);

		$this->write($client, 'files_create', ['path' => '/' . self::PRIVATE . ' off.md', 'content' => self::PRIVATE]);
		self::assertSame([], $this->events($feed), 'off by default');

		$this->turn(true);
		$written = [
			['deck_create_board', ['title' => self::PRIVATE . ' board'], 'Criar quadro no Deck'],
			['forms_create_form', ['title' => self::PRIVATE . ' form'], 'Criar um formulário'],
			['tables_create_table', ['title' => self::PRIVATE . ' table'], 'Criar tabela'],
			['files_create', ['path' => '/' . self::PRIVATE . '.md', 'content' => self::PRIVATE], 'Criar arquivo de texto'],
			['notes_create', ['title' => self::PRIVATE . ' note', 'content' => self::PRIVATE], 'Criar nota'],
		];
		foreach ($written as $position => [$tool, $arguments, $title]) {
			$this->write($client, $tool, $arguments);
			$events = $this->events($feed);
			self::assertCount($position + 1, $events, $tool);
			self::assertStringStartsWith('Você usou o MCP for Cloud: ' . $title, $events[0]['subject'], $tool);
			self::assertSame($actor, $events[0]['user']);
		}

		// Reads, plans, refusals, invalid arguments and an outdated plan.
		$count = count($written);
		$file = ['path' => '/' . self::PRIVATE . '.md', 'content' => 'other'];
		self::assertTrue($client->tool('deck_list_boards')->ok());
		self::assertTrue($client->tool('files_read', ['path' => $file['path']])->ok());
		self::assertTrue($client->tool('files_edit', $file)->structured()['requiresConfirmation']);
		self::assertFalse($client->tool('files_edit', ['path' => '/missing.md', 'content' => 'x', 'confirm' => true])->ok());
		self::assertFalse($client->tool('deck_create_board', ['title' => '', 'confirm' => true])->ok());
		$outdated = $client->tool('files_edit', $file + ['confirm' => true, 'plan_state' => 'outdated']);
		self::assertStringNotContainsString('"etag"', $outdated->text(), $outdated->describe());
		self::assertStringContainsString(self::PRIVATE, $client->tool('files_read', ['path' => $file['path']])->text(), 'nothing was edited');
		self::assertCount($count, $this->events($feed));

		$rows = $this->rows('activity', 'app');
		self::assertCount($count, $rows);
		self::assertSame([$actor], array_values(array_unique(array_column($rows, 'affecteduser'))));
		self::assertStringNotContainsStringIgnoringCase(self::PRIVATE, json_encode([$rows, $this->events($feed)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		self::assertSame([], $this->events(LoginFactory::basic($other)), 'nobody else sees them');
		self::assertSame([], $this->rows('activity_mq', 'amq_appid'), 'no email is queued');
		self::assertSame([], array_values(array_filter($this->rows('notifications', 'app', 'activity'),
			static fn (array $row): bool => $row['user'] === $actor)), 'no notification');
		self::assertSame([], $this->rows('notifications', 'app'));

		$this->turn(false);
		$this->write($client, 'files_create', ['path' => '/' . self::PRIVATE . ' again.md', 'content' => 'x']);
		self::assertCount($count, $this->events($feed), 'off again');
	}

	/** Activity rechecks the object after native deletion or revocation of a collaboration. */
	public function testFileAndFormLinksDisappearWhenNativeAccessIsLost(): void {
		$actor = $this->actor();
		$owner = $this->actor();
		$reader = LoginFactory::basic($actor);
		$client = new McpClient($reader);
		$this->forms = new OAuthFormsFixture([$actor, $owner]);
		$this->turn(true);

		self::assertInstanceOf(ActivityEventLink::class, Server::get(ActivityEventLink::class));
		$file = $this->write($client, 'files_create', ['path' => '/activity-reference.md', 'content' => self::PRIVATE])->json();
		$parameters = json_decode($this->rows('activity', 'app')[0]['subjectparams'], true, flags: JSON_THROW_ON_ERROR);
		self::assertTrue(isset($parameters[ActivityReference::PARAMETER]), 'Files reference was sealed at publication');
		$headers = ['Authorization: ' . $reader->authorization()];
		$fileEvent = $this->events($reader)[0];
		self::assertTrue(str_ends_with((string)parse_url($fileEvent['link'], PHP_URL_PATH), '/f/' . $file['fileId']), 'Activity uses the native Files route');
		$dav = Http::BASE . '/remote.php/dav/files/' . rawurlencode($actor) . '/activity-reference.md';
		self::assertSame(200, Http::request('GET', $dav, $headers)['status']);
		self::assertSame(204, Http::request('DELETE', $dav, $headers)['status']);
		self::assertSame(404, Http::request('GET', $dav, $headers)['status']);
		$this->assertOnlyLinkDisappeared($fileEvent, $this->events($reader)[0]);

		$created = $this->forms->api($owner, 'POST', 'forms');
		$id = $created['id'];
		$share = $this->forms->api($owner, 'POST', "forms/$id/shares",
			['shareType' => 0, 'shareWith' => $actor, 'permissions' => ['submit', 'edit']]);
		$this->forms->api($owner, 'PATCH', "forms/$id", ['keyValuePairs' => ['lockedUntil' => null]]);
		$this->write($client, 'forms_add_question', ['form_id' => $id, 'type' => 'short', 'text' => 'Activity question'], shared: true);
		$formEvent = $this->events($reader)[0];
		self::assertTrue(str_ends_with((string)parse_url($formEvent['link'], PHP_URL_PATH), '/apps/forms/' . $created['hash'] . '/edit'),
			'Activity uses the authenticated Forms editor route');
		$native = Http::BASE . '/ocs/v2.php/apps/forms/api/v3/forms/' . $id;
		$headers = [...$headers, 'OCS-APIRequest: true', 'Accept: application/json'];
		self::assertSame(200, Http::request('GET', $native, $headers)['status']);
		$this->forms->api($actor, 'PATCH', "forms/$id", ['keyValuePairs' => ['lockedUntil' => null]]);
		$this->forms->api($owner, 'DELETE', "forms/$id/shares/" . $share['id']);
		self::assertContains(Http::request('GET', $native, $headers)['status'], [403, 404]);
		$this->assertOnlyLinkDisappeared($formEvent, $this->events($reader)[0]);
		foreach ($this->rows('activity', 'app') as $row) {
			self::assertSame(0, (int)$row['object_id']);
			self::assertSame('', $row['file']);
			self::assertSame('', $row['link']);
		}
	}

	/** @param array $before Original event. @param array $after Event after losing access. @return void */
	private function assertOnlyLinkDisappeared(array $before, array $after): void {
		self::assertTrue($after['link'] === '', 'Activity removed the link');
		unset($before['link'], $after['link']);
		self::assertSame($before, $after);
	}

	/** A reservation and an unexpected failure say so in the feed, through the real publisher and provider. */
	public function testAPartialWriteIsShownAsIncomplete(): void {
		$actor = $this->actor();
		$this->turn(true);
		Server::get(IAppConfig::class)->clearCache();
		Server::get(IAppManager::class)->loadApp('activity');
		foreach ([
			static fn (): array => ToolResult::json(['path' => self::PRIVATE, 'partial' => true]),
			static fn () => throw new UncertainWriteFailure(self::PRIVATE),
			static fn () => throw new \RuntimeException(self::PRIVATE),
		] as $effect) {
			$this->registry($effect)->call('files_edit', ['confirm' => true], $actor);
		}
		$events = $this->events(LoginFactory::basic($actor));
		self::assertCount(3, $events);
		foreach ($events as $event) {
			self::assertStringEndsWith('mas o resultado ficou incompleto. Confira.', $event['subject']);
		}
		self::assertStringNotContainsString(self::PRIVATE, json_encode($this->rows('activity', 'app'), JSON_THROW_ON_ERROR));
	}

	public function testWritesWorkWithActivityDisabled(): void {
		$actor = $this->actor();
		$client = new McpClient(LoginFactory::basic($actor));
		$this->turn(true);
		$apps = Server::get(IAppManager::class);
		$apps->disableApp('activity');
		try {
			$feed = LoginFactory::basic($actor);
			for ($i = 0; $i < 40 && in_array($this->feed($feed)['status'], [200, 304], true); $i++) {
				usleep(250000);
			}
			$this->write($client, 'files_create', ['path' => '/plain.md', 'content' => 'x']);
			self::assertSame([], $this->rows('activity', 'app'));
		} finally {
			$apps->enableApp('activity');
		}
	}

	/** @return string account that reads Brazilian Portuguese and may use every tool of the tested apps */
	private function actor(): string {
		$uid = 'mcp-it-gen-' . bin2hex(random_bytes(6));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		$this->actors[] = $user;
		Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'pt_BR');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		foreach (self::MODULES as $module) {
			foreach (GrantCatalog::CATALOG[$module] as $operation) {
				$policy->setGrant($uid, $module, $operation, true);
			}
		}
		return $uid;
	}

	/** Plans, then confirms with the state of the plan, as a client does. */
	private function write(McpClient $client, string $tool, array $arguments, bool $shared = false): ToolReply {
		$plan = $client->tool($tool, $arguments);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $tool . ': ' . $plan->describe());
		$state = isset($plan->structured()['plan_state']) ? ['plan_state' => $plan->structured()['plan_state']] : [];
		$reply = $client->tool($tool, $arguments + ['confirm' => true] + $state + ($shared ? ['confirm_shared' => true] : []));
		self::assertTrue($reply->ok(), $tool . ': ' . $reply->describe());
		self::assertArrayNotHasKey('requiresConfirmation', $reply->structured(), $tool);
		return $reply;
	}

	/** Uses the switch of the admin page, over its own route. */
	private function turn(bool $enabled): void {
		$reply = Http::request('PUT', Http::BASE . '/index.php/apps/mcp/api/write-activity',
			[...$this->adminSession(), 'Content-Type: application/json', 'Accept: application/json'], json_encode(['enabled' => $enabled]));
		self::assertSame(200, $reply['status'], $reply['body']);
		self::assertSame(['enabled' => $enabled], json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR));
	}

	/** @return array{status:int, headers:string, body:string} the filter of the MCP writes, read through the Activity API */
	private function feed(Credential $reader): array {
		return Http::request('GET', Http::BASE . '/ocs/v2.php/apps/activity/api/v2/activity/' . WriteActivity::TYPE . '?format=json',
			['Authorization: ' . $reader->authorization(), 'Accept: application/json', 'OCS-APIRequest: true']);
	}

	/** @return list<array<string, mixed>> events the account sees, newest first; Activity answers 304 to an empty feed */
	private function events(Credential $reader): array {
		$reply = $this->feed($reader);
		if ($reply['status'] === 304) {
			return [];
		}
		self::assertSame(200, $reply['status'], $reply['body']);
		return json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR)['ocs']['data'];
	}

	/** @return list<array<string, mixed>> stored rows of the app, read only as evidence */
	private function rows(string $table, string $column, string $app = WriteActivity::APP): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from($table)->where($query->expr()->eq($column, $query->createNamedParameter($app)));
		if ($table === 'activity') {
			$query->andWhere($query->expr()->eq('type', $query->createNamedParameter(WriteActivity::TYPE)));
			$uids = array_map(static fn (IUser $user): string => $user->getUID(), $this->actors);
			return array_values(array_filter($query->executeQuery()->fetchAllAssociative(),
				static fn (array $row): bool => in_array($row['user'], $uids, true)));
		}
		return $query->executeQuery()->fetchAllAssociative();
	}

	/** @param callable(): array<string, mixed> $effect simulated effect of `files_edit` */
	private function registry(callable $effect): ToolRegistry {
		$module = new class($effect) implements ToolModule {
			/** @param callable(): array<string, mixed> $effect */
			public function __construct(private $effect) {}
			public function definitions(): array {
				return [['name' => 'files_edit', 'description' => 'e', 'module' => 'files', 'operation' => 'edit',
					'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]]];
			}
			public function call(string $name, array $arguments, string $userId): array {
				return ($this->effect)();
			}
		};
		return new ToolRegistry([$module], Server::get(GrantPolicy::class), Server::get(IAppManager::class), Server::get(IUserManager::class),
			Server::get(LoggerInterface::class), records: Server::get(WriteRecords::class));
	}
}
