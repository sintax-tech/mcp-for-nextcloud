<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use Closure;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\IUserManager;
use OCP\Server;

/** Own OAuth/native Deck owners per scene, with independent cleanup attempts that preserve the original failure. */
abstract class OAuthDeckTestCase extends OAuthAccountTestCase {
	/** @param Closure(McpClient,array<string,mixed>,array<string,mixed>,Closure():array):void $work HTTP client, owned/private ledgers and native snapshot. @return void Native actors never execute MCP or issue an access token. */
	protected function withDeck(Closure $work): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$own = DeckFixture::run($this->uid, 'oauth-owned-seed', ['shareWith' => $other->getUID()]);
			$foreign = DeckFixture::run($other->getUID(), 'oauth-owned-seed');
			$native = fn (): array => [DeckFixture::run($this->uid, 'oauth-owned-snapshot'), DeckFixture::run($other->getUID(), 'oauth-owned-snapshot')];
			$work($client, $own, $foreign, $native);
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$primary = $failure;
			foreach (array_filter([$this->uid, $other?->getUID()]) as $uid) {
				try {
					self::assertTrue(DeckFixture::run($uid, 'oauth-owned-cleanup')['cleaned']);
				} catch (\Throwable $cleanup) {
					$failure ??= $cleanup;
					self::recordCleanup($cleanup);
				}
			}
			try { $other?->delete(); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; self::recordCleanup($cleanup); }
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param \Throwable $error Native cleanup failure. @return void No message, native object dump or credential is logged. */
	private static function recordCleanup(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 owned Deck cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
