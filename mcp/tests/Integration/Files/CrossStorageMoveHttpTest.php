<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OC\Files\Filesystem;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\FixtureFilesystem;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/** Real HTTP admission and native Team folders moves in the existing pinned NC34/35 cells. */
final class CrossStorageMoveHttpTest extends IntegrationTestCase {
	/** @var string|null second Team folder, provisioned once through the app's own API */
	private static ?string $secondTeam = null;
	/** @var GrantPolicy real persisted policy */
	private GrantPolicy $policy;
	/** @var McpClient actor's authenticated HTTP client */
	private McpClient $client;
	/** @var string unique fixture directory; the official harness destroys it with the cell */
	private string $run;
	/** @var IUser|null CLI actor present before this fixture changes the native session. */
	private ?IUser $previousUser = null;
	/** @var string|null Legacy filesystem root present before this fixture initializes Alice. */
	private ?string $previousRoot = null;

	/** @return void create the second mount through the same native FolderManager as its controller */
	protected function setUp(): void {
		parent::setUp();
		$this->previousUser = Server::get(IUserSession::class)->getUser();
		$this->previousRoot = Filesystem::getRoot();
		self::assertTrue(Server::get(\OCP\App\IAppManager::class)->isEnabledForAnyone('groupfolders'), 'The pinned cell must provision Team folders');
		if (self::$secondTeam === null) {
			self::$secondTeam = 'mcp-it-fm-' . bin2hex(random_bytes(4));
			$folders = Server::get(\OCA\GroupFolders\Folder\FolderManager::class);
			$id = $folders->createFolder(self::$secondTeam);
			$folders->addApplicableGroup($id, 'mcp-it-staff');
		}
		$this->run = 'fm-' . bin2hex(random_bytes(5));
		$this->policy = Server::get(GrantPolicy::class);
		$this->policy->setGlobalEnabled(true);
		$this->policy->setEligible(Fixtures::ALICE, true);
		$this->policy->setConnected(Fixtures::ALICE, true);
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move', true);
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', false);
		$this->client = new McpClient(LoginFactory::basic(Fixtures::ALICE));
		foreach (['home', 'team', 'other'] as $arena) {
			$root = $this->root();
			($this->mount($arena) === '' ? $root : $root->get(ltrim($this->mount($arena), '/')))->newFolder($this->run);
		}
	}

