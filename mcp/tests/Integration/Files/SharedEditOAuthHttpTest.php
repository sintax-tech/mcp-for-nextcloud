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
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Constants;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;

/** A real OAuth recipient cannot replace native ACLs with a grant, a plan or shared confirmation. */
final class SharedEditOAuthHttpTest extends OAuthAccountTestCase {
	/** @var IUser|null Native owner independent of the OAuth recipient. */
	private ?IUser $owner = null;

	/** @return void Native deletion retires only these fixture accounts, their shares, files and recovery copies. */
	protected function tearDown(): void {
		try {
			$this->owner?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @return void READ-only and UPDATE revoked after preview refuse; UPDATE plus explicit shared confirmation permits one intended edit. */
	public function testOAuthSharedEditRevalidatesNativeAclAfterItsPlan(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->owner = Server::get(IUserManager::class)->createUser('mcp-it-q3-owner-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->owner);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->owner->getUID());
			$name = 'q3-acl-' . $this->uid . '.txt';
			$file = $root->newFile($name, 'Q3 owner original');
			$fileId = (int)$file->getId();
			$shares = Server::get(IManager::class);
			$created = $shares->createShare($shares->newShare()->setNode($file)->setShareType(IShare::TYPE_USER)
				->setSharedBy($this->owner->getUID())->setSharedWith($this->uid)->setPermissions(Constants::PERMISSION_READ));
			$shareId = $created->getFullId();
			$received = $shares->getShareById($shareId);
			$path = $received->getTarget();
			$read = $client->tool('files_read', ['path' => $path]);
			self::assertTrue($read->ok(), 'Positive OAuth read proves the native received target exists before the negative ACL cases');
			self::assertStringContainsString('Q3 owner original', $read->text());
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'edit', true);
			$args = ['path' => $path, 'content' => 'Q3 recipient revised', 'confirm_shared' => true];
			$snapshot = fn (): array => [NativeFileTree::read($this->owner->getUID()), NativeFileTree::read($this->uid),
				$shares->getShareById($shareId)->getPermissions()];
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('files_edit', $args + ['confirm' => true]), 'Grant and shared confirmation cannot override native READ-only');
			self::assertSame($before, $snapshot());
			$shares->updateShare($shares->getShareById($shareId)->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));
			$before = $snapshot();
			$plan = $client->tool('files_edit', $args);
			self::assertTrue($plan->ok());
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false);
			self::assertSame($before, $snapshot());
			$confirmation = ['confirm' => true] + (isset($plan->structured()['plan_state']) ? ['plan_state' => $plan->structured()['plan_state']] : []);
			$shares->updateShare($shares->getShareById($shareId)->setPermissions(Constants::PERMISSION_READ));
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('files_edit', $args + $confirmation), 'The plan does not retain an UPDATE permission revoked by the native owner');
			self::assertSame($before, $snapshot());
			$shares->updateShare($shares->getShareById($shareId)->setPermissions(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE));
			$before = $snapshot();
			$withoutShared = $client->tool('files_edit', ['path' => $path, 'content' => 'Q3 recipient revised', 'confirm' => true]);
			self::assertTrue($withoutShared->ok(), 'Shared acknowledgement request is a non-error result');
			self::assertTrue($withoutShared->json()['requiresConfirmation'] ?? false);
			self::assertSame('shared', $withoutShared->json()['scope'] ?? null);
			self::assertSame($this->owner->getUID(), $withoutShared->json()['owner'] ?? null);
			self::assertSame($before, $snapshot(), 'A native writable share still needs separate shared confirmation');
			$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('files_edit', $args, 'files', 'edit', $snapshot);
			self::assertSame($fileId, (int)$root->get($name)->getId());
			self::assertSame('Q3 recipient revised', $root->get($name)->getContent());
			self::assertSame(Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE, $shares->getShareById($shareId)->getPermissions());
			$backup = $done->json()['backup'];
			$settings = json_decode(Server::get(IConfig::class)->getAppValue('mcp', 'backup_settings', '{}'), true, flags: JSON_THROW_ON_ERROR);
			if (($settings['copies'] ?? true) === true) {
				self::assertNotSame('', $backup, 'Configured shared-edit recovery copy must exist');
			}
			if ($backup !== '') {
				$recipientRoot = Server::get(IRootFolder::class)->getUserFolder($this->uid);
				self::assertSame('Q3 owner original', $recipientRoot->get(ltrim($backup, '/'))->getContent());
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}
}
