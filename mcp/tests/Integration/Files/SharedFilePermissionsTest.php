<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCP\Constants;
use OCP\Server;
use OCP\Share\IManager;
use PHPUnit\Framework\Attributes\DataProvider;

/** Real single-file mounts must advertise content permission consistently with native DAV on NC34/35. */
final class SharedFilePermissionsTest extends ExclusionTestCase {
	/** @return iterable<string,array{string,bool}> Independent credentials and read/edit shares. */
	public static function shares(): iterable {
		foreach (['basic', 'bearer'] as $kind) {
			yield $kind . '-read' => [$kind, false];
			yield $kind . '-edit' => [$kind, true];
		}
	}

	/**
	 * @param string $kind Native app password or OAuth bearer.
	 * @param bool $writable Whether the owner grants content updates.
	 * @return void
	 */
	#[DataProvider('shares')]
	public function testSingleFileMountContentPermission(string $kind, bool $writable): void {
		$file = $this->makeFile('home', 'permission-' . $this->run . '.txt', 'original content');
		$share = $this->shareToUser($file, self::ALICE, self::BOB);
		$manager = Server::get(IManager::class);
		$share = $manager->getShareById($share->getFullId());
		$bits = Constants::PERMISSION_READ | ($writable ? Constants::PERMISSION_UPDATE : 0);
		$share->setPermissions($bits);
		$manager->updateShare($share);
		self::assertSame($bits, $manager->getShareById($share->getFullId())->getPermissions());
		$path = $share->getTarget();
		$client = $this->mcp(self::BOB, $kind);
		// Listing the parent is the regression: core injects mount UPDATE into this node snapshot.
		$list = $client->tool('files_list', ['path' => dirname($path)]);
		self::assertTrue($list->ok(), $list->describe());
		$this->assertEntry($list->json(), $path, $writable);
		$tree = $client->tool('files_tree', ['path' => dirname($path), 'depth' => 1]);
		self::assertTrue($tree->ok(), $tree->describe());
		$this->assertEntry($tree->json()['entries'], $path, $writable);
		$search = $client->tool('files_search', ['query' => basename($path), 'mode' => 'name']);
		self::assertTrue($search->ok(), $search->describe());
		$this->assertEntry($search->json()['files'], $path, $writable);
		$read = $client->tool('files_read', ['path' => $path]);
		self::assertTrue($read->ok(), $read->describe());
		self::assertSame($writable, $read->structured()['access']['permissions']['update']);
		self::assertSame('original content', $read->structured()['text']);
		$this->assertDav($path, $bits, $writable);
		if ($writable) {
			$write = $client->write('files_edit', ['path' => $path, 'content' => 'updated content', 'confirm_shared' => true]);
			self::assertTrue($write->ok(), $write->describe());
			self::assertSame('updated content', $this->node(self::ALICE, $this->path('home', $file->getName()))->getContent());
		} else {
			foreach (['files_edit' => ['content' => 'changed'], 'files_replace' => ['old' => 'original', 'new' => 'changed'],
				'files_checkout' => []] as $tool => $arguments) {
				$reply = $client->write($tool, ['path' => $path, 'confirm_shared' => true] + $arguments);
				self::assertTrue($reply->isError(), $tool . ': ' . $reply->describe());
				self::assertStringContainsString(CommonMessages::forbidden(), $reply->text(), $tool);
			}
			self::assertSame('original content', $this->node(self::ALICE, $this->path('home', $file->getName()))->getContent());
		}
	}

	/** @return void Folder mount UPDATE remains a mount operation, while its child remains read only. */
	public function testSharedFolderAndDescendantKeepTheirNativeMeaning(): void {
		$file = $this->makeFile('home', 'folder/child.txt', 'child content');
		$share = $this->shareToUser($file->getParent(), self::ALICE, self::BOB);
		$manager = Server::get(IManager::class);
		$share = $manager->getShareById($share->getFullId());
		$share->setPermissions(Constants::PERMISSION_READ);
		$manager->updateShare($share);
		$path = $share->getTarget();
		$list = $this->mcp(self::BOB)->tool('files_list', ['path' => dirname($path)]);
		self::assertTrue($list->ok(), $list->describe());
		$this->assertEntry($list->json(), $path, true);
		$children = $this->mcp(self::BOB)->tool('files_list', ['path' => $path]);
		self::assertTrue($children->ok(), $children->describe());
		$this->assertEntry($children->json(), $path . '/child.txt', false);
		$newPath = $path . '/new-upload.txt';
		self::assertFalse($this->exists(self::BOB, $newPath));
		$upload = $this->mcp(self::BOB)->write('files_upload', ['path' => $newPath, 'confirm_shared' => true]);
		self::assertTrue($upload->isError(), $upload->describe());
		self::assertStringContainsString(CommonMessages::forbidden(), $upload->text());
		self::assertFalse($this->exists(self::BOB, $newPath));
	}

	/**
	 * @param list<array<string,mixed>> $entries MCP entries from listing, tree or search.
	 * @param string $path Received path whose entry must exist.
	 * @param bool $writable Expected content UPDATE, or unchanged folder mount UPDATE.
	 * @return void
	 */
	private function assertEntry(array $entries, string $path, bool $writable): void {
		$found = array_values(array_filter($entries, static fn (array $entry): bool => $entry['path'] === $path));
		self::assertCount(1, $found, $path);
		self::assertTrue($found[0]['access']['permissions']['read']);
		self::assertSame($writable, $found[0]['access']['permissions']['update']);
	}

	/**
	 * @param string $path Received single-file mount.
	 * @param int $bits Persisted share permissions.
	 * @param bool $writable Expected DAV content-write flag.
	 * @return void
	 */
	private function assertDav(string $path, int $bits, bool $writable): void {
		// MCP OAuth tokens belong to this connector; DAV uses the actor's native app password.
		$login = $this->login(self::BOB, 'basic');
		$url = Http::BASE . '/remote.php/dav/files/' . rawurlencode(self::BOB) . '/'
			. implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
		$body = '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:ocs="http://open-collaboration-services.org/ns"><d:prop><oc:permissions/><ocs:share-permissions/></d:prop></d:propfind>';
		$response = Http::request('PROPFIND', $url, ['Authorization: ' . $login->authorization(), 'Depth: 0', 'Content-Type: application/xml'], $body);
		self::assertSame(207, $response['status'], $response['body']);
		$xml = new \SimpleXMLElement($response['body']);
		$xml->registerXPathNamespace('oc', 'http://owncloud.org/ns');
		$xml->registerXPathNamespace('ocs', 'http://open-collaboration-services.org/ns');
		$flags = (string)$xml->xpath('//oc:permissions')[0];
		self::assertStringContainsString('N', $flags);
		self::assertSame($writable, str_contains($flags, 'W'));
		self::assertSame($bits, (int)(string)$xml->xpath('//ocs:share-permissions')[0]);
	}
}
