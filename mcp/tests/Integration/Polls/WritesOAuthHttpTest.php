<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Ten non-invitation writes with actual HTTP OAuth, independent raw native state and all-table zero-effect digests. */
#[Group('polls')]
final class WritesOAuthHttpTest extends OAuthPollsTestCase {
	/** @return void Private poll configuration/options/state/user-share lifecycle; invitation delivery is a separate sink proof. */
	public function testOAuthPollLifecycleHasNativeEffectsAndPreservesAnotherOwner(): void {
		$this->withPolls(function ($client, $other, int $foreign, \Closure $snapshot, \Closure $read): void {
			$foreignBefore = OAuthPollsFixture::run($other->getUID(), 'snapshot');
			$files = [$snapshot()[1], $snapshot()[2]];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('polls_create_poll', ['type' => 'textPoll', 'title' => 'Q3 OAuth poll',
				'options' => [['text' => 'First'], ['text' => 'Second']]], 'polls', 'create', $snapshot);
			self::assertSame('created', $created->json()['status']);
			$id = (int)$created->json()['pollId'];
			$own = $read();
			self::assertSame([$id], array_map('intval', array_keys($own['polls'])));
			self::assertSame($this->uid, $own['polls'][$id]['owner']);
			self::assertSame('private', $own['polls'][$id]['access']);
			if (!$this->mutationsAvailable()) {
				$option = (int)array_key_first($read()['options']);
				$this->assertUnavailableMutations($client, [
					['polls_update_poll', 'configure', ['poll_id' => $id, 'changes' => ['title' => 'Refused']]],
					['polls_set_poll_state', 'configure', ['poll_id' => $id, 'state' => 'closed']],
					['polls_add_option', 'options', ['poll_id' => $id, 'option' => ['text' => 'Refused']]],
					['polls_update_option', 'options', ['poll_id' => $id, 'option_id' => $option, 'option' => ['text' => 'Refused']]],
					['polls_reorder_options', 'options', ['poll_id' => $id, 'option_ids' => array_map('intval', array_keys($read()['options']))]],
					['polls_remove_option', 'options.remove', ['poll_id' => $id, 'option_id' => $option]],
					['polls_restore_option', 'options.remove', ['poll_id' => $id, 'option_id' => $option]],
					['polls_add_share', 'share', ['poll_id' => $id, 'type' => 'user', 'recipient' => ['user_id' => $other->getUID()]]],
					['polls_update_share', 'share', ['poll_id' => $id, 'share_id' => 1, 'action' => 'lock']],
					['polls_invite_share', 'invite', ['poll_id' => $id, 'share_id' => 1]],
				], $snapshot);
				self::assertSame($foreignBefore, OAuthPollsFixture::run($other->getUID(), 'snapshot'));
				self::assertSame($files, [$snapshot()[1], $snapshot()[2]]);
				return;
			}
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'polls', 'configure', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('polls_update_poll', ['poll_id' => $foreign, 'changes' => ['title' => 'Refused']]));
			self::assertSame($before, $snapshot());
			$flow->confirm('polls_update_poll', ['poll_id' => $id, 'changes' => ['title' => 'Q3 revised poll', 'allowMaybe' => false]], 'polls', 'configure', $snapshot);
			self::assertSame('Q3 revised poll', $read()['polls'][$id]['title']);
			self::assertSame(0, (int)$read()['polls'][$id]['allow_maybe']);
			$flow->confirm('polls_add_option', ['poll_id' => $id, 'option' => ['text' => 'Third']], 'polls', 'options', $snapshot);
			$options = self::ordered($read()['options']);
			self::assertSame(['First', 'Second', 'Third'], array_column($options, 'poll_option_text'));
			$third = (int)$options[2]['id'];
			$flow->confirm('polls_update_option', ['poll_id' => $id, 'option_id' => $third, 'option' => ['text' => 'Third revised']], 'polls', 'options', $snapshot);
			self::assertSame('Third revised', $read()['options'][$third]['poll_option_text']);
			$reversed = array_reverse(array_map('intval', array_column($options, 'id')));
			$flow->confirm('polls_reorder_options', ['poll_id' => $id, 'option_ids' => $reversed], 'polls', 'options', $snapshot);
			self::assertSame($reversed, array_map('intval', array_column(self::ordered($read()['options']), 'id')));
			$flow->confirm('polls_remove_option', ['poll_id' => $id, 'option_id' => $third], 'polls', 'options.remove', $snapshot);
			self::assertGreaterThan(0, (int)$read()['options'][$third]['deleted']);
			$flow->confirm('polls_restore_option', ['poll_id' => $id, 'option_id' => $third], 'polls', 'options.remove', $snapshot);
			self::assertSame(0, (int)$read()['options'][$third]['deleted']);
			$flow->confirm('polls_add_share', ['poll_id' => $id, 'type' => 'user', 'recipient' => ['user_id' => $other->getUID()]], 'polls', 'share', $snapshot);
			$shares = array_values(array_filter($read()['shares'], static fn (array $row): bool => $row['user_id'] === $other->getUID()));
			self::assertCount(1, $shares);
			$shareId = (int)$shares[0]['id'];
			foreach (['lock', 'unlock', 'set_admin', 'set_user', 'remove', 'restore'] as $action) {
				$flow->confirm('polls_update_share', ['poll_id' => $id, 'share_id' => $shareId, 'action' => $action], 'polls', 'share', $snapshot);
				$share = $read()['shares'][$shareId];
				match ($action) {
					'lock' => self::assertGreaterThan(0, (int)$share['locked']), 'unlock' => self::assertSame(0, (int)$share['locked']),
					'set_admin' => self::assertSame('admin', $share['type']), 'set_user' => self::assertSame('user', $share['type']),
					'remove' => self::assertGreaterThan(0, (int)$share['deleted']), 'restore' => self::assertSame(0, (int)$share['deleted']),
				};
			}
			foreach (['closed', 'reopened', 'archived', 'unarchived'] as $state) {
				$flow->confirm('polls_set_poll_state', ['poll_id' => $id, 'state' => $state], 'polls', 'configure', $snapshot);
				$row = $read()['polls'][$id];
				match ($state) {
					'closed' => self::assertLessThan(time(), (int)$row['expire']), 'reopened' => self::assertSame(0, (int)$row['expire']),
					'archived' => self::assertGreaterThan(0, (int)$row['deleted']), 'unarchived' => self::assertSame(0, (int)$row['deleted']),
				};
			}
			self::assertSame($foreignBefore, OAuthPollsFixture::run($other->getUID(), 'snapshot'));
			self::assertSame($files, [$snapshot()[1], $snapshot()[2]]);
		});
	}

	/** @param array<int,array<string,mixed>> $rows Fresh native options. @return list<array<string,mixed>> Native ordering, without asking MCP to be its own oracle. */
	private static function ordered(array $rows): array {
		$rows = array_values($rows);
		usort($rows, static fn (array $a, array $b): int => (int)$a['order'] <=> (int)$b['order']);
		return $rows;
	}
}
