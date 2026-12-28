<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCA\Mcp\Modules\Files\Creation\FileExists;
use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Importing\DownloadedAttachment;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\CheckoutCapabilityHttp;
use OCA\Mcp\Tests\Integration\Support\Credential;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ILockingStorage;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Server;

/**
 * Real-server concurrency proof (NC34 & NC35) for native-locked exclusive new-file creation across
 * ProtectedFileDestination (files_import_attachment), files_create, and files_upload.
 */
final class ExclusiveFileCreationConcurrencyTest extends OAuthAccountTestCase {
	protected function tearDown(): void {
		try {
			$qb = Server::get(IDBConnection::class)->getQueryBuilder();
			$qb->delete('mcp_checkout_tokens')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))
				->executeStatement();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * While ProtectedFileDestination::createFrom() is mid-write under LOCK_EXCLUSIVE, concurrent WebDAV PUT
	 * (both non-empty and 0-byte) cannot resolve the locked file before it reaches the cache, and concurrent MCP
	 * files_create is refused. Afterwards the exact binary payload is verified and WebDAV can write again.
	 */
	public function testConcurrentWebDavPutAndMcpCreateAreRefusedWhileProtectedDestinationHoldsExclusiveLock(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'create', true);
			$dav = LoginFactory::basic($this->uid);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$root->newFolder('lock-proof');

			$payload = "BINARY\0HEADER\xff" . random_bytes(131072);
			$sha256 = hash('sha256', $payload);
			$path = '/lock-proof/imported.txt';
			$davUrl = $this->davUrl($this->uid, $path);
			$probed = false;
			$davReplies = [];
			$mcpCreateReply = null;

			$destination = Server::get(ProtectedFileDestination::class);
			$receipt = $this->withinFileOperation(function () use (
				$destination,
				$payload,
				$sha256,
				$path,
				$dav,
				$davUrl,
				$client,
				&$probed,
				&$davReplies,
				&$mcpCreateReply,
			): array {
				$plan = $destination->inspect($this->uid, $path);
				return $destination->createFrom(
					$this->uid,
					$plan['path'],
					static function () use (
						$payload,
						$sha256,
						$path,
						$dav,
						$davUrl,
						$client,
						&$probed,
						&$davReplies,
						&$mcpCreateReply,
					): DownloadedAttachment {
						$stream = LockProbeStream::open($payload, static function () use (
							$path,
							$dav,
							$davUrl,
							$client,
							&$probed,
							&$davReplies,
							&$mcpCreateReply,
						): void {
							$probed = true;
							foreach (['non-empty' => 'webdav-intruder-bytes', 'empty' => ''] as $kind => $bytes) {
								$davReplies[$kind] = Http::request('PUT', $davUrl, [
									'Authorization: ' . $dav->authorization(),
									'Content-Type: application/octet-stream',
								], $bytes);
							}
							$mcpCreateReply = $client->write('files_create', [
								'path' => $path,
								'content' => 'mcp-intruder-bytes',
							]);
						});
						return new DownloadedAttachment($stream, strlen($payload), $sha256);
					},
					false,
					$plan['folderId'],
				);
			});

			self::assertTrue($probed, 'Mid-write concurrency probe must have fired while LOCK_EXCLUSIVE was held');
			self::assertCount(2, $davReplies);
			// View::getCacheEntry() uses the old cache entry when a scan hits the lock. Here no entry exists yet.
			foreach ($davReplies as $kind => $reply) {
				self::assertSame(404, $reply['status'], "Concurrent WebDAV PUT ($kind) must be refused during the write");
				self::assertStringContainsString('Sabre\\DAV\\Exception\\NotFound', $reply['body']);
				self::assertStringContainsString(ltrim($path, '/'), $reply['body']);
			}
			self::assertNotNull($mcpCreateReply);
			self::assertTrue($mcpCreateReply->isError(), $mcpCreateReply->describe());
			self::assertSame(CommonMessages::locked(), $mcpCreateReply->text());

