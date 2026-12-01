<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\Server;

/** A stored historical version, not merely the current entry, restored through actual HTTP OAuth/PKCE. */
final class VersionRestoreOAuthHttpTest extends OAuthAccountTestCase {
	/** Bytes seeded before the native historical version is created. */
	private const HISTORICAL = "Q3 historical\n";
	/** Bytes to preserve in the mandatory pre-restore recovery copy. */
	private const CURRENT = "Q3 current\n";

	/** @return void A historical revision has exact bytes; denied/preview/revoked/missing leave both live tree and stored versions untouched. */
	public function testOAuthRestoresAStoredNativeRevisionAndPreservesTheCurrentCopy(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('files_versions', $this->user), 'Native versions app required');
		Server::get(IAppManager::class)->loadApp('files_versions');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('q3-versions');
			$folder->newFile('control.txt', 'Q3 independent control');
			$file = $folder->newFile('document.txt', self::HISTORICAL);
			$id = (int)$file->getId();
			$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
			$revision = NativeActorContext::run($this->uid, function () use ($root, $manager): string {
				$file = $root->get('q3-versions/document.txt');
				// Explicit fixture time separates stored and current revisions without a sleep or a retry.
				$file->touch(time() - 120);
				$file = $root->get('q3-versions/document.txt');
				$revision = (string)$file->getMTime();
				$manager->createVersion($this->user, $file);
				$file->putContent(self::CURRENT);
				return $revision;
			});
			$file = $root->get('q3-versions/document.txt');
			self::assertInstanceOf(File::class, $file);
			self::assertNotSame($revision, (string)$file->getMTime());
			// Native listing may sync its DB metadata; perform that fixture preparation before the no-effect baseline.
			$versions = $manager->getVersionsForFile($this->user, $file);
			$historical = array_values(array_filter($versions, static fn ($version): bool => (string)$version->getRevisionId() === $revision));
			self::assertTrue(count($historical) === 1, 'Native historical revision must exist before any restore preview');
			$stream = $manager->read($historical[0]);
			self::assertIsResource($stream);
			try {
				self::assertSame(self::HISTORICAL, stream_get_contents($stream));
			} finally {
				fclose($stream);
			}
			$versionFolder = $root->getParent()->get('files_versions');
			$stored = NativeFileTree::readFolder($versionFolder);
			$snapshot = fn (): array => [NativeFileTree::read($this->uid), NativeFileTree::readFolder($root->getParent()->get('files_versions'))];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'restore', true);
			OAuthFilesScopeRefusal::check($client, 'files_version_restore', ['path' => '/q3-versions/document.txt', 'version' => $revision],
				['path' => '/q3-scope-missing/document.txt', 'version' => $revision], 'restore', $snapshot);
			$before = $snapshot();
			$missing = $client->tool('files_version_restore', ['path' => '/q3-versions/document.txt', 'version' => '1', 'confirm' => true]);
			OAuthRefusal::tool($missing);
			self::assertSame($before, $snapshot(), 'A missing historical revision does not create a backup or alter history');
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('files_version_restore',
				['path' => '/q3-versions/document.txt', 'version' => $revision], 'files', 'restore', $snapshot);
			$current = $root->get('q3-versions/document.txt');
			self::assertSame($id, (int)$current->getId());
			self::assertSame(self::HISTORICAL, $current->getContent());
			self::assertSame($revision, $done->json()['version']);
			$settings = json_decode(Server::get(IConfig::class)->getAppValue('mcp', 'backup_settings', '{}'), true, flags: JSON_THROW_ON_ERROR);
			$backup = $done->json()['backup'];
			if (($settings['copies'] ?? true) === true) {
				self::assertNotSame('', $backup, 'Configured pre-restore copy must be reported');
			}
			if ($backup !== '') {
				self::assertSame(self::CURRENT, $root->get(ltrim($backup, '/'))->getContent());
			}
			self::assertSame('Q3 independent control', $root->get('q3-versions/control.txt')->getContent());
			$after = NativeFileTree::readFolder($root->getParent()->get('files_versions'));
			foreach ($stored['q3-versions']['children'] as $name => $version) {
				self::assertSame($version['sha256'], $after['q3-versions']['children'][$name]['sha256'], 'Existing stored revisions remain byte-for-byte intact');
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}
}
