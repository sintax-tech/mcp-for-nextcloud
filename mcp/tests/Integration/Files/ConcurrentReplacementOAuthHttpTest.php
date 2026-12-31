<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Checkout\CheckoutFlow;
use OCA\Mcp\Modules\Files\Editing\RestoreVersionHandler;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Integration\VersionTools;
use OCA\Mcp\Modules\Files\Presentation\FilesMessages;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{CheckoutCapabilityHttp, ConcurrentDavWriter, McpClient, NativeActorContext, OAuthConsentSession};
use OCP\App\IAppManager;
use OCP\Files\Events\Node\{BeforeNodeWrittenEvent, NodeWrittenEvent};
use OCP\Files\{File, IRootFolder, NotFoundException};
use OCP\{IAppConfig, IConfig, IDBConnection, Server};
use PHPUnit\Framework\Attributes\DataProvider;

/** The upload of a checkout and files_version_restore on a real server, with a WebDAV client writing at the same time. */
final class ConcurrentReplacementOAuthHttpTest extends OAuthAccountTestCase {
	use ConcurrentDavWriter;

	private const PATH = 'concurrent-replacement/document.txt';
	private const ORIGINAL = 'the original bytes';
	private const THEIRS = 'from another user!';
	private const REPLACED = 'what the restore replaces';
	private ?OAuthConsentSession $session = null;
	private McpClient $client;

