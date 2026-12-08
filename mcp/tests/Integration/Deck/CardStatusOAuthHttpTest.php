<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** OAuth completion/archive writes retain native card fields and current board ACLs, with a fresh native owner process per readback. */
#[Group('deck')]
final class CardStatusOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void Done/no-op/archive/unarchive/undone are explicit intents, never an implicit toggle or product retry. */
	public function testOAuthCardStatusesPreserveUnrelatedFieldsAndRespectAclRevocation(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$board = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$board = DeckFixture::run(DeckFixture::OWNER, 'oauth-board-seed', ['editor' => $this->uid]);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'read', true);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			$native = static fn (): array => DeckFixture::run(DeckFixture::OWNER, 'oauth-board-read', $board);
			$before = $native();
			$args = ['cardId' => $board['cardId'], 'done' => true];
			$plan = $client->tool('deck_set_card_done', $args);
			self::assertTrue($plan->ok());
			self::assertSame($before, $native());
			$confirmation = ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
			$missingShared = $client->tool('deck_set_card_done', $args + $confirmation);
			self::assertTrue($missingShared->ok());
			self::assertSame('shared', $missingShared->json()['scope']);
			self::assertSame($before, $native());
			$acl = $board + ['editor' => $this->uid];
			self::assertTrue(DeckFixture::run(DeckFixture::OWNER, 'oauth-board-permission', $acl + ['edit' => false])['updated']);
			OAuthRefusal::tool($client->tool('deck_set_card_done', $args + $confirmation + ['confirm_shared' => true]));
			self::assertSame($before, $native(), 'The former plan and grant do not retain a revoked native board permission');
			self::assertTrue(DeckFixture::run(DeckFixture::OWNER, 'oauth-board-permission', $acl + ['edit' => true])['updated']);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$start = time();
			$done = $flow->confirm('deck_set_card_done', $args + ['confirm_shared' => true], 'deck', 'edit', $native);
			self::assertTrue($done->json()['changed']);
			$completed = $native();
			self::assertIsInt($completed['done']);
			self::assertGreaterThanOrEqual($start, $completed['done']);
			self::assertLessThanOrEqual(time(), $completed['done']);
			self::assertSame(array_replace($before, ['done' => $completed['done']]), $completed);
			$noop = $flow->confirm('deck_set_card_done', $args + ['confirm_shared' => true], 'deck', 'edit', $native);
			self::assertFalse($noop->json()['changed']);
			self::assertSame($completed, $native(), 'An explicit done=true on a completed card changes no observed native field');
			foreach ([true, false] as $archived) {
				$flow->confirm('deck_set_card_archived', ['cardId' => $board['cardId'], 'archived' => $archived, 'confirm_shared' => true], 'deck', 'edit', $native);
				self::assertSame(array_replace($completed, ['archived' => $archived]), $native());
				if ($archived) {
					$state = $native();
					OAuthRefusal::tool($client->tool('deck_set_card_done', ['cardId' => $board['cardId'], 'done' => false]));
					self::assertSame($state, $native(), 'An archived card is not reopened by changing done');
				}
			}
			$flow->confirm('deck_set_card_done', ['cardId' => $board['cardId'], 'done' => false, 'confirm_shared' => true], 'deck', 'edit', $native);
			self::assertSame($before, $native(), 'Undone restores the original observed state and preserves labels/title/description/due date');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				if ($board !== null) {
					self::assertTrue(DeckFixture::run(DeckFixture::OWNER, 'oauth-board-cleanup', $board)['cleaned']);
				}
			} catch (\Throwable $cleanup) {
				if ($failure === null) {
					$failure = $cleanup;
					throw $cleanup;
				}
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Deck status cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			} finally {
				$session->close($failure);
			}
		}
	}
}
