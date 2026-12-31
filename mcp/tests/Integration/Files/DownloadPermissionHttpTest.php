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
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

/** Verifies content delivery against the native attributes of a received share. */
final class DownloadPermissionHttpTest extends OAuthAccountTestCase {
	/** @return void A received share controls MCP reads and checkout issuance and redemption. */
	public function testReceivedShareDownloadPolicy(): void {
		$ownerUid = 'mcp-it-dl-' . bin2hex(random_bytes(6));
		$owner = Server::get(IUserManager::class)->createUser($ownerUid, bin2hex(random_bytes(24)));
		self::assertNotFalse($owner);
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$tokens = $session->authorize();
			$client = $session->mcp($tokens);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'read', true);
			$policy->setGrant($this->uid, 'files', 'edit', true);
			$bytes = 'Download policy fixture';
			$folder = Server::get(IRootFolder::class)->getUserFolder($ownerUid);
			$manager = Server::get(IManager::class);
			$share = $manager->newShare()->setNode($folder->newFile('download-policy.txt', $bytes))
				->setShareType(IShare::TYPE_USER)->setSharedBy($ownerUid)->setSharedWith($this->uid)
				->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE);
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', true));
			$share = $manager->createShare($share);
			$manager->acceptShare($share, $this->uid);
			$path = $share->getTarget();
			$args = ['path' => $path];

			self::assertSame($bytes, $client->tool('files_read', $args)->structured()['text']);
			$embedded = $client->tool('files_download', $args);
			self::assertTrue($embedded->ok(), $embedded->raw);
			$resources = array_values(array_filter($embedded->result()['content'], static fn (array $block): bool => $block['type'] === 'resource'));
			self::assertSame(base64_encode($bytes), $resources[0]['resource']['blob']);
			self::assertSame($bytes, $this->resource($tokens['access_token'], $path)['result']['contents'][0]['text']);
			$issued = $client->write('files_checkout', $args);
			self::assertTrue($issued->ok(), $issued->raw);
			$url = CheckoutCapabilityHttp::url($issued->json(), 'download_url');
			$download = CheckoutCapabilityHttp::request('GET', $url);
			self::assertSame(200, $download['status']);
			self::assertSame($bytes, $download['body']);
			$pending = $client->write('files_checkout', $args);
			self::assertTrue($pending->ok(), $pending->raw);
			$pendingUrl = CheckoutCapabilityHttp::url($pending->json(), 'download_url');

			$share = $manager->getShareById($share->getFullId());
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', false));
			$manager->updateShare($share);
			$search = $client->tool('files_search', ['query' => basename($path), 'mode' => 'name']);
			self::assertTrue($search->ok(), $search->raw);
			self::assertContains($path, array_column($search->json()['files'], 'path'));
			$read = $client->tool('files_read', $args);
			self::assertTrue($read->isError());
			self::assertStringNotContainsString($bytes, $read->raw);
			$embedded = $client->tool('files_download', $args);
			self::assertTrue($embedded->isError(), $embedded->raw);
			self::assertStringContainsString('Downloading the contents of this item is not allowed.', $embedded->text());
			self::assertStringNotContainsString($bytes, $embedded->raw);
			self::assertStringNotContainsString(base64_encode($bytes), $embedded->raw);
			$resource = $this->resource($tokens['access_token'], $path);
			self::assertArrayHasKey('error', $resource);
			self::assertStringNotContainsString($bytes, json_encode($resource, JSON_THROW_ON_ERROR));
			$checkout = $client->write('files_checkout', $args);
			self::assertTrue($checkout->isError());
			self::assertStringNotContainsString('download_url', $checkout->raw);
			$download = CheckoutCapabilityHttp::request('GET', $pendingUrl);
			self::assertSame(404, $download['status']);
			self::assertStringNotContainsString($bytes, $download['body']);
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				$session->close($failure);
			} finally {
				$owner->delete();
			}
		}
	}

	/** @return void A received note can move within its share and stays there when an external move is refused. */
	public function testRestrictedNotesMoveStaysInsideTheShare(): void {
		$ownerUid = 'mcp-it-dl-notes-' . bin2hex(random_bytes(6));
		$owner = Server::get(IUserManager::class)->createUser($ownerUid, bin2hex(random_bytes(24)));
		self::assertNotFalse($owner);
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			Server::get(IConfig::class)->setUserValue($this->uid, 'notes', 'settings', '{"notesPath":""}');
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'notes', 'read', true);
			$policy->setGrant($this->uid, 'notes', 'move', true);
			$roots = Server::get(IRootFolder::class);
			$folder = $roots->getUserFolder($ownerUid)->newFolder('restricted-notes');
			$folder->newFolder('archive');
			$note = $folder->newFile('meeting.md', 'Restricted meeting notes');
			$manager = Server::get(IManager::class);
			$share = $manager->newShare()->setNode($folder)
				->setShareType(IShare::TYPE_USER)->setSharedBy($ownerUid)->setSharedWith($this->uid)
				->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE);
			$share->setAttributes($share->newAttributes()->setAttribute('permissions', 'download', false));
			$share = $manager->acceptShare($manager->createShare($share), $this->uid);
			$args = ['id' => (int)$note->getId()];

			$refused = $client->write('notes_move', $args + ['category' => 'personal-notes']);
			self::assertTrue($refused->isError(), $refused->raw);
			self::assertStringContainsString('Downloading the contents of this item is not allowed.', $refused->text());
			self::assertFalse($roots->getUserFolder($this->uid)->nodeExists('personal-notes'));
			self::assertTrue($folder->nodeExists('meeting.md'));

			$moved = $client->write('notes_move', $args + ['category' => ltrim($share->getTarget(), '/') . '/archive']);
			self::assertTrue($moved->ok(), $moved->raw);
			self::assertFalse($folder->nodeExists('meeting.md'));
			self::assertTrue($folder->nodeExists('archive/meeting.md'));
			self::assertTrue($client->tool('notes_read', $args)->isError());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				$session->close($failure);
			} finally {
				$owner->delete();
			}
		}
	}

	/**
	 * @param string $token The disposable actor's OAuth access token.
	 * @param string $path The path of the shared file in the recipient's tree.
	 * @return array<string, mixed> The JSON-RPC response.
	 */
	private function resource(string $token, string $path): array {
		$uri = 'nc://files/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json, text/event-stream',
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => $uri]], JSON_THROW_ON_ERROR));
		return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
	}
}
