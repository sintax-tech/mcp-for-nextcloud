<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Transfer\FileReceiver;
use OCA\Mcp\Platform\FileAccess\{CommonMessages, InlineTransferLimit};
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{AdminWebSession, Http, LoginFactory, McpClient, NativeActorContext, NativeFileTree, OAuthConsentSession, OAuthWriteLifecycle};
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\Node\{BeforeNodeWrittenEvent, NodeWrittenEvent};
use OCP\Files\{File, Folder, IRootFolder};
use OCP\{IAppConfig, IConfig, IUser, IUserManager, Server};
use OCP\Share\{IManager, IShare};

/**
 * files_upload_base64, files_replace_base64 and files_download over OAuth on a real server: exact bytes, limits, the
 * request body, the administrator setting, a share without download, and a WebDAV client writing at the same time.
 */
final class InlineTransferOAuthHttpTest extends OAuthAccountTestCase {
	use AdminWebSession;

	private const MIB = 1048576;
	private const FOLDER = 'inline-transfer';
	private ?IUser $other = null;
	private ?OAuthConsentSession $session = null;
	private McpClient $client;
	private string $token = '';
	private Folder $root;

	protected function setUp(): void {
		parent::setUp();
		$this->session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$tokens = $this->session->authorize();
		$this->token = $tokens['access_token'];
		$this->client = $this->session->mcp($tokens);
		foreach (['create', 'edit', 'read'] as $operation) {
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', $operation, true);
		}
		$this->root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
		$this->root->newFolder(self::FOLDER);
	}