	/** @return void Remove this case's items and restore the CLI actor/view instead of leaking them to later classes. */
	protected function tearDown(): void {
		try {
			if (isset($this->run)) {
				foreach (['home', 'team', 'other'] as $arena) {
					$root = $this->root();
					$path = trim($this->mount($arena) . '/' . $this->run, '/');
					if ($root->nodeExists($path)) { $root->get($path)->delete(); }
				}
			}
			if (isset($this->policy)) { $this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', false); }
		} finally {
			FixtureFilesystem::tearDown();
			if ($this->previousRoot !== null) { Filesystem::initInternal($this->previousRoot); }
			Server::get(IUserSession::class)->setUser($this->previousUser);
			parent::tearDown();
		}
	}

	/** @return iterable<string,array{string,string,bool}> all requested storage directions, for files and folders */
	public static function directions(): iterable {
		foreach ([['team', 'other'], ['home', 'team'], ['team', 'home']] as [$from, $to]) {
			foreach ([false, true] as $folder) {
				yield "$from-to-$to-" . ($folder ? 'folder' : 'file') => [$from, $to, $folder];
			}
		}
	}

	/** @param string $from source storage @param string $to target storage @param bool $folder move a subtree @return void deny with no effect, then move once and verify bytes, IDs and the native trash */
	#[DataProvider('directions')]
	public function testExplicitGrantAllowsTheNativeMove(string $from, string $to, bool $folder): void {
		$args = $this->seed($from, $to, $folder);
		$id = (int)$this->root()->get(ltrim($args['from'], '/'))->getId();
		foreach ([false, true] as $confirm) {
			$denied = $this->client->tool('files_move', $args + ['confirm' => $confirm, 'confirm_shared' => true]);
			self::assertTrue($denied->isError(), $denied->describe());
			self::assertStringContainsString('files.move_across', $denied->text());
			self::assertTrue($this->root()->nodeExists(ltrim($args['from'], '/')));
			self::assertFalse($this->root()->nodeExists(ltrim($args['to'], '/')));
		}
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', true);
		$preview = $this->client->tool('files_move', $args);
		self::assertTrue($preview->ok(), $preview->describe());
		self::assertStringContainsString('trash', $preview->text());
		self::assertTrue($this->root()->nodeExists(ltrim($args['from'], '/')), 'A preview does not remove the source');
		$reply = $this->client->write('files_move', $args);
		self::assertTrue($reply->ok(), $reply->describe());
		$out = $reply->json();
		self::assertArrayHasKey('idAfter', $out, $reply->describe());
		self::assertSame($id, $out['idBefore']);
		self::assertSame($out['idAfter'] === $id, $out['idPreserved']);
		self::assertTrue($out['crossStorage']);
		self::assertFalse($this->root()->nodeExists(ltrim($args['from'], '/')));
		$dest = $this->root()->get(ltrim($args['to'], '/') . ($folder ? '/child.txt' : ''));
		self::assertSame('native cross-storage bytes', $dest->getContent());
		$actor = Server::get(IUserManager::class)->get(Fixtures::ALICE);
		$trash = Server::get(\OCA\Files_Trashbin\Trash\ITrashManager::class)->listTrashRoot($actor);
		foreach ($trash as $item) {
			self::assertStringNotContainsString($this->run, $item->getOriginalLocation(), 'A native cross-storage move must not trash the source');
		}
	}

	/** @return void a later request observes a revoked grant, and the supplemental grant never replaces move */
	public function testRevocationAndBaseGrantAreBothEnforced(): void {
		$args = $this->seed('home', 'team', false);
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', true);
		self::assertTrue($this->client->tool('files_move', $args)->ok());
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', false);
		self::assertTrue($this->client->write('files_move', $args)->isError());
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', true);
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move', false);
		// The base grant hides the tool itself; refusal is a JSON-RPC error before a tool result exists.
		$hidden = $this->client->write('files_move', $args);
		self::assertFalse($hidden->ok(), $hidden->describe());
		self::assertSame(-32602, $hidden->body['error']['code'] ?? null, $hidden->describe());
		self::assertSame('Unknown tool', $hidden->body['error']['message'] ?? null, $hidden->describe());
		self::assertTrue($this->root()->nodeExists(ltrim($args['from'], '/')));
		self::assertFalse($this->root()->nodeExists(ltrim($args['to'], '/')));
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move', true);
	}

	/** @return void batch preflight denies every effect, while an admitted crossing prevents all undo effects */
	public function testBatchAndUndoUseTheSameBoundary(): void {
		$args = ['moves' => [$this->seed('home', 'team', false)], 'mkdirs' => []];
		$preview = $this->client->tool('files_move_batch', $args);
		self::assertFalse($preview->structured()['ok']);
		self::assertTrue($this->client->write('files_move_batch', $args)->isError());
		$this->policy->setGrant(Fixtures::ALICE, 'files', 'move_across', true);
		$run = $this->client->write('files_move_batch', $args);
		self::assertTrue($run->ok(), $run->describe());
		$batch = $run->json();
		self::assertTrue($batch['moved'][0]['crossStorage']);
		self::assertSame(0, $batch['undos']);
		$undo = $this->client->write('files_undo_batch', ['batch_id' => $batch['batch_id']]);
		self::assertTrue($undo->ok(), $undo->describe());
		self::assertSame(0, $undo->json()['undone']);
		self::assertNotEmpty($undo->json()['conflicts']);
		self::assertFalse($this->root()->nodeExists(ltrim($args['moves'][0]['from'], '/')));
		self::assertTrue($this->root()->nodeExists(ltrim($args['moves'][0]['to'], '/')));
	}

	/** @param string $from source arena @param string $to destination arena @param bool $folder subtree fixture @return array{from:string,to:string} user-relative paths */
	private function seed(string $from, string $to, bool $folder): array {
		$source = $this->mount($from) . '/' . $this->run . '/source';
		$target = $this->mount($to) . '/' . $this->run . '/moved';
		$parent = $this->root()->get(trim($this->mount($from) . '/' . $this->run, '/'));
		if ($folder) {
			$parent->newFolder('source')->newFile('child.txt', 'native cross-storage bytes');
		} else {
			$parent->newFile('source', 'native cross-storage bytes');
		}
		return ['from' => $source, 'to' => $target];
	}

	/** @param string $arena storage fixture @return string user-relative mount path, empty for personal storage */
	private function mount(string $arena): string {
		return match ($arena) {
			'home' => '',
			'team' => '/' . (getenv('MCP_IT_GROUPFOLDER') ?: 'mcp-it-gf'),
			'other' => '/' . self::$secondTeam,
		};
	}

	/** @return Folder fresh actor tree, including the second Team folder created through the native API */
	private function root(): Folder {
		$actor = Server::get(IUserManager::class)->get(Fixtures::ALICE);
		Server::get(IUserSession::class)->setUser($actor);
		\OC_Util::tearDownFS();
		\OC_Util::setupFS(Fixtures::ALICE);
		return Server::get(IRootFolder::class)->getUserFolder(Fixtures::ALICE);
	}
}
