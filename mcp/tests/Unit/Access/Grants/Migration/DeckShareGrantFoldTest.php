<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\DeckShareGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Verifies fail-closed admission, explicit user denials and the group review notice. */
final class DeckShareGrantFoldTest extends TestCase {
	private const PREVIOUS = ['read', 'create', 'edit', 'move', 'delete', 'labels', 'comments.read', 'comments.write'];
	private const ADDED = ['share'];

	/** @return void Old Total retains access, new cells stay denied and repeated repairs are idempotent. */
	public function testUpgradeRecordsExplicitDenialsAndReview(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [DeckShareGrantFold::fold()]);
		foreach (self::PREVIOUS as $operation) {
			$rig->data->user['owner']['mcp']['grant_deck_' . $operation] = '1';
		}
		$rig->data->user['reader']['mcp']['grant_deck_read'] = '1';
		$rig->group('shared', ['deck' => self::PREVIOUS], ['member']);
		$originalGroup = $rig->rows('shared');
		self::assertSame(['deck'], $gate->blocked());
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([DeckShareGrantFold::ID], GrantFoldGate::applied($rig->config));
		self::assertSame([], $gate->blocked());
		self::assertSame($originalGroup, $rig->rows('shared'));
		$policy = new GrantPolicy($rig->config, $rig->userConfig, $rig->writer, $rig->resolver($gate, $this));
		foreach (['owner', 'member'] as $uid) {
			foreach (self::PREVIOUS as $operation) {
				self::assertTrue($policy->granted($uid, 'deck', $operation));
			}
			foreach (self::ADDED as $operation) {
				self::assertFalse($policy->granted($uid, 'deck', $operation));
				self::assertSame($uid === 'owner' ? '0' : null, $rig->values($uid)['grant_deck_' . $operation] ?? null);
			}
		}
		self::assertSame(['grant_deck_read' => '1'], $rig->values('reader'));
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'shared', 'operations' => self::ADDED],
			['scope' => 'user', 'subject' => 'owner', 'operations' => self::ADDED],
		], 'total' => 2], $rig->notices->get(DeckShareGrantFold::NOTICE));
		self::assertSame([], $rig->runner->resume($gate->folds()));
	}

	/** @return void A direct upgrade from 1.6 applies the sharing safeguard to the old Full level. */
	public function testUpgradeFromBeforeCommentsDeniesSharing(): void {
		$rig = new GrantFoldRig($this);
		$folds = [\OCA\Mcp\Access\Grants\Migration\DeckCommentsGrantFold::fold(), DeckShareGrantFold::fold()];
		foreach (array_slice(self::PREVIOUS, 0, 6) as $operation) {
			$rig->data->user['owner']['mcp']['grant_deck_' . $operation] = '1';
		}
		self::assertCount(2, $rig->runner->run($folds));
		self::assertSame('0', $rig->values('owner')['grant_deck_share']);
		self::assertSame(['items' => [
			['scope' => 'user', 'subject' => 'owner', 'operations' => ['share']],
		], 'total' => 1], $rig->notices->get(DeckShareGrantFold::NOTICE));
	}

	/** @return void Native install records the fold without writing reviews or user overrides. */
	public function testFreshInstallationRecordsFoldOnly(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [DeckShareGrantFold::fold()]);
		(new GrantFoldInstallStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([DeckShareGrantFold::ID], GrantFoldGate::installedFresh($rig->config));
		self::assertNull($rig->notices->get(DeckShareGrantFold::NOTICE));
		self::assertSame([], $rig->values('owner'));
	}
}