	protected function setUp(): void {
		parent::setUp();
		self::assertSame(strlen(self::ORIGINAL), strlen(self::THEIRS));
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('files_versions', $this->user), 'Native versions app required');
		Server::get(IAppManager::class)->loadApp('files_versions');
		$this->session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$this->client = $this->session->mcp($this->session->authorize());
		foreach (['edit', 'restore'] as $operation) {
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', $operation, true);
		}
		Server::get(IRootFolder::class)->getUserFolder($this->uid)->newFolder(dirname(self::PATH))->newFile(basename(self::PATH), self::ORIGINAL);
	}

	protected function tearDown(): void {
		$config = Server::get(IAppConfig::class);
		$config->clearCache();
		$config->deleteKey('mcp', FileReadLimit::MAX_BYTES_KEY);
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->delete('mcp_checkout_tokens')->where($query->expr()->eq('user_id', $query->createNamedParameter($this->uid)))->executeStatement();
		try {
			$this->session?->close();
		} finally {
			parent::tearDown();
		}
	}

	/** @return array<string, array{string, bool, int|null}> operation, whether the ETag stays the same, read ceiling in bytes */
	public static function changes(): array {
		return [
			'checkout, new ETag' => ['checkout', false, null],
			'checkout, same ETag' => ['checkout', true, null],
			'checkout over the read ceiling' => ['checkout', false, 4],
			'restore, new ETag' => ['restore', false, null],
			'restore, same ETag' => ['restore', true, null],
		];
	}

	/**
	 * @param string $operation checkout or restore
	 * @param bool $sameEtag whether the write of the other client leaves the ETag, as a second write in the same second does
	 * @param int|null $ceiling read ceiling in bytes, null for the default
	 * @return void a write that lands after the copy is kept, and the refusal names the copy of the original
	 */
	#[DataProvider('changes')]
	public function testAWebDavWriteAfterTheCopyIsNeverOverwritten(string $operation, bool $sameEtag, ?int $ceiling): void {
		$this->readCeiling($ceiling);
		$run = $this->prepared($operation);
		$etag = (string)$this->file()->getEtag();
		$dav = null;
		$answer = '';
		$this->during(NodeWrittenEvent::class, static fn (string $path, int $size): bool => $size > 0 && str_contains($path, 'document.txt') && str_ends_with($path, '.bak'),
			function () use (&$dav, $sameEtag, $etag): void {
				$dav = $this->davPut(self::PATH, self::THEIRS);
				if ($sameEtag) {
					$file = $this->file();
					$file->getStorage()->getCache()->update($file->getId(), ['etag' => $etag]);
				}
			},
			static function () use ($run, &$answer): void {
				$answer = $run();
			});
		self::assertSame(204, $dav);
		self::assertSame(self::THEIRS, $this->file()->getContent());
		if ($ceiling !== null) {
			// The bytes of such a copy are compared before the write, which already sees the other client.
			self::assertSame(FilesMessages::backupFailed(), $answer);
			return;
		}
		self::assertStringContainsString('nothing was written', $answer);
		self::assertSame(1, preg_match('#/MCP backups/\S+/document\.txt\.[0-9-]+\.bak#', $answer, $copy), $answer);
		self::assertSame(self::ORIGINAL, Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(ltrim($copy[0], '/'))->getContent());
	}

	/** @return array<string, array{string, int|null}> operation and read ceiling in bytes */
	public static function operations(): array {
		return ['checkout' => ['checkout', null], 'checkout over the read ceiling' => ['checkout', 4], 'restore' => ['restore', null]];
	}

	/**
	 * @param string $operation checkout or restore
	 * @param int|null $ceiling read ceiling in bytes, null for the default
	 * @return void once the write started the server refuses the other client, the receipt is a success, and a restore leaves the previous content in the versions
	 */
	#[DataProvider('operations')]
	public function testAWebDavWriteDuringTheWriteIsLockedOut(string $operation, ?int $ceiling): void {
		$this->readCeiling($ceiling);
		$run = $this->prepared($operation);
		$dav = null;
		$answer = '';
		if ($operation === 'restore') {
			// Never written before, so only the restore can put it in the history. Versions are named by the second of the content they keep.
			$this->file()->putContent(self::REPLACED);
			$this->file()->touch(time() - 60);
			self::assertNotContains(self::REPLACED, $this->storedVersions());
		}
		$before = time();
		$this->during(BeforeNodeWrittenEvent::class, static fn (string $path): bool => str_ends_with($path, '/' . self::PATH),
			function () use (&$dav): void {
				$dav = $this->davPut(self::PATH, self::THEIRS);
			},
			static function () use ($run, &$answer): void {
				$answer = $run();
			});
		self::assertSame(423, $dav);
		$receipt = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('/' . self::PATH, $receipt['path']);
		self::assertArrayNotHasKey('outcome', $receipt, $answer);
		self::assertSame('from the tool', $this->file()->getContent());
		if ($operation === 'restore') {
			self::assertContains(self::REPLACED, $this->storedVersions(), 'the content the restore replaced is a version of the file');
		}
		self::assertGreaterThanOrEqual($before, $this->file()->getMTime(), 'the date is the one of this write');
	}

	/** @return void a write in the same second as the checkout is told from the link alone, before any copy */
	public function testALinkOnlyReplacesTheBytesItWasIssuedFor(): void {
		$url = $this->issue();
		$file = $this->file();
		$etag = (string)$file->getEtag();
		$file->putContent(self::THEIRS);
		$file->getStorage()->getCache()->update($file->getId(), ['etag' => $etag]);
		$response = CheckoutCapabilityHttp::request('PUT', $url, 'from the tool');
		self::assertSame(409, $response['status'], $response['body']);
		self::assertStringNotContainsString('.bak', $response['body']);
		self::assertSame(self::THEIRS, $this->file()->getContent());
	}

	/** @return void a link issued before the seal existed is its random part alone: it works once, and its ETag still refuses a changed file */
	public function testALinkWithoutASealStillWorks(): void {
		$previousEtag = $this->file()->getEtag();
		$stale = $this->unsealed($this->issue());
		$fresh = $this->unsealed($this->issue());
		$response = CheckoutCapabilityHttp::request('PUT', $fresh, 'from the tool');
		self::assertSame(200, $response['status'], $response['body']);
		self::assertSame('from the tool', $this->file()->getContent());
		self::assertSame(410, CheckoutCapabilityHttp::request('PUT', $fresh, self::THEIRS)['status']);
		// The old capability checks the ETag. Some backends can keep it for same-tick writes.
		$file = $this->file();
		if ($file->getEtag() === $previousEtag) {
			$file->getStorage()->getCache()->update($file->getId(), ['etag' => 'updated-' . $previousEtag]);
		}
		self::assertSame(409, CheckoutCapabilityHttp::request('PUT', $stale, self::THEIRS)['status']);
		self::assertSame('from the tool', $this->file()->getContent());
	}

	/**
	 * @param string $url upload link issued now
	 * @return string the link an older version would have issued, with its row naming it
	 */
	private function unsealed(string $url): string {
		$token = basename($url);
		self::assertMatchesRegularExpression('/^ncmcp_co_u_[A-Za-z0-9_-]{43}[bm][0-9]+[A-Za-z0-9_-]{43}$/', $token);
		$bare = substr($token, 0, 54);
		$hasher = Server::get(TokenHasher::class);
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->update('mcp_checkout_tokens')->set('token_hash', $query->createNamedParameter($hasher->hash($bare)))
			->where($query->expr()->eq('token_hash', $query->createNamedParameter($hasher->hash($token))));
		self::assertSame(1, $query->executeStatement());
		return dirname($url) . '/' . $bare;
	}

	/** @return void with the native locking off both refuse and write nothing; the link works once it is back */
	public function testNoNativeLockingIsARefusal(): void {
		$url = $this->issue();
		$revision = $this->revision();
		$config = Server::get(IConfig::class);
		$config->setSystemValue('filelocking.enabled', false);
		try {
			$upload = CheckoutCapabilityHttp::request('PUT', $url, 'from the tool');
			self::assertSame(503, $upload['status'], $upload['body']);
			self::assertStringContainsString('file locking', $upload['body']);
			$calls = ['files_version_restore' => ['version' => $revision], 'files_checkout' => []];
			foreach ($calls as $tool => $arguments) {
				foreach ([[], ['confirm' => true]] as $extra) {
					$refused = $this->client->tool($tool, ['path' => '/' . self::PATH] + $arguments + $extra);
					self::assertTrue($refused->isError(), $refused->describe());
					self::assertStringContainsString('file locking', $refused->text(), $tool);
				}
			}
		} finally {
			$config->deleteSystemValue('filelocking.enabled');
		}
		self::assertSame(self::ORIGINAL, $this->file()->getContent());
	}

	/**
	 * @param string $operation checkout or restore
	 * @return \Closure(): string the operation, ready to run in this process, answering its text
	 */
	private function prepared(string $operation): \Closure {
		if ($operation === 'checkout') {
			$token = basename($this->issue());
			return static fn (): string => (string)Server::get(CheckoutFlow::class)->upload(
				static fn (string $name): string => ['Content-Type' => 'application/octet-stream', 'Content-Length' => '13'][$name] ?? '',
				static fn (): string => $token,
				static function () {
					$body = fopen('php://memory', 'w+');
					fwrite($body, 'from the tool');
					rewind($body);
					return $body;
				})->render();
		}
		$revision = $this->revision();
		return function () use ($revision): string {
			try {
				$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
				return Server::get(RestoreVersionHandler::class)->execute($root, $this->uid, '/' . self::PATH, $revision, false, Server::get(VersionTools::class))['content'][0]['text'];
			} catch (ToolFailure $e) {
				return $e->getMessage();
			}
		};
	}

	/**
	 * @param int|null $bytes read ceiling to store, null to keep the default
	 * @return void
	 */
	private function readCeiling(?int $bytes): void {
		if ($bytes !== null) {
			Server::get(IConfig::class)->setAppValue('mcp', FileReadLimit::MAX_BYTES_KEY, (string)$bytes);
		}
	}

	/** @return string upload link of a checkout of the file as it is now */
	private function issue(): string {
		$reply = $this->client->tool('files_checkout', ['path' => '/' . self::PATH, 'confirm' => true]);
		self::assertTrue($reply->ok(), $reply->describe());
		return CheckoutCapabilityHttp::url($reply->json(), 'upload_url');
	}

	/** @return string revision of a stored version holding "from the tool", with the original as the current content */
	private function revision(): string {
		return NativeActorContext::run($this->uid, function (): string {
			$this->file()->putContent('from the tool');
			// Explicit fixture time separates stored and current revisions without a sleep.
			$this->file()->touch(time() - 120);
			$file = $this->file();
			Server::get('OCA\\Files_Versions\\Versions\\IVersionManager')->createVersion($this->user, $file);
			$revision = (string)$file->getMTime();
			$file->putContent(self::ORIGINAL);
			return $revision;
		});
	}

	/** @return list<string> contents files_versions keeps for the file, without the current one, which has no stored file */
	private function storedVersions(): array {
		return NativeActorContext::run($this->uid, function (): array {
			$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
			$contents = [];
			foreach ($manager->getVersionsForFile($this->user, $this->file()) as $version) {
				try {
					$stream = $manager->read($version);
				} catch (NotFoundException) {
					continue;
				}
				self::assertIsResource($stream);
				$contents[] = (string)stream_get_contents($stream);
				fclose($stream);
			}
			return $contents;
		});
	}

	/** @return File the file, resolved again */
	private function file(): File {
		$file = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(self::PATH);
		self::assertInstanceOf(File::class, $file);
		return $file;
	}
}
