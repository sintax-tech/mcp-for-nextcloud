<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\CheckoutCapabilityHttp;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/** HTTP OAuth mints the capability; native trees and raw app rows distinguish issuance, refusal and one final upload. */
final class CheckoutOAuthHttpTest extends OAuthAccountTestCase {
	/** Original fixture bytes, independent of any download or MCP receipt. */
	private const ORIGINAL = "Q3 original\0bytes";

	/** @return iterable<string,array{string,string,string,string}> Tool, grant, HTTP method and intended bytes. */
	public static function uploads(): iterable {
		yield 'create PUT binary' => ['files_upload', 'create', 'PUT', "Q3 uploaded\0bytes"];
		yield 'create POST empty' => ['files_upload', 'create', 'POST', ''];
		yield 'replace PUT binary' => ['files_checkout', 'edit', 'PUT', "Q3 replaced\0bytes"];
		yield 'replace POST binary' => ['files_checkout', 'edit', 'POST', "Q3 replaced\0bytes"];
	}

	/** @return iterable<string,array{bool}> Native concurrent creation or mutation after the capability was issued. */
	public static function conflicts(): iterable {
		yield 'create destination taken' => [false];
		yield 'checkout ETag changed' => [true];
	}

	/** @return void Retire only this disposable actor's capability rows even when issuance failed halfway. */
	protected function tearDown(): void {
		try {
			$query = Server::get(IDBConnection::class)->getQueryBuilder();
			$query->delete('mcp_checkout_tokens')->where($query->expr()->eq('user_id', $query->createNamedParameter($this->uid)))->executeStatement();
		} finally {
			parent::tearDown();
		}
	}

