<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Polls\Integration\PollsMutationProbe;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\Util;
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

	/** @return bool Runtime capability must agree with the exact native version/major bounds; an unexpected shape failure is never a skip. */
	protected function mutationsAvailable(): bool {
		$apps = Server::get(IAppManager::class);
		$apps->loadApp('polls');
		$version = (string)$apps->getAppVersion('polls');
		self::assertSame(getenv('MCP_IT_POLLS_VERSION'), $version, 'The actual Polls version matches the pinned cell');
		$bounds = PollsMutationProbe::VERSIONS[(int)Util::getVersion()[0]] ?? null;
		self::assertNotNull($bounds, 'The cell uses a source-proven Nextcloud major');
		$expected = version_compare($version, $bounds[0], '>=') && version_compare($version, $bounds[1], '<');
		self::assertSame($expected, Server::get(PollsMutationProbe::class)->supports('polls.native_mutation_api'), 'Native Polls mutation capability agrees with the pinned bounds');
		return $expected;
	}

	/** @param McpClient $client Real OAuth client. @param list<array{string,string,array<string,mixed>}> $cases Tool, grant and request. @param Closure():array $snapshot Independent native state, optionally including SMTP/inboxes. @return void Unavailable mutations remain unknown with every grant enabled, both as preview and confirm, and never change native state. */
	protected function assertUnavailableMutations(McpClient $client, array $cases, Closure $snapshot): void {
		$before = $snapshot();
		$unknown = $client->tool('q3_nonexistent_write');
		OAuthRefusal::rpc($unknown, -32602);
		self::assertSame('Unknown tool', $unknown->body['error']['message'] ?? null);
		foreach ($cases as [$tool, $grant, $arguments]) {
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'polls', $grant, true);
			foreach ([false, true] as $confirm) {
				$refused = $client->tool($tool, $arguments + ['confirm' => $confirm]);
				OAuthRefusal::rpc($refused, -32602, 'An unavailable Polls mutation stays unknown');
				self::assertSame($unknown->fingerprint(), $refused->fingerprint());
				self::assertSame($before, $snapshot(), 'An unavailable mutation has no native effect');
			}
		}
	}

	/** @param \Throwable $error Native cleanup failure. @return void No response bodies or share objects are printed. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Polls cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
