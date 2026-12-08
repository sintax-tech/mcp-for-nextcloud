<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use Closure;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{McpClient, NativeFileTree, OAuthConsentSession};
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;

/** Actual HTTP OAuth plus a shared native group and another owner's private control room. */
abstract class OAuthTalkTestCase extends OAuthAccountTestCase {
	/** @param Closure(McpClient,string,string,string,Closure():array):void $work OAuth client, fresh other UID, common/private tokens and native no-effect snapshot. @return void Rooms are discovered by ownership namespace even when an effect receipt was lost. */
	protected function withTalk(Closure $work): void {
		$apps = Server::get(IAppManager::class);
		self::assertTrue($apps->isEnabledForUser('spreed', $this->user), 'The official Q3 cell must provision pinned Talk');
		$apps->loadApp('spreed');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$common = OAuthTalkFixture::run($this->uid, 'seed', ['participants' => [$other->getUID()]])['token'];
			$private = OAuthTalkFixture::run($other->getUID(), 'seed')['token'];
			$snapshot = fn (): array => [OAuthTalkFixture::snapshot(), NativeFileTree::read($this->uid), NativeFileTree::read($other->getUID())];
			$work($client, $other->getUID(), $common, $private, $snapshot);
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			$owners = array_values(array_filter([$this->uid, $other?->getUID()]));
			foreach ($owners as $uid) {
				try { self::assertTrue(OAuthTalkFixture::run($uid, 'cleanup', ['owners' => $owners])['cleaned']); }
				catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			}
			try { $other?->delete(); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param \Throwable $error Cleanup error. @return void Native bodies, room tokens and message parameters are never logged. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Talk cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
