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
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Real HTTP consent/PKCE edits a shared Deck card's labels; its owner observes native state in separate requests. */
#[Group('deck')]
final class LabelsOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void Adding and removing one label preserves the other label and all observed card fields. */
	public function testOAuthLabelsRequireCurrentGrantAndSharedConfirmation(): void {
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
			$args = ['cardId' => $board['cardId'], 'add' => [$board['toggle']]];
			$plan = $client->tool('deck_edit_card_labels', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$unshared = $client->tool('deck_edit_card_labels', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertSame($before, $native(), 'Missing shared confirmation must not change the native card');
			self::assertTrue($unshared->ok(), $unshared->describe());
			self::assertSame('shared', $unshared->json()['scope']);
			$lifecycle = new OAuthWriteLifecycle($this->uid, $client);
			foreach (['add', 'remove'] as $direction) {
				$lifecycle->confirm('deck_edit_card_labels', ['cardId' => $board['cardId'], $direction => [$board['toggle']], 'confirm_shared' => true],
					'deck', 'edit', $native);
				$expected = $before;
				$expected['labels'] = $direction === 'add' ? [(int)$board['keep'], (int)$board['toggle']] : [(int)$board['keep']];
				sort($expected['labels']);
				self::assertSame($expected, $native());
			}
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
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Deck board cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			} finally {
				$session->close($failure);
			}
		}
	}
}
