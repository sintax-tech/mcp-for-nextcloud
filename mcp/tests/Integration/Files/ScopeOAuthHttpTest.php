<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Policy\NeutralGroupScopeFixture;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthResourceScopes;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Files\IRootFolder;
use OCP\Server;

/** Personal folder scope stays effective over real OAuth, even for a native owner in a neutral group. */
final class ScopeOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void Root/search omit out-of-scope data; reads/writes refuse both endpoints and a scope revoked after preview. */
	public function testOAuthPersonalScopeRefusesReadsWritesAndBothMoveEndpoints(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$allowed = $root->newFolder('q3-allowed');
			$outside = $root->newFolder('q3-outside');
			$allowed->newFile('source.txt', 'Q3 allowed source');
			$outside->newFile('secret.txt', 'Q3 private scope bytes');
			foreach (['read', 'create', 'edit', 'move'] as $op) { Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', $op, true); }
			NeutralGroupScopeFixture::run($this->uid, function () use ($client, $allowed, $outside): void {
				(new OAuthResourceScopes($this->uid))->run(function (OAuthResourceScopes $scopes) use ($client, $allowed, $outside): void {
					$scopes->set('files', [(string)$allowed->getId()]);
					$list = $client->tool('files_list', ['path' => '/']);
					self::assertTrue($list->ok(), $list->describe());
					self::assertSame(['/q3-allowed'], array_column($list->json(), 'path'));
					self::assertTrue($client->tool('files_read', ['path' => '/q3-allowed/source.txt'])->ok());
					$hidden = $client->tool('files_read', ['path' => '/q3-outside/secret.txt']);
					$missing = $client->tool('files_read', ['path' => '/q3-missing/secret.txt']);
					OAuthRefusal::tool($hidden);
					self::assertSame($missing->fingerprint(), $hidden->fingerprint());
					$search = $client->tool('files_search', ['query' => 'secret.txt', 'mode' => 'name']);
					self::assertTrue($search->ok(), $search->describe());
					self::assertNotContains('/q3-outside/secret.txt', array_column($search->json()['files'], 'path'));
					$snapshot = fn (): array => NativeFileTree::read($this->uid);
					$before = $snapshot();
					$cases = [
						['files_create', ['path' => '/q3-outside/new.txt', 'content' => 'refused'], ['path' => '/q3-missing/new.txt', 'content' => 'refused']],
						['files_edit', ['path' => '/q3-outside/secret.txt', 'content' => 'refused'], ['path' => '/q3-missing/secret.txt', 'content' => 'refused']],
						['files_copy', ['from' => '/q3-allowed/source.txt', 'to' => '/q3-outside/copied.txt'], ['from' => '/q3-allowed/source.txt', 'to' => '/q3-missing/copied.txt']],
						['files_move', ['from' => '/q3-allowed/source.txt', 'to' => '/q3-outside/moved.txt'], ['from' => '/q3-allowed/source.txt', 'to' => '/q3-missing/moved.txt']],
						['files_move', ['from' => '/q3-outside/secret.txt', 'to' => '/q3-allowed/moved.txt'], ['from' => '/q3-missing/secret.txt', 'to' => '/q3-allowed/moved.txt']],
					];
					foreach ($cases as [$tool, $arguments, $absent]) {
						foreach ([[], ['confirm' => true]] as $phase) {
							$denied = $client->tool($tool, $arguments + $phase);
							$missing = $client->tool($tool, $absent + $phase);
							OAuthRefusal::tool($denied, $tool . ': scope must refuse before confirmation or storage');
							self::assertSame($missing->fingerprint(), $denied->fingerprint());
							self::assertFalse(str_contains($denied->raw, 'Q3 private scope bytes'), 'No private native bytes in a refusal');
							self::assertSame($before, $snapshot());
						}
					}
					$args = ['path' => '/q3-allowed/new.txt', 'content' => 'Q3 authorized bytes'];
					$plan = $client->tool('files_create', $args);
					self::assertTrue($plan->ok(), $plan->describe());
					self::assertSame($before, $snapshot());
					$confirmation = ['confirm' => true];
					foreach (['plan_state', 'file_state'] as $key) { if (isset($plan->structured()[$key])) { $confirmation[$key] = $plan->structured()[$key]; } }
					$scopes->set('files', []);
					OAuthRefusal::tool($client->tool('files_create', $args + $confirmation), 'A preview cannot retain a scope withdrawn before the effect');
					$empty = $client->tool('files_list', ['path' => '/']);
					self::assertTrue($empty->ok());
					self::assertSame([], $empty->json());
					self::assertSame($before, $snapshot());
					$scopes->set('files', [(string)$allowed->getId()]);
					(new OAuthWriteLifecycle($this->uid, $client))->confirm('files_create', $args, 'files', 'create', $snapshot);
					self::assertSame('Q3 authorized bytes', $allowed->get('new.txt')->getContent());
					self::assertSame('Q3 private scope bytes', $outside->get('secret.txt')->getContent());
					self::assertSame($before['q3-outside'], $snapshot()['q3-outside']);
				});
			});
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally { $session->close($failure); }
	}
}