			self::assertSame('saved', $receipt['outcome'] ?? null);
			self::assertTrue($receipt['verified'] ?? false);
			self::assertSame(strlen($payload), $receipt['size'] ?? null);
			self::assertSame($sha256, $receipt['sha256'] ?? null);

			$saved = $root->get(ltrim($path, '/'));
			self::assertSame($payload, $saved->getContent());
			$webdavGet = Http::request('GET', $davUrl, ['Authorization: ' . $dav->authorization()]);
			self::assertSame(200, $webdavGet['status']);
			self::assertSame($payload, $webdavGet['body']);

			// Prove no lock leaked: a subsequent WebDAV overwrite on the unlocked file succeeds.
			$afterUnlock = Http::request('PUT', $davUrl, [
				'Authorization: ' . $dav->authorization(),
				'Content-Type: application/octet-stream',
			], 'unlocked-ok');
			self::assertContains($afterUnlock['status'], [200, 204], 'Unlocked file must accept subsequent WebDAV PUT');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/**
	 * When another actor/process holds a real native lock in Nextcloud's locking provider on the destination path,
	 * both HTTP MCP files_create and HTTP files_upload capability PUT are refused (locked / 423) and create nothing.
	 */
	public function testHeldNativeLockRefusesMcpFilesCreateAndFilesUploadOverRealHttp(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'create', true);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('lock-held');

			$issued = (new OAuthWriteLifecycle($this->uid, $client))->confirm(
				'files_upload',
				['path' => '/lock-held/held-upload.bin', 'size' => 12],
				'files',
				'create',
				static fn (): array => [],
			);
			$uploadUrl = CheckoutCapabilityHttp::url($issued->json(), 'uploadUrl');

			$storage = $folder->getStorage();
			self::assertInstanceOf(ILockingStorage::class, $storage);
			$locking = Server::get(ILockingProvider::class);
			$base = trim((string)$folder->getInternalPath(), '/');
			$createTarget = $base . '/held-create.txt';
			$uploadTarget = $base . '/held-upload.bin';

