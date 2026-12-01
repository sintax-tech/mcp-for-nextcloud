<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{NativeFileTree, OAuthConsentSession, OAuthFilesScopeRefusal, OAuthWriteLifecycle};
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\ITagManager;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\{IManager, IShare};

/** Real HTTP OAuth changes the actor's favorites on a file, folder and READ-only received child, never the owner's. */
final class FavoriteOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void True/false and no-op, denied/revoked grant, personal isolation, native ACL/identity/bytes preservation. */
	public function testOAuthFavoritesArePersonalForOwnAndReceivedNodes(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$roots = Server::get(IRootFolder::class);
			$home = $roots->getUserFolder($this->uid);
			$file = $home->newFile('q3-favorite.txt', 'Q3 own bytes');
			$folder = $home->newFolder('q3-favorite-folder');
			$sharedFolder = $roots->getUserFolder($other->getUID())->newFolder('q3-favorite-' . $this->uid);
			$received = $sharedFolder->newFile('received.txt', 'Q3 other owner bytes');
			$shares = Server::get(IManager::class);
			$share = $shares->createShare($shares->newShare()->setNode($sharedFolder)->setShareType(IShare::TYPE_USER)
				->setSharedBy($other->getUID())->setSharedWith($this->uid)->setPermissions(Constants::PERMISSION_READ));
			self::assertSame(Constants::PERMISSION_READ, $shares->getShareById($share->getFullId())->getPermissions(), 'Native folder share persisted READ only');
			$target = rtrim($shares->getShareById($share->getFullId())->getTarget(), '/') . '/received.txt';
			self::assertTrue(Server::get(ITagManager::class)->load('files', [], false, $other->getUID())->addToFavorites($received->getId()));
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'read', true);
			$listing = $client->tool('files_list', ['path' => dirname($target)]);
			self::assertTrue($listing->ok(), $listing->describe());
			$entry = array_values(array_filter($listing->json(), static fn (array $item): bool => $item['name'] === 'received.txt'));
			self::assertCount(1, $entry, 'Positive OAuth read reaches the child of the native received target');
			self::assertFalse($entry[0]['access']['permissions']['update'], 'The child has the native READ-only ACL');
			$ownFavoritesBefore = $this->favorites($this->uid);
			$otherFavorites = $this->favorites($other->getUID());
			$snapshot = fn (): array => [$this->favorites($this->uid), $this->favorites($other->getUID()), NativeFileTree::read($this->uid), NativeFileTree::read($other->getUID()),
				$shares->getShareById($share->getFullId())->getPermissions()];
			$filesBefore = array_slice($snapshot(), 2);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			OAuthFilesScopeRefusal::check($client, 'files_set_favorite', ['path' => '/q3-favorite.txt', 'favorite' => true],
				['path' => '/q3-scope-missing/favorite.txt', 'favorite' => true], 'favorites', $snapshot);
			foreach ([['/q3-favorite.txt', (int)$file->getId()], ['/q3-favorite-folder', (int)$folder->getId()], [$target, (int)$received->getId()]] as [$path, $id]) {
				foreach ([true, false] as $favorite) {
					$args = ['path' => $path, 'favorite' => $favorite];
					$done = $flow->confirm('files_set_favorite', $args, 'files', 'favorites', $snapshot)->json();
					self::assertSame(['changed', true, $favorite, true], [$done['outcome'], $done['changed'], $done['favorite'], $done['verified']]);
					self::assertSame($favorite, in_array($id, $this->favorites($this->uid), true));
					$before = $snapshot();
					$noop = $flow->confirm('files_set_favorite', $args, 'files', 'favorites', $snapshot)->json();
					self::assertSame(['nothing_to_do', false, $favorite, true], [$noop['outcome'], $noop['changed'], $noop['favorite'], $noop['verified']]);
					self::assertSame($before, $snapshot(), 'A separately approved no-op changes nothing');
					self::assertSame($otherFavorites, $this->favorites($other->getUID()));
				}
			}
			self::assertSame($ownFavoritesBefore, $this->favorites($this->uid));
			self::assertSame($filesBefore, array_slice($snapshot(), 2), 'Files identities, bytes, ETags and native share ACL are unchanged');
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			try { $other?->delete(); }
			catch (\Throwable $cleanup) {
				$failure ??= $cleanup;
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 favorite cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param string $uid Disposable actor. @return list<int> Read from a new native personal store on each observation. */
	private function favorites(string $uid): array {
		$ids = Server::get(ITagManager::class)->load('files', [], false, $uid)->getFavorites();
		self::assertIsArray($ids);
		$ids = array_map('intval', $ids); sort($ids);
		return $ids;
	}
}
