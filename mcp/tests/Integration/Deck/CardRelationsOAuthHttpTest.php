<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Constants;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** OAuth dependency and Files association writes preserve independent relations and source bytes. */
#[Group('deck')]
final class CardRelationsOAuthHttpTest extends OAuthDeckTestCase {
	/** @return void Add/remove and an explicit no-op preserve the preexisting edge; native self-cycles and inaccessible targets are refused. */
	public function testOAuthDependencyWritesPreserveAnUnrelatedNativeEdge(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$before = $native();
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'deck', 'edit', true);
			foreach ([$f['cardId'], $foreign['cardId']] as $target) {
				OAuthRefusal::tool($client->tool('deck_add_card_dependency', ['cardId' => $f['cardId'], 'targetId' => $target]));
				self::assertSame($before, $native());
			}
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$args = ['cardId' => $f['cardId'], 'targetId' => $f['peerId']];
			$flow->confirm('deck_add_card_dependency', $args, 'deck', 'edit', $native);
			$expected = [(int)$f['keepId'], (int)$f['peerId']];
			sort($expected);
			self::assertSame($expected, self::edges($native()[0]['dependencies'], (int)$f['cardId']));
			$state = $native();
			$noop = $flow->confirm('deck_add_card_dependency', $args, 'deck', 'edit', $native);
			self::assertFalse($noop->json()['changed']);
			self::assertSame($state, $native());
			$flow->confirm('deck_remove_card_dependency', $args, 'deck', 'edit', $native);
			$after = $native();
			self::assertSame($before[0]['dependencies'], $after[0]['dependencies']);
			foreach (['labelsAssigned', 'labels', 'files', 'userShares'] as $field) { self::assertSame($before[0][$field], $after[0][$field]); }
			self::assertSame($before[1], $after[1]);
		});
	}

	/** @return void Link/unlink require current Files grants and exact new signed receipts; source and independent user share survive. */
	public function testOAuthFileRelationsUseFreshFileStateAndNeverDeleteTheSource(): void {
		$this->withDeck(function ($client, array $f, array $foreign, \Closure $native): void {
			$policy = Server::get(GrantPolicy::class);
			foreach ([['deck', 'edit'], ['files', 'read'], ['files', 'share']] as [$module, $operation]) {
				$policy->setGrant($this->uid, $module, $operation, true);
			}
			$before = $native();
			$args = ['cardId' => $f['cardId'], 'fileId' => $f['fileId']];
			foreach (['read', 'share'] as $operation) {
				$plan = $client->tool('deck_link_card_file', $args);
				self::assertTrue($plan->ok());
				$policy->setGrant($this->uid, 'files', $operation, false);
				OAuthRefusal::tool($client->tool('deck_link_card_file', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]));
				self::assertSame($before, $native());
				$policy->setGrant($this->uid, 'files', $operation, true);
			}
			OAuthRefusal::tool($client->tool('deck_link_card_file', ['cardId' => $f['cardId'], 'fileId' => $foreign['fileId']]));
			self::assertSame($before, $native());
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$flow->confirm('deck_link_card_file', $args, 'deck', 'edit', $native);
			$linked = $native();
			self::assertCount(1, $linked[0]['links']);
			$link = reset($linked[0]['links']);
			self::assertSame((int)$f['fileId'], $link['file']);
			self::assertSame((string)$f['cardId'], (string)$link['card']);
			self::assertSame(Constants::PERMISSION_READ, $link['permissions']);
			self::assertSame($before[0]['files'], $linked[0]['files']);
			self::assertSame($before[0]['userShares'], $linked[0]['userShares']);
			$args = ['cardId' => $f['cardId'], 'attachmentId' => $link['id']];
			$plan = $client->tool('deck_unlink_card_file', $args);
			self::assertTrue($plan->ok());
			$confirmation = ['confirm' => true, 'plan_state' => $plan->structured()['plan_state'], 'file_state' => $plan->structured()['file_state']];
			$forged = $confirmation;
			$forged['file_state']['fileId']++;
			OAuthRefusal::tool($client->tool('deck_unlink_card_file', $args + $forged));
			self::assertSame($linked, $native());
			$policy->setGrant($this->uid, 'files', 'read', false);
			OAuthRefusal::tool($client->tool('deck_unlink_card_file', $args + $confirmation));
			self::assertSame($linked, $native());
			$policy->setGrant($this->uid, 'files', 'read', true);
			$flow->confirm('deck_unlink_card_file', $args, 'deck', 'edit', $native);
			$after = $native();
			self::assertSame([], $after[0]['links']);
			self::assertSame($before[0]['files'], $after[0]['files']);
			self::assertSame($before[0]['userShares'], $after[0]['userShares']);
			self::assertSame($before[0]['dependencies'], $after[0]['dependencies']);
			self::assertSame($before[1], $after[1]);
		});
	}

	/** @param list<array<string,mixed>> $rows Native dependency rows. @param int $card Source identity. @return list<int> Stable independent native relation IDs. */
	private static function edges(array $rows, int $card): array {
		$ids = array_map(static fn (array $row): int => (int)$row['dependent_card_id'], array_filter($rows, static fn (array $row): bool => (int)$row['card_id'] === $card));
		sort($ids);
		return array_values($ids);
	}
}