	protected function tearDown(): void {
		$config = Server::get(IAppConfig::class);
		$config->clearCache();
		$config->deleteKey('mcp', InlineTransferLimit::KEY);
		$config->deleteKey('mcp', 'checkout_max_bytes');
		try {
			$this->session?->close();
			$this->other?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @return void a plan without effect, exact bytes, a copy, the kept id and no second write of the same call */
	public function testUploadReplaceAndDownloadKeepExactBytes(): void {
		$bytes = "PK\x03\x04\x00\xff\xfe" . random_bytes(300000);
		$snapshot = fn (): array => NativeFileTree::read($this->uid);
		$upload = ['path' => $this->path('new.docx'), 'content_base64' => base64_encode($bytes)];
		$life = new OAuthWriteLifecycle($this->uid, $this->client);
		$done = $life->confirm('files_upload_base64', $upload, 'files', 'create', $snapshot);
		self::assertStringNotContainsString(substr($upload['content_base64'], 0, 60), $done->raw);
		$file = $this->file('new.docx');
		self::assertSame(hash('sha256', $bytes), hash('sha256', $file->getContent()));
		$before = $snapshot();
		self::assertTrue($this->client->tool('files_upload_base64', $upload + ['confirm' => true])->isError(), 'an existing name is never overwritten');
		foreach (['!!!!', "YWJj\nYWJj", 'YWJ', 'data:application/pdf;base64,YWJj', 'YW-_'] as $bad) {
			$refused = $this->client->tool('files_upload_base64', ['path' => $this->path('bad.bin'), 'content_base64' => $bad, 'confirm' => true]);
			self::assertFalse($refused->ok(), $bad);
		}

		$next = "PK\x03\x04second" . random_bytes(200000);
		$replace = ['path' => $this->path('new.docx'), 'content_base64' => base64_encode($next)];
		foreach ([[], ['etag' => 'stale']] as $extra) {
			self::assertFalse($this->client->tool('files_replace_base64', $replace + $extra + ['confirm' => true])->ok());
		}
		$etag = (string)$file->getEtag();
		self::assertStringContainsString($etag, $this->client->tool('files_replace_base64', $replace)->text(), 'the text of the plan carries the ETag');
		self::assertSame($before, $snapshot());
		self::assertFalse($this->client->tool('files_replace_base64', $replace + ['etag' => $etag, 'plan_state' => 'made up', 'confirm' => true])->ok());
		self::assertSame($before, $snapshot());
		$receipt = $life->confirm('files_replace_base64', $replace + ['etag' => $etag], 'files', 'edit', $snapshot)->json();
		self::assertSame([true, true, $file->getId()], [$receipt['verified'], $receipt['backupVerified'], $receipt['fileId']]);
		self::assertSame(hash('sha256', $next), hash('sha256', $this->file('new.docx')->getContent()));
		self::assertSame(hash('sha256', $bytes), hash('sha256', $this->root->get(ltrim($receipt['backup'], '/'))->getContent()));

		$before = $snapshot();
		self::assertSame($next, $this->download('new.docx'));
		self::assertSame($before, $snapshot());
	}

	/** @return void a WebDAV write that lands after the copy is kept: the replacement is a conflict that names the copy */
	public function testWebDavWriteAfterTheCopyIsNeverOverwritten(): void {
		$this->folder()->newFile('race.bin', 'original');
		$etag = (string)$this->file('race.bin')->getEtag();
		$dav = null;
		$state = $this->planState('race.bin', 'from the tool');
		// The copy already holds the original: whatever comes now is after it.
		$this->during(NodeWrittenEvent::class, static fn (string $path, int $size): bool => $size > 0 && str_contains($path, 'race.bin') && str_ends_with($path, '.bak'),
			function () use (&$dav): void {
				$dav = $this->put('race.bin', 'from another client');
			},
			function () use ($etag, $state): void {
				try {
					Server::get(FileReceiver::class)->replace($this->uid, $this->path('race.bin'), 'from the tool', false, $etag, $state);
					self::fail('The write of the other client was overwritten');
				} catch (ToolFailure $e) {
					self::assertStringStartsWith(CommonMessages::conflict() . ' ', $e->getMessage());
					self::assertStringContainsString('race.bin', $e->getMessage());
				}
			});
		self::assertSame(204, $dav);
		self::assertSame('from another client', $this->file('race.bin')->getContent());
	}

	/** @return void once the write started the server refuses the other client, so nothing gets in after the last check */
	public function testWebDavWriteDuringTheWriteIsLockedOut(): void {
		$this->folder()->newFile('locked.bin', 'original');
		$etag = (string)$this->file('locked.bin')->getEtag();
		$state = $this->planState('locked.bin', 'from the tool');
		$dav = null;
		$receipt = null;
		$this->during(BeforeNodeWrittenEvent::class, static fn (string $path): bool => str_ends_with($path, '/locked.bin'),
			function () use (&$dav): void {
				$dav = $this->put('locked.bin', 'from another client');
			},
			function () use ($etag, $state, &$receipt): void {
				$receipt = Server::get(FileReceiver::class)->replace($this->uid, $this->path('locked.bin'), 'from the tool', false, $etag, $state);
			});
		self::assertSame(423, $dav);
		self::assertTrue($receipt['verified']);
		self::assertSame('from the tool', $this->file('locked.bin')->getContent());
	}

	/** @return void bytes another client saved after the plan are kept, even when the second write of one second kept the ETag */
	public function testAPlanConfirmsOnlyTheBytesItWasMadeOver(): void {
		$tools = ['files_replace_base64' => ['content_base64' => base64_encode('mine')], 'files_edit' => ['content' => 'mine'], 'files_replace' => ['old' => 'first', 'new' => 'mine']];
		foreach ($tools as $tool => $arguments) {
			$file = $this->folder()->newFile($tool . '.txt', 'first  bytes');
			$arguments += ['path' => $this->path($tool . '.txt')];
			$plan = $this->client->tool($tool, $arguments)->structured();
			$etag = $plan['etag'] ?? $plan['replaces']['etag'];
			$file->putContent('first, theirs');
			// The case the ETag cannot tell: the bytes changed and the ETag is the one of the plan.
			$file->getStorage()->getCache()->update($file->getId(), ['etag' => $etag]);
			$refused = $this->client->tool($tool, $arguments + ['etag' => $etag, 'plan_state' => $plan['plan_state'], 'confirm' => true]);
			self::assertTrue($refused->isError(), $refused->describe());
			self::assertStringStartsWith(CommonMessages::conflict(), $refused->text(), $tool);
			self::assertSame('first, theirs', $this->file($tool . '.txt')->getContent());
		}
	}

	/** @return void with the native locking off the three tools refuse, in the plan and in the confirmed call, and write nothing */
	public function testNoNativeLockingIsARefusal(): void {
		$tools = ['files_replace_base64' => ['content_base64' => base64_encode('mine')], 'files_edit' => ['content' => 'mine'], 'files_replace' => ['old' => 'first', 'new' => 'mine']];
		$this->folder()->newFile('unlocked.txt', 'first');
		$path = ['path' => $this->path('unlocked.txt')];
		$plans = array_map(fn (string $tool): array => $this->client->tool($tool, $tools[$tool] + $path)->structured(), array_combine(array_keys($tools), array_keys($tools)));
		$config = Server::get(IConfig::class);
		$before = NativeFileTree::read($this->uid);
		$config->setSystemValue('filelocking.enabled', false);
		try {
			foreach ($tools as $tool => $arguments) {
				$confirm = ['etag' => $plans[$tool]['etag'] ?? $plans[$tool]['replaces']['etag'], 'plan_state' => $plans[$tool]['plan_state'], 'confirm' => true];
				foreach ([[], $confirm] as $extra) {
					$refused = $this->client->tool($tool, $arguments + $path + $extra);
					self::assertTrue($refused->isError(), $refused->describe());
					self::assertStringContainsString('file locking', $refused->text(), $tool);
				}
			}
		} finally {
			$config->deleteSystemValue('filelocking.enabled');
		}
		self::assertSame($before, NativeFileTree::read($this->uid));
	}

	/** @return void a file at the limit passes both ways; one byte more names the tool to use instead */
	public function testDefaultLimit(): void {
		$at = random_bytes(InlineTransferLimit::DEFAULT_BYTES);
		$ok = $this->client->tool('files_upload_base64', ['path' => $this->path('at.bin'), 'content_base64' => base64_encode($at), 'confirm' => true]);
		self::assertTrue($ok->ok(), $ok->describe());
		self::assertSame($at, $this->download('at.bin'));
		$over = $this->client->tool('files_upload_base64', ['path' => $this->path('over.bin'), 'content_base64' => base64_encode($at . 'x'), 'confirm' => true]);
		self::assertTrue($over->isError(), $over->describe());
		self::assertStringContainsString('files_upload', $over->text());
		self::assertFalse($this->folder()->nodeExists('over.bin'));
		$this->folder()->newFile('big.bin', $at . 'x');
		$refused = $this->client->tool('files_download', ['path' => $this->path('big.bin')]);
		self::assertTrue($refused->isError());
		self::assertStringContainsString('files_checkout', $refused->text());
		self::assertStringContainsString('524289 B', $refused->text(), 'sizes that round to the same text are told apart');
	}

	/** @return void the largest body is accepted with a declared and with a chunked size; one byte more is a JSON-RPC error */
	public function testBodyOverTheLimitSaysWhatToUse(): void {
		$limit = $this->bodyLimit();
		foreach ([false, true] as $chunked) {
			self::assertSame(200, $this->send($this->padded($limit), $chunked)['status']);
			$over = $this->send($this->padded($limit + 1), $chunked);
			self::assertSame(413, $over['status']);
			$error = json_decode($over['body'], true, 512, JSON_THROW_ON_ERROR);
			self::assertSame(['2.0', null, -32600, $limit], [$error['jsonrpc'], $error['id'], $error['error']['code'], $error['error']['data']['maxBodyBytes']]);
			self::assertStringContainsString('files_checkout', $error['error']['message']);
		}
	}

	/** @return void only the administrator page changes the limit, within its bounds and never above the checkout limit */
	public function testAdministratorLimit(): void {
		$state = $this->limit(null)['body'];
		self::assertSame(InlineTransferLimit::DEFAULT_BYTES, json_decode($state, true)['inlineEffectiveBytes']);
		foreach ([['inlineKib' => 0], ['inlineKib' => 4097], ['inlineKib' => '600'], ['inlineKib' => 1.5], ['inlineKib' => null], ['mib' => 3, 'inlineKib' => null], ['mib' => 3, 'inlineKib' => 4097]] as $bad) {
			self::assertSame(400, $this->limit($bad)['status'], json_encode($bad));
		}
		$denied = Http::request('PUT', Http::BASE . '/index.php/apps/mcp/api/checkout-limit',
			['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'OCS-APIRequest: true'], '{"inlineKib":600}');
		self::assertContains($denied['status'], [401, 403, 412]);
		self::assertSame($state, $this->limit(null)['body'], 'a refused value writes nothing');

		$this->limit(['inlineKib' => 1]);
		self::assertTrue($this->client->tool('files_upload_base64', ['path' => $this->path('two.bin'), 'content_base64' => base64_encode(random_bytes(1025)), 'confirm' => true])->isError());
		self::assertSame(self::MIB, json_decode($this->limit(['mib' => 1, 'inlineKib' => 4096])['body'], true)['inlineEffectiveBytes'], 'never above the checkout limit');
	}

	/** @return void 4 MiB go both ways, even when the client escapes every slash of the base64 text */
	public function testMaximumWithEscapedJson(): void {
		$max = json_decode($this->limit(['mib' => 50, 'inlineKib' => 4096])['body'], true);
		self::assertSame(InlineTransferLimit::MAX_BYTES, $max['inlineEffectiveBytes']);
		$bytes = str_repeat("\xff", InlineTransferLimit::MAX_BYTES);
		$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'files_upload_base64',
			'arguments' => ['path' => $this->path('max.bin'), 'content_base64' => base64_encode($bytes), 'confirm' => true]]]);
		self::assertGreaterThan(11 * 1000 * 1000, strlen($body), 'every slash is escaped');
		$sent = $this->send($body);
		self::assertSame(200, $sent['status'], substr($sent['body'], 0, 300));
		self::assertSame(hash('sha256', $bytes), hash('sha256', $this->file('max.bin')->getContent()));
		self::assertSame(hash('sha256', $bytes), hash('sha256', $this->download('max.bin')));
		self::assertSame(413, $this->send($this->padded($this->bodyLimit() + 1))['status']);
	}

	/** @return void a share without download permission gives no bytes */
	public function testAShareWithoutDownloadIsRefused(): void {
		$uid = 'mcp-it-inline-' . bin2hex(random_bytes(4));
		$this->other = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24))) ?: null;
		$owner = Server::get(IRootFolder::class)->getUserFolder($uid);
		$manager = Server::get(IManager::class);
		foreach (['open' => true, 'closed' => false] as $name => $allowed) {
			$share = $manager->newShare()->setNode($owner->newFile("inline-$name.txt", "shared $name bytes"))->setShareType(IShare::TYPE_USER)
				->setSharedBy($uid)->setSharedWith($this->uid)->setPermissions(\OCP\Constants::PERMISSION_READ);
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', $allowed));
			$manager->acceptShare($manager->createShare($share), $this->uid);
		}
		self::assertTrue($this->client->tool('files_download', ['path' => '/inline-open.txt'])->ok());
		$closed = $this->client->tool('files_download', ['path' => '/inline-closed.txt']);
		self::assertTrue($closed->isError());
		self::assertStringNotContainsString('shared closed bytes', $closed->raw);
		self::assertStringNotContainsString(base64_encode('shared closed bytes'), $closed->raw);
	}

	/**
	 * Runs work in this process, as an MCP request would, and another client once at a native file event of it.
	 *
	 * @param class-string $event native node event
	 * @param callable(string, int): bool $when whether the event of that node path and size is the moment
	 * @param callable(): void $intruder the other client
	 * @param callable(): void $work the operation under test
	 * @return void
	 */
	private function during(string $event, callable $when, callable $intruder, callable $work): void {
		$fired = false;
		$listener = static function (NodeWrittenEvent|BeforeNodeWrittenEvent $signal) use (&$fired, $when, $intruder): void {
			if (!$fired && $when($signal->getNode()->getPath(), (int)$signal->getNode()->getSize())) {
				$fired = true;
				$intruder();
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$dispatcher->addListener($event, $listener);
		try {
			NativeActorContext::run($this->uid, fn () => Server::get(GrantPolicy::class)->within($this->uid, $work));
		} finally {
			$dispatcher->removeListener($event, $listener);
		}
		self::assertTrue($fired, 'the other client never wrote');
	}

	/**
	 * @param string $name file in the test folder
	 * @param string $bytes the new content
	 * @return string plan_state of a files_replace_base64 plan over the file as it is now
	 */
	private function planState(string $name, string $bytes): string {
		$plan = $this->client->tool('files_replace_base64', ['path' => $this->path($name), 'content_base64' => base64_encode($bytes)]);
		self::assertFalse($plan->isError(), $plan->describe());
		return $plan->structured()['plan_state'];
	}

	/**
	 * @param string $name file in the test folder
	 * @param string $bytes content sent by the other client
	 * @return int status of its WebDAV PUT
	 */
	private function put(string $name, string $bytes): int {
		return Http::request('PUT', Http::BASE . '/remote.php/dav/files/' . rawurlencode($this->uid) . '/' . self::FOLDER . '/' . $name,
			['Authorization: ' . LoginFactory::basic($this->uid)->authorization(), 'Content-Type: application/octet-stream'], $bytes)['status'];
	}

	/**
	 * @param array<string, mixed>|null $body limits to save, null to read them
	 * @return array{status: int, body: string} answer of the administrator page's endpoint
	 */
	private function limit(?array $body): array {
		$reply = Http::request($body === null ? 'GET' : 'PUT', Http::BASE . '/index.php/apps/mcp/api/checkout-limit',
			[...$this->adminSession(), 'Content-Type: application/json', 'Accept: application/json'], $body === null ? null : json_encode($body));
		Server::get(IAppConfig::class)->clearCache();
		return $reply;
	}

	/** @return int largest request body for the limit stored now, in bytes */
	private function bodyLimit(): int {
		return Server::get(InlineTransferLimit::class)->bodyBytes();
	}

	/**
	 * @param int $size exact size of the body
	 * @return string a valid tools/list request of that size
	 */
	private function padded(int $size): string {
		$head = '{"jsonrpc":"2.0","id":7,"method":"tools/list","params":{"_meta":{"pad":"';
		$tail = '"}}}';
		return $head . str_repeat('a', $size - strlen($head . $tail)) . $tail;
	}

	/**
	 * @param string $body request body, sent as it is
	 * @param bool $chunked whether to leave its size undeclared
	 * @return array{status: int, body: string} answer of the MCP endpoint
	 */
	private function send(string $body, bool $chunked = false): array {
		$headers = ['Authorization: Bearer ' . $this->token, 'Content-Type: application/json', 'Accept: application/json, text/event-stream', 'Expect:'];
		return Http::request('POST', Http::BASE . '/index.php/apps/mcp/', $chunked ? [...$headers, 'Transfer-Encoding: chunked'] : $headers, $body);
	}

	/**
	 * @param string $name file in the test folder
	 * @return string bytes files_download returned
	 */
	private function download(string $name): string {
		$reply = $this->client->tool('files_download', ['path' => $this->path($name)]);
		self::assertTrue($reply->ok(), $reply->describe());
		$resources = array_values(array_filter($reply->result()['content'], static fn (array $block): bool => $block['type'] === 'resource'));
		return (string)base64_decode($resources[0]['resource']['blob'], true);
	}

	/**
	 * @param string $name file in the test folder
	 * @return string its path for the tools
	 */
	private function path(string $name): string {
		return '/' . self::FOLDER . '/' . $name;
	}

	/** @return Folder the test folder, resolved again */
	private function folder(): Folder {
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(self::FOLDER);
		self::assertInstanceOf(Folder::class, $folder);
		return $folder;
	}

	/**
	 * @param string $name file in the test folder
	 * @return File the file, resolved again
	 */
	private function file(string $name): File {
		$file = $this->folder()->get($name);
		self::assertInstanceOf(File::class, $file);
		return $file;
	}
}
