<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFolds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs PM-76 against persisted Mail policy keys and group rows as stored in 1.5.0. */
final class MailGrantFoldTest extends TestCase {
	/** @var array<string,string> The source removed by each two-operation fold. */
	private const ABSORBED = ['read' => 'messages', 'draft' => 'attach_files', 'send' => 'reply'];

	/** @return GrantFold The fold registered by the application for Mail. */
	private static function mail(): GrantFold {
		foreach (GrantFolds::all() as $fold) {
			if ($fold->id === '1.6.0-mail') {
				return $fold;
			}
		}
		self::fail('Mail grant fold is missing from the upgrade.');
	}

	/** @return iterable<string,array{string,string,?string,?string}> Every raw individual state of every pair. */
	public static function individualPolicies(): iterable {
		foreach (self::ABSORBED as $base => $absorbed) {
			foreach ([null, '0', '1', 'invalid'] as $a) {
				foreach ([null, '0', '1', 'invalid'] as $b) {
					yield "$base " . ($a ?? 'inherited') . '/' . ($b ?? 'inherited') => [$base, $absorbed, $a, $b];
				}
			}
		}
	}

	/**
	 * @param string $base Surviving operation.
	 * @param string $absorbed Removed operation.
	 * @param string|null $a Raw state before the upgrade.
	 * @param string|null $b Raw state before the upgrade.
	 * @return void The conjunction of the old grants is preserved at the individual/default level.
	 */
	#[DataProvider('individualPolicies')]
	public function testIndividualUpgradeIsConservative(string $base, string $absorbed, ?string $a, ?string $b): void {
		$rig = new GrantFoldRig($this);
		$rig->data->user['alice']['mcp'] = array_filter([
			'grant_mail_' . $base => $a,
			'grant_mail_' . $absorbed => $b,
			'grant_mail_flags' => '1',
		], static fn (?string $value): bool => $value !== null);
		$fold = self::mail();
		self::assertSame(['1.6.0-mail'], $rig->runner->run([$fold]));
		$next = $rig->values('alice');
		$oldBase = $a === null ? $base === 'read' : $a === '1';
		$oldAbsorbed = $b === '1';
		self::assertSame($oldBase && $oldAbsorbed, ($next['grant_mail_' . $base] ?? '0') === '1');
		self::assertArrayNotHasKey('grant_mail_' . $absorbed, $next);
		self::assertSame('1', $next['grant_mail_flags']);
		if (($a !== null && $a !== '1') || ($b !== null && $b !== '1')) {
			self::assertSame('0', $next['grant_mail_' . $base]);
		}
		if ($base === 'read' && $a === null && $b === '1') {
			self::assertSame('1', $next['grant_mail_read'], 'Messages previously used the inherited Mail read permission.');
		}
	}

	/** @return iterable<string,array{string,string,bool,bool}> Every group policy of every pair. */
	public static function groupPolicies(): iterable {
		foreach (self::ABSORBED as $base => $absorbed) {
			foreach ([false, true] as $a) {
				foreach ([false, true] as $b) {
					yield "$base " . (int)$a . '/' . (int)$b => [$base, $absorbed, $a, $b];
				}
			}
		}
	}

	/**
	 * @param string $base Surviving operation.
	 * @param string $absorbed Removed operation.
	 * @param bool $a Whether this group held the surviving operation.
	 * @param bool $b Whether this group held the removed operation.
	 * @return void Group grants still obey the old defaults and the strict conjunction.
	 */
	#[DataProvider('groupPolicies')]
	public function testGroupUpgradeKeepsOnlyTheApprovedCombination(string $base, string $absorbed, bool $a, bool $b): void {
		$rig = new GrantFoldRig($this);
		$rig->group('team', ['mail' => [...($a ? [$base] : []), ...($b ? [$absorbed] : []), 'tags']]);
		$rig->runner->run([self::mail()]);
		$actual = $rig->rows('team')['mail'];
		self::assertSame(($a || $base === 'read') && $b, in_array($base, $actual, true));
		self::assertNotContains($absorbed, $actual);
		self::assertContains('tags', $actual);
	}

