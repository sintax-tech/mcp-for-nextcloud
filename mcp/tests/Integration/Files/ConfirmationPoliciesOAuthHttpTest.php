<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicies, ConfirmationPolicy};
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\Files\{Folder, IRootFolder};
use OCP\Server;
use OCP\Share\{IManager, IShare};

/** Checks real effects and the inherited public share boundary over the authenticated MCP endpoint. */
final class ConfirmationPoliciesOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void */
	public function testPrivateCreationAndSelfNotificationUseLivePolicies(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$policies = Server::get(ConfirmationPolicies::class);
		$grants = Server::get(GrantPolicy::class);
		$ids = [];
		$share = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('cp-86');
			$root->newFolder('cp-86-other');
			$grants->setGrant($this->uid, 'files', 'create', true);
			$grants->setGrant($this->uid, 'files', 'delete', true);
			$grants->setGrant($this->uid, 'notifications', 'send', true);

			$args = ['path' => '/cp-86/report.md', 'content' => 'Test report'];
			$initial = $client->tool('files_create', $args);
			self::assertTrue($initial->structured()['requiresConfirmation'] ?? false, $initial->describe());
			self::assertFalse($folder->nodeExists('report.md'));
			$ids['files_create'] = $policies->add(ConfirmationPolicy::fromArray([
				'operation' => 'files_create', 'users' => [$this->uid], 'folder' => '/cp-86', 'maxBytes' => 50, 'extensions' => ['md'],
			]));
			$ids['files_mkdir'] = $policies->add(ConfirmationPolicy::fromArray([
				'operation' => 'files_mkdir', 'users' => [$this->uid], 'folder' => '/cp-86',
			]));
			$ids['notifications_send'] = $policies->add(ConfirmationPolicy::fromArray([
				'operation' => 'notifications_send', 'users' => [$this->uid],
			]));

			$newFile = $client->tool('files_create', $args);
			self::assertTrue($newFile->ok(), $newFile->describe());
			self::assertSame($ids['files_create'], $newFile->json()['confirmationWaivedBy'] ?? null, $newFile->describe());
			self::assertSame($args['content'], $folder->get('report.md')->getContent());
			self::assertTrue($client->tool('files_create', $args)->isError());
			$outsideScope = $client->tool('files_create', ['path' => '/cp-86-other/report.md', 'content' => 'x']);
			self::assertTrue($outsideScope->structured()['requiresConfirmation'] ?? false, $outsideScope->describe());
			$delete = $client->tool('files_delete', ['path' => $args['path']]);
			self::assertTrue($delete->structured()['requiresConfirmation'] ?? false, $delete->describe());
			$outside = $root->get('cp-86-other');
			$outsideDisk = $outside->getStorage()->getLocalFile($outside->getInternalPath());
			$folderDisk = $folder->getStorage()->getLocalFile($folder->getInternalPath());
			$link = $folderDisk . '/alias.md';
			self::assertTrue(symlink($outsideDisk . '/escaped.md', $link));
			try {
				$alias = $client->tool('files_create', ['path' => '/cp-86/alias.md', 'content' => 'x']);
				self::assertTrue($alias->isError() || ($alias->structured()['requiresConfirmation'] ?? false), $alias->describe());
				self::assertFileDoesNotExist($outsideDisk . '/escaped.md');
			} finally {
				unlink($link);
			}
			$mkdir = $client->tool('files_mkdir', ['path' => '/cp-86/nested']);
			self::assertSame($ids['files_mkdir'], $mkdir->json()['confirmationWaivedBy'] ?? null, $mkdir->describe());
			self::assertInstanceOf(Folder::class, $folder->get('nested'));

			$shares = Server::get(IManager::class);
			$share = $shares->createShare($shares->newShare()->setNode($folder)->setShareType(IShare::TYPE_LINK)
				->setPermissions(\OCP\Constants::PERMISSION_READ)->setSharedBy($this->uid));
			$public = $client->tool('files_create', ['path' => '/cp-86/nested/blocked.md', 'content' => 'x']);
			self::assertTrue($public->structured()['requiresConfirmation'] ?? false, $public->describe());
			self::assertFalse($root->nodeExists('cp-86/nested/blocked.md'));

			$notification = $client->tool('notifications_send', ['subject' => 'CP-86 integration']);
			self::assertSame('sent', $notification->json()['outcome'] ?? null, $notification->describe());
			self::assertSame($ids['notifications_send'], $notification->json()['confirmationWaivedBy']);
			$policies->revoke($ids['notifications_send']);
			$revoked = $client->tool('notifications_send', ['subject' => 'CP-86 revoked']);
			self::assertTrue($revoked->structured()['requiresConfirmation'] ?? false, $revoked->describe());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				if ($share !== null) {
					Server::get(IManager::class)->deleteShare($share);
				}
				foreach ($ids as $id) {
					$policies->revoke($id);
				}
			} finally {
				$session->close($failure);
			}
		}
	}
}
