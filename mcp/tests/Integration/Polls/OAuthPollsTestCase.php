<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use Closure;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\IUserManager;
use OCP\Server;

/** Real HTTP OAuth and two independent native Polls owners in the official opt-in cell. */
abstract class OAuthPollsTestCase extends OAuthAccountTestCase {
	/** @param Closure(McpClient,\OCP\IUser,int,Closure():array,Closure():array):void $work HTTP client, other owner, private poll id, no-effect snapshot and native owner read. @return void Native fixture cleanup and OAuth restoration are independent attempts. */
	protected function withPolls(Closure $work): void {
		if (getenv('MCP_IT_WITH_POLLS') !== '1') { self::markTestSkipped('Q3 Polls requires the pinned opt-in cell; no OAuth proof outside it'); }
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$foreign = OAuthPollsFixture::run($other->getUID(), 'seed')['id'];
			$snapshot = fn (): array => [PollsScene::snapshot(), NativeFileTree::read($this->uid), NativeFileTree::read($other->getUID())];
			$read = fn (): array => OAuthPollsFixture::run($this->uid, 'snapshot');
			$work($client, $other, $foreign, $snapshot, $read);
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			foreach (array_filter([$this->uid, $other?->getUID()]) as $uid) {
				try { self::assertTrue(OAuthPollsFixture::run($uid, 'cleanup')['cleaned']); }
				catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			}
			try { $other?->delete(); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param \Throwable $error Native cleanup failure. @return void No response bodies or share objects are printed. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Polls cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