			$storage->acquireLock($createTarget, ILockingProvider::LOCK_SHARED, $locking);
			$storage->acquireLock($uploadTarget, ILockingProvider::LOCK_SHARED, $locking);
			try {
				$createReply = $client->tool('files_create', [
					'path' => '/lock-held/held-create.txt',
					'content' => 'blocked-by-lock',
					'confirm' => true,
				]);
				self::assertTrue($createReply->isError(), 'files_create must refuse when a peer holds a native lock');
				self::assertFalse($folder->nodeExists('held-create.txt'));

				$uploadReply = CheckoutCapabilityHttp::request('PUT', $uploadUrl, 'blocked-1234');
				self::assertSame(423, $uploadReply['status'], 'files_upload PUT must return HTTP 423 Locked when target is locked: ' . $uploadReply['body']);
				self::assertFalse($folder->nodeExists('held-upload.bin'));
			} finally {
				$storage->releaseLock($createTarget, ILockingProvider::LOCK_SHARED, $locking);
				$storage->releaseLock($uploadTarget, ILockingProvider::LOCK_SHARED, $locking);
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/**
	 * A pre-existing 0-byte empty file created by WebDAV PUT or native Folder::newFile() is NEVER adopted or
	 * overwritten by ProtectedFileDestination, FileCreation::write, files_create, or files_upload.
	 */
	public function testPreexistingEmptyFileIsNeverAdoptedOrOverwrittenAcrossAllCreationPaths(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'create', true);
			$policy->setGrant($this->uid, 'files', 'edit', true);
			$dav = LoginFactory::basic($this->uid);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('lock-empty');

			// 1. ProtectedFileDestination::createFrom() inspected before a concurrent 0-byte WebDAV PUT.
			$destination = Server::get(ProtectedFileDestination::class);
			$plan = $this->withinFileOperation(fn (): array => $destination->inspect($this->uid, '/lock-empty/import-race.bin'));
			$putEmpty = Http::request('PUT', $this->davUrl($this->uid, '/lock-empty/import-race.bin'), [
				'Authorization: ' . $dav->authorization(),
				'Content-Type: application/octet-stream',
			], '');
			self::assertContains($putEmpty['status'], [200, 201, 204]);
			$emptyImportId = (int)$folder->get('import-race.bin')->getId();
			try {
				$this->withinFileOperation(function () use ($destination, $plan): void {
					$destination->createFrom($this->uid, $plan['path'], static function (): DownloadedAttachment {
						$s = fopen('php://temp', 'w+b');
						fwrite($s, 'must-not-overwrite');
						rewind($s);
						return new DownloadedAttachment($s, 18, hash('sha256', 'must-not-overwrite'));
					}, false, $plan['folderId']);
				});
				self::fail('ProtectedFileDestination::createFrom must refuse an existing 0-byte file');
			} catch (ToolFailure) {
				$kept = $folder->get('import-race.bin');
				self::assertSame($emptyImportId, (int)$kept->getId());
				self::assertSame('', $kept->getContent());
			}

			// 2. Direct FileCreation::write() on a 0-byte file already present (proves ExclusiveFileCreation itself refuses).
			$directEmpty = $folder->newFile('direct-empty.bin');
			$directId = (int)$directEmpty->getId();
			try {
				$this->withinFileOperation(fn () => Server::get(FileCreation::class)->write($folder, 'direct-empty.bin', 'must-not-adopt', $this->uid));
				self::fail('FileCreation::write must refuse an existing 0-byte file');
			} catch (FileExists) {
				$kept = $folder->get('direct-empty.bin');
				self::assertSame($directId, (int)$kept->getId());
				self::assertSame('', $kept->getContent());
			}

			// 3. HTTP MCP files_create against a 0-byte WebDAV file.
			$createEmpty = $folder->newFile('create-empty.txt');
			$createId = (int)$createEmpty->getId();
			$createReply = $client->tool('files_create', [
				'path' => '/lock-empty/create-empty.txt',
				'content' => 'must-not-adopt',
				'confirm' => true,
			]);
			self::assertTrue($createReply->isError());
			self::assertSame($createId, (int)$folder->get('create-empty.txt')->getId());
			self::assertSame('', $folder->get('create-empty.txt')->getContent());

			// 4. HTTP files_upload minted before a concurrent 0-byte touch.
			$issued = (new OAuthWriteLifecycle($this->uid, $client))->confirm(
				'files_upload',
				['path' => '/lock-empty/upload-empty.bin', 'size' => 14],
				'files',
				'create',
				static fn (): array => [],
			);
			$uploadEmpty = $folder->newFile('upload-empty.bin');
			$uploadId = (int)$uploadEmpty->getId();
			$uploadUrl = CheckoutCapabilityHttp::url($issued->json(), 'uploadUrl');
			$uploadReply = CheckoutCapabilityHttp::request('PUT', $uploadUrl, 'must-not-adopt');
			self::assertSame(409, $uploadReply['status']);
			self::assertSame($uploadId, (int)$folder->get('upload-empty.bin')->getId());
			self::assertSame('', $folder->get('upload-empty.bin')->getContent());

			// 5. ProtectedFileReplacement::replaceFrom() replaces an existing file cleanly with SHA-256 verification.
			$target = $folder->newFile('replaceable.bin', 'old-bytes');
			$targetId = (int)$target->getId();
			$replacement = Server::get(ProtectedFileReplacement::class);
			$newBytes = "NEW\0BINARY\xffPAYLOAD";
			$newSha = hash('sha256', $newBytes);
			$replaced = $this->withinFileOperation(function () use ($replacement, $target, $newBytes, $newSha): array {
				$plan = $replacement->inspect($this->uid, '/lock-empty/replaceable.bin', (string)$target->getEtag())['replaces'];
				return $replacement->replaceFrom($this->uid, $plan['path'], static function () use ($newBytes, $newSha): DownloadedAttachment {
					$s = fopen('php://temp', 'w+b');
					fwrite($s, $newBytes);
					rewind($s);
					return new DownloadedAttachment($s, strlen($newBytes), $newSha);
				}, false, $plan['fileId'], $plan['etag']);
			});
			self::assertSame('replaced', $replaced['outcome'] ?? null);
			self::assertTrue($replaced['verified'] ?? false);
			self::assertSame($targetId, $replaced['fileId'] ?? null);
			self::assertSame($newSha, $replaced['sha256'] ?? null);
			self::assertSame($newBytes, $folder->get('replaceable.bin')->getContent());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** All creation entry points refuse without native file locking. */
	public function testAllThreeCreationPathsRefuseWithNativeFileLockingDisabled(): void {
		$config = Server::get(IConfig::class);
		$previous = $config->getSystemValue('filelocking.enabled', null);
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'create', true);
			$config->setSystemValue('filelocking.enabled', false);
			$folder = Server::get(IRootFolder::class)->getUserFolder($this->uid)->newFolder('locking-off');

			$create = $client->write('files_create', ['path' => '/locking-off/inline.txt', 'content' => 'inline text']);
			self::assertTrue($create->isError(), $create->describe());
			self::assertStringContainsString('file locking', $create->text());
			self::assertFalse($folder->nodeExists('inline.txt'));

			$bytes = "fixture\0\xff";
			$issued = (new OAuthWriteLifecycle($this->uid, $client))->confirm(
				'files_upload',
				['path' => '/locking-off/upload.bin', 'size' => strlen($bytes)],
				'files',
				'create',
				static fn (): array => [],
			);
			$upload = CheckoutCapabilityHttp::request('PUT', CheckoutCapabilityHttp::url($issued->json(), 'uploadUrl'), $bytes);
			self::assertSame(503, $upload['status'], $upload['body']);
			self::assertFalse($folder->nodeExists('upload.bin'));

			$sha = hash('sha256', $bytes);
			try {
				$this->withinFileOperation(function () use ($bytes, $sha): array {
					$destination = Server::get(ProtectedFileDestination::class);
					$plan = $destination->inspect($this->uid, '/locking-off/attachment.bin');
					return $destination->createFrom($this->uid, $plan['path'], static function () use ($bytes, $sha): DownloadedAttachment {
						$stream = fopen('php://temp', 'w+b');
						fwrite($stream, $bytes);
						rewind($stream);
						return new DownloadedAttachment($stream, strlen($bytes), $sha);
					}, false, $plan['folderId']);
				});
				self::fail('The attachment was created without native locking');
			} catch (ToolFailure $e) {
				self::assertStringContainsString('file locking', $e->getMessage());
			}
			self::assertFalse($folder->nodeExists('attachment.bin'));

			$emptyId = $folder->newFile('occupied.txt')->getId();
			$occupied = $client->write('files_create', ['path' => '/locking-off/occupied.txt', 'content' => 'untouched']);
			self::assertTrue($occupied->isError());
			self::assertSame($emptyId, $folder->get('occupied.txt')->getId());
			self::assertSame('', $folder->get('occupied.txt')->getContent());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				$config->setSystemValue('filelocking.enabled', $previous);
			} finally {
				$session->close($failure);
			}
		}
	}

	/**
	 * Gives direct Files calls the native actor and policy snapshot that an MCP request opens.
	 *
	 * @template T
	 * @param \Closure(): T $work Files operation to run.
	 * @return T The result of the operation.
	 */
	private function withinFileOperation(\Closure $work): mixed {
		return NativeActorContext::run($this->uid,
			fn () => Server::get(GrantPolicy::class)->within($this->uid, $work));
	}

	private function davUrl(string $uid, string $path): string {
		$segments = array_map('rawurlencode', array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== '')));
		return Http::BASE . '/remote.php/dav/files/' . rawurlencode($uid) . '/' . implode('/', $segments);
	}
}
