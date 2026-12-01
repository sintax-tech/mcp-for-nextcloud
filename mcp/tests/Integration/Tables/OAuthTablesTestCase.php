<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Tables;

use Closure;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{McpClient, NativeFileTree, OAuthConsentSession};
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\Server;

/** Actual HTTP OAuth plus two owned native Tables actors in the pinned opt-in cell. */
abstract class OAuthTablesTestCase extends OAuthAccountTestCase {
	/** @param Closure(McpClient,OAuthTablesFixture,string,Closure():array):void $work HTTP client, native fixture, private owner and no-effect snapshot. @return void Setup/readback never uses the MCP gateway. */
	protected function withTables(Closure $work): void {
		if (getenv('MCP_IT_WITH_TABLES') !== '1') { self::markTestSkipped('Q3 Tables requires the pinned opt-in cell; no OAuth proof outside it'); }
		$apps = Server::get(IAppManager::class);
		self::assertTrue($apps->isEnabledForUser('tables', $this->user));
		$apps->loadApp('tables');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$fixture = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			$fixture = new OAuthTablesFixture([$this->uid, $other->getUID()]);
			$snapshot = fn (): array => [TablesSchemaScene::snapshot(), NativeFileTree::read($this->uid), NativeFileTree::read($other->getUID())];
			$work($client, $fixture, $other->getUID(), $snapshot);
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			try { $fixture?->close($failure); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; }
			try { $other?->delete(); }
			catch (\Throwable $cleanup) {
				$failure ??= $cleanup;
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Tables user cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			}
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}
}