	/** @param string $tool Issuer. @param string $grant Required operation. @param string $method Body transport. @param string $bytes Intended native content. @return void Preview/revocation mint nothing; revoked capabilities write nothing; a fresh plan leads to one effect. */
	#[DataProvider('uploads')]
	public function testOAuthCapabilityRevalidatesGrantAndUploadsOnlyOnce(string $tool, string $grant, string $method, string $bytes): void {
		$replace = $tool === 'files_checkout';
		if ($replace) {
			self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('files_versions', $this->user), 'Native versions app required for checkout');
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('q3-upload');
			$control = $folder->newFile('control.txt', 'Q3 unrelated file');
			$controlId = (int)$control->getId();
			$fileId = $replace ? (int)$folder->newFile('document.txt', self::ORIGINAL)->getId() : null;
			$args = ['path' => '/q3-upload/document.txt'] + ($replace ? [] : ['size' => strlen($bytes)]);
			$policy = Server::get(GrantPolicy::class);
			// The capability outlives the MCP request; keep its grant enabled until the explicit revocation below.
			$policy->setGrant($this->uid, 'files', $grant, true);
			$snapshot = fn (): array => [NativeFileTree::read($this->uid), $this->rows()];
			OAuthFilesScopeRefusal::check($client, $tool, $args, array_replace($args, ['path' => '/q3-scope-missing/document.txt']), $grant, $snapshot);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$tree = NativeFileTree::read($this->uid);
			$revoked = $flow->confirm($tool, $args, 'files', $grant, $snapshot);
			self::assertSame($tree, NativeFileTree::read($this->uid), 'Issuance does not create or replace the file');
			self::assertCount($replace ? 2 : 1, $this->rows());
			$url = CheckoutCapabilityHttp::url($revoked->json(), $replace ? 'upload_url' : 'uploadUrl');
			$policy->setGrant($this->uid, 'files', $grant, false);
			$before = $snapshot();
			self::assertSame(403, CheckoutCapabilityHttp::request($method, $url, $bytes)['status']);
			self::assertSame($before, $snapshot(), 'Revoking after minting neither writes nor spends the ticket');
			$policy->setGrant($this->uid, 'files', $grant, true);
			// The refused URL is never retried. A new preview and confirmation issue a separate capability.
			$issued = $flow->confirm($tool, $args, 'files', $grant, $snapshot);
			self::assertSame($tree, NativeFileTree::read($this->uid));
			self::assertCount($replace ? 4 : 2, $this->rows());
			if ($replace) {
				$download = CheckoutCapabilityHttp::url($issued->json(), 'download_url');
				$got = CheckoutCapabilityHttp::request('GET', $download);
				self::assertSame(200, $got['status']);
				self::assertSame(self::ORIGINAL, $got['body']);
				$afterDownload = $snapshot();
				self::assertSame(410, CheckoutCapabilityHttp::request('GET', $download)['status']);
				self::assertSame($afterDownload, $snapshot());
			}
			$url = CheckoutCapabilityHttp::url($issued->json(), $replace ? 'upload_url' : 'uploadUrl');
			$result = CheckoutCapabilityHttp::request($method, $url, $bytes);
			self::assertSame($replace ? 200 : 201, $result['status']);
			$receipt = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
			$file = $root->get('q3-upload/document.txt');
			self::assertSame($bytes, $file->getContent());
			self::assertSame(strlen($bytes), (int)$file->getSize());
			if ($replace) {
				self::assertSame($fileId, (int)$file->getId());
				$settings = json_decode(Server::get(IConfig::class)->getAppValue('mcp', 'backup_settings', '{}'), true, flags: JSON_THROW_ON_ERROR);
				$backup = $receipt['backup'];
				if (($settings['copies'] ?? true) === true) {
					self::assertNotSame('', $backup);
				}
				if ($backup !== '') {
					self::assertSame(self::ORIGINAL, $root->get(ltrim($backup, '/'))->getContent());
				}
			}
			self::assertSame($controlId, (int)$root->get('q3-upload/control.txt')->getId());
			self::assertSame('Q3 unrelated file', $root->get('q3-upload/control.txt')->getContent());
			self::assertCount($replace ? 2 : 1, array_filter($this->rows(), static fn (array $row): bool => $row['used_at'] !== null));
			$after = $snapshot();
			self::assertSame(410, CheckoutCapabilityHttp::request($method, $url, 'Explicit replay must not write')['status']);
			self::assertSame($after, $snapshot(), 'Spent capability replay leaves bytes, backups and use count untouched');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param bool $replace Existing-file checkout instead of creation. @return void Outside native changes win; neither a stale checkout nor a taken create destination overwrites them or takes a backup. */
	#[DataProvider('conflicts')]
	public function testOAuthIssuedCapabilityCannotOverwriteAConcurrentNativeChange(bool $replace): void {
		if ($replace) {
			self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('files_versions', $this->user));
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('q3-conflict');
			if ($replace) {
				$folder->newFile('document.txt', self::ORIGINAL);
			}
			$grant = $replace ? 'edit' : 'create';
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', $grant, true);
			$snapshot = fn (): array => [NativeFileTree::read($this->uid), $this->rows()];
			$tree = NativeFileTree::read($this->uid);
			$issued = (new OAuthWriteLifecycle($this->uid, $client))->confirm($replace ? 'files_checkout' : 'files_upload',
				['path' => '/q3-conflict/document.txt'], 'files', $grant, $snapshot);
			self::assertSame($tree, NativeFileTree::read($this->uid));
			if ($replace) {
				$root->get('q3-conflict/document.txt')->putContent('Q3 competing bytes');
			} else {
				$folder->newFile('document.txt', 'Q3 competing bytes');
			}
			$tree = NativeFileTree::read($this->uid);
			$url = CheckoutCapabilityHttp::url($issued->json(), $replace ? 'upload_url' : 'uploadUrl');
			self::assertSame(409, CheckoutCapabilityHttp::request('PUT', $url, 'Refused overwrite')['status']);
			self::assertSame($tree, NativeFileTree::read($this->uid), 'Concurrent bytes, ETag, identity and absence of new backup stay intact');
			self::assertCount($replace ? 1 : 0, array_filter($this->rows(), static fn (array $row): bool => $row['used_at'] !== null));
			if ($replace) {
				$after = $snapshot();
				self::assertSame(410, CheckoutCapabilityHttp::request('PUT', $url, 'Explicit spent-conflict replay')['status']);
				self::assertSame($after, $snapshot());
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @return list<array<string,mixed>> Direct app rows without token hashes or any plaintext credential. */
	private function rows(): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('id', 'kind', 'file_id', 'path', 'etag', 'scope', 'shared_confirmed', 'created_at', 'expires_at', 'used_at')
			->from('mcp_checkout_tokens')->where($query->expr()->eq('user_id', $query->createNamedParameter($this->uid)))->orderBy('id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}
}
