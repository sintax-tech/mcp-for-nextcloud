<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Policy\NeutralGroupScopeFixture;
use OCA\Mcp\Tests\Integration\Support\OAuthResourceScopes;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** The native owner retains two boards, but personal board scope narrows every tested OAuth write and endpoint. */
#[Group('deck')]
final class ScopeOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Board omission, eighteen write names, cross-board targets and revocation use native persistence as oracle. */
	public function testOAuthBoardScopeRemainsEffectiveInsideANeutralGroup(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$hidden = DeckFixture::run($this->uid, 'oauth-owned-scope-seed', ['boardId' => $f['emptyBoardId']]);
			$policy = Server::get(GrantPolicy::class);
			foreach (['read', 'create', 'edit', 'move', 'delete', 'labels'] as $op) { $policy->setGrant($this->uid, 'deck', $op, true); }
			foreach (['read', 'share'] as $op) { $policy->setGrant($this->uid, 'files', $op, true); }
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$flow->confirm('deck_link_card_file', ['cardId' => $hidden['cardId'], 'fileId' => $f['fileId']], 'deck', 'edit', $native);
			$links = array_values(array_filter($native()[0]['links'], static fn (array $row): bool => (string)$row['card'] === (string)$hidden['cardId']));
			self::assertCount(1, $links);
			$attachment = (int)$links[0]['id'];
			self::assertNotSame((int)$hidden['cardId'], (int)$hidden['peerId'], 'Link and unlink use distinct seeded cards in the omitted board');
			self::assertSame([], array_values(array_filter($native()[0]['links'], static fn (array $row): bool => (string)$row['card'] === (string)$hidden['peerId'])), 'The link target has no pre-existing association');
			$writes = self::writes($f, $hidden, $attachment);
			$confirmations = [];
			$beforePlans = $native();
			foreach ($writes as $i => [$tool, $arguments]) {
				if (!in_array($tool, ['deck_edit_card_labels', 'deck_set_card_done', 'deck_set_card_archived',
					'deck_add_card_dependency', 'deck_remove_card_dependency', 'deck_link_card_file', 'deck_unlink_card_file',
					'deck_create_label', 'deck_update_label', 'deck_delete_label'], true)) { continue; }
				$plan = $client->tool($tool, $arguments);
				self::assertTrue($plan->ok(), $tool . ': admit its exact signed intent before restricting the board');
				self::assertIsString($plan->structured()['plan_state']);
				foreach (['plan_state', 'file_state'] as $field) {
					if (isset($plan->structured()[$field])) { $confirmations[$i][$field] = $plan->structured()[$field]; }
				}
				self::assertSame($beforePlans, $native(), 'Admitted plans never mutate native persistence');
			}
			NeutralGroupScopeFixture::run($this->uid, function () use ($client, $f, $hidden, $attachment, $native, $flow, $confirmations, $writes): void {
				(new OAuthResourceScopes($this->uid))->run(function (OAuthResourceScopes $scopes) use ($client, $f, $hidden, $attachment, $native, $flow, $confirmations, $writes): void {
					$scopes->set('deck', [(string)$f['boardId']]);
					$before = $native();
					self::assertArrayHasKey($hidden['boardId'], $before[0]['boards'], 'Native ownership still reaches the omitted board');
					$list = $client->tool('deck_list_boards');
					self::assertTrue($list->ok(), $list->describe());
					self::assertSame([(int)$f['boardId']], array_map('intval', array_column($list->json()['boards'], 'id')));
					self::assertTrue($client->tool('deck_read_card', ['cardId' => $f['cardId']])->ok());
					$missingId = 999999999;
					foreach ($before[0]['boards'] as $id => $_) { self::assertNotSame($missingId, (int)$id); }
					$hiddenRead = $client->tool('deck_read_card', ['cardId' => $hidden['cardId']]);
					OAuthRefusal::tool($hiddenRead);
					self::assertSame($client->tool('deck_read_card', ['cardId' => $missingId])->fingerprint(), $hiddenRead->fingerprint());
					foreach ($writes as $i => [$tool, $arguments, $identity]) {
						foreach (['preview' => [], 'confirm' => ['confirm' => true] + ($confirmations[$i] ?? [])] as $phaseName => $phase) {
							$denied = $client->tool($tool, $arguments + $phase);
							$missing = $client->tool($tool, array_replace($arguments, [$identity => $missingId]) + $phase);
							self::assertSame($before, $native());
							OAuthRefusal::tool($denied, $tool . ' ' . $phaseName . ': expected a tool refusal, never an invalid confirmation');
							self::assertSame($missing->fingerprint(), $denied->fingerprint());
							self::assertFalse(str_contains($denied->raw, 'Q3 hidden'), 'A refused write must not project the hidden resource');
						}
					}
					foreach ([[], ['confirm' => true]] as $phase) {
						OAuthRefusal::tool($client->tool('deck_create_board', ['title' => 'Q3 must not widen scope', 'color' => 'abcdef'] + $phase));
						self::assertSame($before, $native(), 'Creation never adds a board to a restrictive scope');
					}
					$args = ['boardId' => $f['boardId'], 'title' => 'Q3 allowed extra list', 'order' => 2];
					$plan = $client->tool('deck_create_stack', $args);
					self::assertTrue($plan->ok(), $plan->describe());
					self::assertSame($before, $native());
					$scopes->set('deck', []);
					OAuthRefusal::tool($client->tool('deck_create_stack', $args + ['confirm' => true]));
					$empty = $client->tool('deck_list_boards');
					self::assertTrue($empty->ok());
					self::assertSame([], $empty->json()['boards']);
					self::assertSame($before, $native());
					$scopes->set('deck', [(string)$f['boardId']]);
					$made = $flow->confirm('deck_create_stack', $args, 'deck', 'create', $native)->json();
					$after = $native();
					self::assertSame('Q3 allowed extra list', $after[0]['stacks'][(int)$made['id']]['title']);
					self::assertSame($before[1], $after[1]);
					self::assertSame($before[0]['boards'][$hidden['boardId']], $after[0]['boards'][$hidden['boardId']]);
					self::assertSame($before[0]['cards'][$hidden['cardId']], $after[0]['cards'][$hidden['cardId']]);
				});
			});
			$flow->confirm('deck_unlink_card_file', ['cardId' => $hidden['cardId'], 'attachmentId' => $attachment], 'deck', 'edit', $native);
			self::assertSame([], $native()[0]['links'], 'Restored scope allows explicit relation cleanup without deleting its source file');
		});
	}

	/** @param array<string,mixed> $own Allowed native ledger. @param array<string,mixed> $h Omitted owned resources. @param int $attachment Existing native file relation. @return list<array{string,array<string,mixed>,string}> Real resource targets and the identity replaced for the missing control; no confirmation error may substitute for scope refusal. */
	private static function writes(array $own, array $h, int $attachment): array {
		return [
			['deck_create_stack', ['boardId' => $h['boardId'], 'title' => 'refused', 'order' => 1], 'boardId'],
			['deck_delete_stack', ['stackId' => $h['stackId']], 'stackId'],
			['deck_delete_board', ['boardId' => $h['boardId']], 'boardId'],
			['deck_create_card', ['stackId' => $h['stackId'], 'title' => 'refused'], 'stackId'],
			['deck_edit_card', ['cardId' => $h['cardId'], 'description' => 'refused'], 'cardId'],
			['deck_move_card', ['cardId' => $h['cardId'], 'stackId' => $own['stackId']], 'cardId'],
			['deck_move_card', ['cardId' => $own['cardId'], 'stackId' => $h['stackId']], 'stackId'],
			['deck_delete_card', ['cardId' => $h['cardId']], 'cardId'],
			['deck_edit_card_labels', ['cardId' => $h['cardId'], 'add' => [$h['labelId']]], 'cardId'],
			['deck_set_card_done', ['cardId' => $h['cardId'], 'done' => true], 'cardId'],
			['deck_set_card_archived', ['cardId' => $h['cardId'], 'archived' => true], 'cardId'],
			['deck_add_card_dependency', ['cardId' => $h['cardId'], 'targetId' => $own['cardId']], 'cardId'],
			['deck_add_card_dependency', ['cardId' => $own['cardId'], 'targetId' => $h['cardId']], 'targetId'],
			['deck_remove_card_dependency', ['cardId' => $h['cardId'], 'targetId' => $h['peerId']], 'cardId'],
			// The peer is already seeded in the same omitted board; only the source card has the unlink fixture.
			['deck_link_card_file', ['cardId' => $h['peerId'], 'fileId' => $own['fileId']], 'cardId'],
			['deck_unlink_card_file', ['cardId' => $h['cardId'], 'attachmentId' => $attachment], 'cardId'],
			['deck_create_label', ['boardId' => $h['boardId'], 'title' => 'refused', 'color' => '123456'], 'boardId'],
			['deck_update_label', ['labelId' => $h['labelId'], 'title' => 'refused'], 'labelId'],
			['deck_delete_label', ['labelId' => $h['labelId']], 'labelId'],
		];
	}
}
