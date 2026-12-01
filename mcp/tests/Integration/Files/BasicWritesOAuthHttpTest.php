<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/** Seven basic Files writes with HTTP consent/PKCE and independent live-tree/backup/trash observations. */
final class BasicWritesOAuthHttpTest extends OAuthAccountTestCase {
	/** Native original of every source fixture; no tool receipt supplies this oracle. */
	private const ORIGINAL = "alpha\nbeta\n";
	/** @var IUser|null Other disposable Files owner. */
	private ?IUser $other = null;

	/** @return iterable<string,array{string,string,array<string,mixed>,string}> Tool, grant, intended call and expected live path. */
	public static function writes(): iterable {
		yield 'mkdir' => ['files_mkdir', 'create', ['path' => '/q3-files/new-folder'], 'q3-files/new-folder'];
		yield 'create' => ['files_create', 'create', ['path' => '/q3-files/created.txt', 'content' => 'Q3 new bytes'], 'q3-files/created.txt'];
		yield 'copy' => ['files_copy', 'create', ['from' => '/q3-files/source.txt', 'to' => '/q3-files/copied.txt'], 'q3-files/copied.txt'];
		yield 'move' => ['files_move', 'move', ['from' => '/q3-files/source.txt', 'to' => '/q3-files/moved.txt'], 'q3-files/moved.txt'];
		yield 'edit' => ['files_edit', 'edit', ['path' => '/q3-files/source.txt', 'content' => "Q3 revised\n"], 'q3-files/source.txt'];
		yield 'replace' => ['files_replace', 'edit', ['path' => '/q3-files/source.txt', 'old' => 'alpha', 'new' => 'gamma'], 'q3-files/source.txt'];
		yield 'delete' => ['files_delete', 'delete', ['path' => '/q3-files/source.txt'], 'q3-files/source.txt'];
	}

	/** @return void Native deletion of these disposable accounts owns all their files, backups and trash. */
	protected function tearDown(): void {
		try {
			$this->other?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @param string $tool Published write. @param string $grant Individual grant. @param array<string,mixed> $arguments Intent. @param string $path Expected path. @return void Refusals/preview preserve both complete native trees. */
	#[DataProvider('writes')]
	public function testOAuthBasicWriteHasTheIntendedNativeIdentityBytesAndRecovery(string $tool, string $grant, array $arguments, string $path): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-files-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			$roots = Server::get(IRootFolder::class);
			$root = $roots->getUserFolder($this->uid);
			$root->newFolder('q3-files')->newFile('source.txt', self::ORIGINAL);
			$roots->getUserFolder($this->other->getUID())->newFolder('q3-control')->newFile('foreign.txt', 'Q3 foreign bytes');
			$otherBefore = NativeFileTree::read($this->other->getUID());
			$source = NativeFileTree::read($this->uid)['q3-files']['children']['source.txt'];
			$snapshot = fn (): array => [NativeFileTree::read($this->uid), NativeFileTree::read($this->other->getUID())];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', $grant, true);
			$before = $snapshot();
			$foreignPath = '/../' . $this->other->getUID() . '/files/q3-control/foreign.txt';
			$foreignArgs = array_replace($arguments, [isset($arguments['from']) ? 'from' : 'path' => $foreignPath, 'confirm' => true]);
			$foreign = $client->tool($tool, $foreignArgs);
			OAuthRefusal::argument($foreign, 'must stay inside your folder: no parent (..) segments or control characters');
			self::assertStringNotContainsString('Q3 foreign bytes', $foreign->fingerprint());
			self::assertSame($before, $snapshot());
			if (!in_array($tool, ['files_mkdir', 'files_create'], true)) {
				OAuthRefusal::tool($client->tool($tool, $arguments + ['etag' => 'q3-stale', 'confirm' => true]));
				self::assertSame($before, $snapshot());
				$arguments['etag'] = $source['etag'];
			}
			if (in_array($tool, ['files_mkdir', 'files_replace', 'files_delete'], true)) {
				OAuthFilesScopeRefusal::check($client, $tool, $arguments, array_replace($arguments, ['path' => '/q3-scope-missing/source.txt']), $grant, $snapshot);
			}
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm($tool, $arguments, 'files', $grant, $snapshot);
			if ($tool === 'files_delete') {
				self::assertFalse($root->nodeExists($path));
				$this->restore('source.txt');
				self::assertSame(self::ORIGINAL, $root->get($path)->getContent(), 'Native trash restores the exact original bytes');
			} elseif ($tool === 'files_mkdir') {
				self::assertInstanceOf(Folder::class, $root->get($path));
				self::assertSame([], $root->get($path)->getDirectoryListing());
			} else {
				$file = $root->get($path);
				self::assertInstanceOf(File::class, $file);
				$expected = match ($tool) {
					'files_create' => 'Q3 new bytes', 'files_edit' => "Q3 revised\n", 'files_replace' => "gamma\nbeta\n", default => self::ORIGINAL,
				};
				self::assertSame($expected, $file->getContent());
				if ($tool === 'files_copy') {
					self::assertNotSame($source['id'], (int)$file->getId());
					self::assertSame(self::ORIGINAL, $root->get('q3-files/source.txt')->getContent());
				} elseif ($tool !== 'files_create') {
					self::assertSame($source['id'], (int)$file->getId());
				}
				if ($tool === 'files_move') {
					self::assertFalse($root->nodeExists('q3-files/source.txt'));
				}
				if (in_array($tool, ['files_edit', 'files_replace'], true)) {
					$settings = json_decode(Server::get(IConfig::class)->getAppValue('mcp', 'backup_settings', '{}'), true, flags: JSON_THROW_ON_ERROR);
					$backup = $done->json()['backup'];
					if (($settings['copies'] ?? true) === true) {
						self::assertNotSame('', $backup, 'Configured mandatory pre-write copy must exist');
					}
					if ($backup !== '') {
						self::assertSame(self::ORIGINAL, $root->get(ltrim($backup, '/'))->getContent());
					}
				}
			}
			self::assertSame($otherBefore, NativeFileTree::read($this->other->getUID()));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $name Deleted fixture basename. @return void One explicit native restore, never a product retry or rollback. */
	private function restore(string $name): void {
		NativeActorContext::run($this->uid, function () use ($name): void {
			$manager = Server::get('OCA\\Files_Trashbin\\Trash\\ITrashManager');
			$items = array_values(array_filter($manager->listTrashRoot($this->user), static fn ($item): bool => $item->getName() === $name));
			self::assertCount(1, $items);
			$manager->restoreItem($items[0]);
		});
	}
}