	/** @return void Keep access for a member who had both sources through two trusted groups. */
	public function testSendGrantedAcrossGroupsRemainsAvailableToTheirCommonMember(): void {
		$rig = new GrantFoldRig($this);
		$rig->group('senders', ['mail' => ['send']], ['alice', 'bob']);
		$rig->group('responders', ['mail' => ['reply']], ['alice', 'carol']);
		$rig->runner->run([self::mail()]);
		self::assertSame(['grant_mail_send' => '1'], $rig->values('alice'));
		self::assertSame([], $rig->values('bob'));
		self::assertSame([], $rig->values('carol'));
		self::assertSame([], $rig->rows('senders'));
		self::assertSame([], $rig->rows('responders'));
		$items = $rig->notices->get(GrantFoldRunner::NOTICE)['items'];
		self::assertContains([
			'scope' => 'user', 'subject' => 'alice', 'module' => 'mail', 'operation' => 'send',
			'change' => 'kept', 'note' => null, 'missing' => [], 'covered' => [],
		], $items);
		self::assertNotContains('widened', array_column($items, 'change'));
	}

	/** @return iterable<string,array{string,string,?string,bool}> Both renames with every stored value and group grant. */
	public static function renamedPolicies(): iterable {
		foreach (['attachments' => 'read_attachments', 'save' => 'save_attachments'] as $source => $result) {
			foreach ([null, '0', '1', 'invalid'] as $raw) {
				foreach ([false, true] as $groupAllows) {
					yield "$source " . ($raw ?? 'inherited') . '/' . (int)$groupAllows => [$source, $result, $raw, $groupAllows];
				}
			}
		}
	}

	/**
	 * @param string $source Old operation.
	 * @param string $result Renamed operation.
	 * @param string|null $raw Stored individual value before upgrade.
	 * @param bool $groupAllows Whether the user's group granted the operation before upgrade.
	 * @return void Preserve the individual decision, group row and effective access through a rename.
	 */
	#[DataProvider('renamedPolicies')]
	public function testRenamePreservesRawPolicy(string $source, string $result, ?string $raw, bool $groupAllows): void {
		$rig = new GrantFoldRig($this);
		$rig->data->user['alice']['mcp'] = $raw === null ? [] : ['grant_mail_' . $source => $raw];
		$rig->group('team', ['mail' => $groupAllows ? [$source] : []], ['alice']);
		$rig->runner->run([self::mail()]);
		self::assertSame($raw === null ? [] : ['grant_mail_' . $result => $raw === '1' ? '1' : '0'], $rig->values('alice'));
		self::assertSame($groupAllows ? ['mail' => [$result]] : [], $rig->rows('team'));
	}

	/** @return void The old default loss is visible, renamed values transfer exactly and a second run is inert. */
	public function testRenamesAndTheDefaultReviewNotice(): void {
		$rig = new GrantFoldRig($this);
		$rig->data->user['alice']['mcp'] = ['grant_mail_attachments' => '1', 'grant_mail_save' => '0'];
		$rig->group('team', ['mail' => ['save'], 'deck' => ['read']]);
		$fold = self::mail();
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'read'));
		self::assertSame(['1.6.0-mail'], $rig->runner->run([$fold]));
		self::assertSame(['grant_mail_read_attachments' => '1', 'grant_mail_save_attachments' => '0'], $rig->values('alice'));
		self::assertSame(['deck' => ['read'], 'mail' => ['save_attachments']], $rig->rows('team'));
		$notice = $rig->notices->get(GrantFoldRunner::NOTICE);
		self::assertContains([
			'scope' => 'default', 'subject' => null, 'module' => 'mail', 'operation' => 'read',
			'change' => 'lost', 'note' => null, 'missing' => ['messages'], 'covered' => [],
		], $notice['items']);
		$revision = $rig->revision();
		self::assertSame([], $rig->runner->run([$fold]));
		self::assertSame($revision, $rig->revision());
		self::assertSame($notice, $rig->notices->get(GrantFoldRunner::NOTICE));
	}
}
