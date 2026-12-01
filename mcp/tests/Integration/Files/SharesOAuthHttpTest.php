<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthFilesScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;

/** OAuth share/unshare for user and password-protected link grants; no token/password is stored in snapshots. */
final class SharesOAuthHttpTest extends OAuthAccountTestCase {
	/** @var IUser|null Disposable native recipient, with Basic used solely for independent native DAV readback. */
	private ?IUser $recipient = null;

	/** @return iterable<string,array{bool,string,int}> Link flag, independent grant and native share type. */
	public static function recipients(): iterable {
		yield 'user share grant' => [false, 'share', IShare::TYPE_USER];
		yield 'public link grant' => [true, 'link', IShare::TYPE_LINK];
	}

	/** @return void Native account deletion removes only this scene's users, shares and files. */
	protected function tearDown(): void {
		try {
			$this->recipient?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @param bool $link Public link instead of a user share. @param string $grant Its individual gate. @param int $type Native type. @return void Two explicit confirmations create/remove only the intended share and retain source bytes. */
	#[DataProvider('recipients')]
	public function testOAuthShareAndUnshareHaveNativePermissionAndOwnershipReadbacks(bool $link, string $grant, int $type): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->recipient = Server::get(IUserManager::class)->createUser('mcp-it-q3-share-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->recipient);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$name = 'q3-shared-' . $this->uid . '.txt';
			$file = $root->newFile($name, 'Q3 shared bytes');
			$fileId = (int)$file->getId();
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'share', false);
			$policy->setGrant($this->uid, 'files', 'link', false);
			$snapshot = fn (): array => ['owner' => NativeFileTree::read($this->uid), 'recipient' => NativeFileTree::read($this->recipient->getUID()),
				'shares' => $this->shares($file)];
			$args = ['path' => '/' . $name, 'with' => $link ? 'link' : 'user:' . $this->recipient->getUID(), 'permission' => 'view'];
			if ($link) {
				$args['password'] = true;
			}
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			OAuthFilesScopeRefusal::check($client, 'files_share', $args, array_replace($args, ['path' => '/q3-scope-missing/shared.txt']), $grant, $snapshot);
			$created = $flow->confirm('files_share', $args, 'files', $grant, $snapshot);
			$manager = Server::get(IManager::class);
			$native = array_values($manager->getSharesBy($this->uid, $type, $file, true, -1, 0));
			self::assertTrue(count($native) === 1, 'Exactly one native share exists');
			$share = $manager->getShareById($native[0]->getFullId());
			self::assertSame($share->getFullId(), $created->json()['shareId']);
			self::assertSame($fileId, (int)$share->getNodeId());
			self::assertSame($this->uid, $share->getShareOwner());
			self::assertSame($this->uid, $share->getSharedBy());
			self::assertSame(Constants::PERMISSION_READ, $share->getPermissions());
			$credential = null;
			$url = null;
			if ($link) {
				self::assertNotEmpty($share->getToken());
				self::assertNotEmpty($share->getPassword());
			} else {
				self::assertSame($this->recipient->getUID(), $share->getSharedWith());
				// Basic is only the native readback credential. Every MCP effect above/below uses HTTP OAuth/PKCE.
				$credential = LoginFactory::basic($this->recipient->getUID());
				$segments = array_map('rawurlencode', explode('/', ltrim($share->getTarget(), '/')));
				$url = Http::BASE . '/remote.php/dav/files/' . rawurlencode($this->recipient->getUID()) . '/' . implode('/', $segments);
				$get = Http::request('GET', $url, ['Authorization: ' . $credential->authorization()]);
				self::assertSame(200, $get['status']);
				self::assertSame('Q3 shared bytes', $get['body']);
			}
			$missingShare = explode(':', $share->getFullId(), 2)[0] . ':2147483000';
			OAuthFilesScopeRefusal::check($client, 'files_unshare', ['shareId' => $share->getFullId()], ['shareId' => $missingShare], $grant, $snapshot);
			$flow->confirm('files_unshare', ['shareId' => $share->getFullId()], 'files', $grant, $snapshot);
			self::assertSame([], $this->shares($file));
			self::assertSame($fileId, (int)$root->get($name)->getId());
			self::assertSame('Q3 shared bytes', $root->get($name)->getContent());
			if ($credential !== null && $url !== null) {
				$get = Http::request('GET', $url, ['Authorization: ' . $credential->authorization()]);
				self::assertContains($get['status'], [403, 404], 'A fresh native recipient request no longer reaches the removed share');
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param Node $node Owned fixture source. @return array<string,array<string,mixed>> Native share metadata with no link token, password or password hash. */
	private function shares(Node $node): array {
		$out = [];
		foreach ([IShare::TYPE_USER, IShare::TYPE_LINK] as $type) {
			foreach (Server::get(IManager::class)->getSharesBy($this->uid, $type, $node, true, -1, 0) as $share) {
				$out[$share->getFullId()] = ['id' => $share->getFullId(), 'node' => (int)$share->getNodeId(), 'type' => $share->getShareType(),
					'owner' => $share->getShareOwner(), 'by' => $share->getSharedBy(), 'with' => $share->getSharedWith(),
					'permissions' => $share->getPermissions(), 'expires' => $share->getExpirationDate()?->format('Y-m-d')];
			}
		}
		ksort($out);
		return $out;
	}
}
