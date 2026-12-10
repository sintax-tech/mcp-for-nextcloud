<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{McpClient, OAuthConsentSession, OAuthRefusal, OAuthResourceScopes};
use OCP\Files\IRootFolder;
use OCP\Server;
use OCP\SystemTag\{ISystemTagManager, ISystemTagObjectMapper};

/** The OAuth endpoint applies the same scope and exclusions to browser rows, legacy text and previews. */
final class FilesBrowserHttpTest extends OAuthAccountTestCase {
	/** @return void Native scope and an exclusion tag are both effective before page selection. */
	public function testBrowserRowsAndPreviewsMatchNativeAccess(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$allowed = $root->newFolder('AP3 allowed');
			$outside = $root->newFolder('AP3 outside');
			$shown = $allowed->newFile('AP3 revisão & orçamento #01.txt', 'Example budget notes.');
			$hidden = $allowed->newFile('AP3 hidden.txt', 'Hidden note.');
			$outside->newFile('AP3 outside.txt', 'Out-of-scope note.');

			$tags = Server::get(ISystemTagManager::class);
			$guard = Server::get(VisibilityGuard::class);
			$previous = $guard->getHiddenTagIds();
			$tagId = (string)$tags->createTag('mcp-it-ap3-' . bin2hex(random_bytes(5)), true, true)->getId();
			try {
				Server::get(ISystemTagObjectMapper::class)->assignTags((string)$hidden->getId(), 'files', [$tagId]);
				$guard->setHiddenTagIds([...$previous, $tagId]);
				(new OAuthResourceScopes($this->uid))->run(function (OAuthResourceScopes $scopes) use ($allowed, $shown, $client): void {
					$scopes->set('files', [(string)$allowed->getId()]);
					$this->assertBrowserAccess($client, (string)$allowed->getId(), (string)$shown->getId());
				});
			} finally {
				try { $guard->setHiddenTagIds($previous); }
				finally { $tags->deleteTags([$tagId]); }
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/**
	 * @param McpClient $client authorized bearer client
	 * @param string $folderId scoped native folder ID
	 * @param string $shownId native ID of the only visible file in the scope
	 * @return void
	 */
	private function assertBrowserAccess(McpClient $client, string $folderId, string $shownId): void {
		$folder = '/AP3 allowed';
		$file = $folder . '/AP3 revisão & orçamento #01.txt';
		$legacy = $client->tool('files_list', ['path' => '/']);
		self::assertTrue($legacy->ok(), $legacy->describe());
		self::assertSame([$folder], array_column($legacy->json(), 'path'));
		self::assertSame([], $legacy->structured());
		foreach ([
			['files_list', ['path' => '/', 'limit' => 25], [$folder], [$folderId]],
			['files_list', ['path' => $folder, 'limit' => 1], [$file], [$shownId]],
			['files_search', ['query' => '.txt', 'mode' => 'name'], [$file], [$shownId]],
			['files_tree', ['path' => $folder, 'limit' => 1], [$file], [$shownId]],
		] as [$tool, $args, $paths, $ids]) {
			$reply = $client->tool($tool, $args);
			self::assertTrue($reply->ok(), $reply->describe());
			$page = $reply->structured()['filesBrowser'];
			self::assertSame($paths, array_column($page['entries'], 'path'));
			self::assertSame($ids, array_column($page['entries'], 'id'));
			if ($tool === 'files_list') {
				self::assertFalse($page['hasMore']);
				self::assertFalse($reply->json()['hasMore']);
			}
			self::assertNull($page['nextOffset'] ?? null);
			self::assertFalse($page['truncated'] ?? false);
			self::assertStringNotContainsString('AP3 hidden.txt', $reply->text());
			self::assertStringNotContainsString('AP3 outside', $reply->text());
		}

		self::assertSame('Example budget notes.', $client->tool('files_read', ['path' => $file])->text());
		foreach ([$folder . '/AP3 hidden.txt', '/AP3 outside/AP3 outside.txt'] as $path) {
			$refused = $client->tool('files_read', ['path' => $path]);
			OAuthRefusal::tool($refused);
			$missing = $client->tool('files_read', ['path' => $folder . '/absent.txt']);
			self::assertSame($missing->fingerprint(), $refused->fingerprint());
		}
	}
}
