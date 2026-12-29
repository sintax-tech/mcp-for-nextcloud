<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\FormsDeleteGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Verifies fail-closed admission, explicit user denials and the group review notice. */
final class FormsDeleteGrantFoldTest extends TestCase {
	private const PREVIOUS = ['read', 'results', 'create', 'edit', 'settings', 'share', 'link'];
	private const ADDED = ['delete'];

	/** @return void Old Total retains access, new cells stay denied and repeated repairs are idempotent. */
	public function testUpgradeRecordsExplicitDenialsAndReview(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [FormsDeleteGrantFold::fold()]);
		foreach (self::PREVIOUS as $operation) {
			$rig->data->user['owner']['mcp']['grant_forms_' . $operation] = '1';
		}
		$rig->data->user['reader']['mcp']['grant_forms_read'] = '1';
		$rig->group('shared', ['forms' => self::PREVIOUS], ['member']);
		$originalGroup = $rig->rows('shared');
		self::assertSame(['forms'], $gate->blocked());
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([FormsDeleteGrantFold::ID], GrantFoldGate::applied($rig->config));
		self::assertSame([], $gate->blocked());
		self::assertSame($originalGroup, $rig->rows('shared'));
		$policy = new GrantPolicy($rig->config, $rig->userConfig, $rig->writer, $rig->resolver($gate, $this));
		foreach (['owner', 'member'] as $uid) {
			foreach (self::PREVIOUS as $operation) {
				self::assertTrue($policy->granted($uid, 'forms', $operation));
			}
			foreach (self::ADDED as $operation) {
				self::assertFalse($policy->granted($uid, 'forms', $operation));
				self::assertSame($uid === 'owner' ? '0' : null, $rig->values($uid)['grant_forms_' . $operation] ?? null);
			}
		}
		self::assertSame(['grant_forms_read' => '1'], $rig->values('reader'));
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'shared', 'operations' => self::ADDED],
			['scope' => 'user', 'subject' => 'owner', 'operations' => self::ADDED],
		], 'total' => 2], $rig->notices->get(FormsDeleteGrantFold::NOTICE));
		self::assertSame([], $rig->runner->resume($gate->folds()));
	}

	/** @return void Full from before 1.8.0 receives all explicit denials in a single upgrade. */
	public function testUpgradeFromBeforeSettingsRecordsAllDenials(): void {
		$rig = new GrantFoldRig($this);
		$settings = \OCA\Mcp\Access\Grants\Migration\FormsSettingsGrantFold::fold();
		foreach (array_slice(self::PREVIOUS, 0, -3) as $operation) {
			$rig->data->user['owner']['mcp']['grant_forms_' . $operation] = '1';
		}
		$gate = new GrantFoldGate($rig->config, [$settings, \OCA\Mcp\Access\Grants\Migration\FormsShareGrantFold::fold(), \OCA\Mcp\Access\Grants\Migration\FormsLinkGrantFold::fold(), FormsDeleteGrantFold::fold()]);
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame('0', $rig->values('owner')['grant_forms_settings']);
		self::assertSame('0', $rig->values('owner')['grant_forms_share']);
		self::assertSame('0', $rig->values('owner')['grant_forms_link']);
		self::assertSame('0', $rig->values('owner')['grant_forms_delete']);
		self::assertNotNull($rig->notices->get(FormsDeleteGrantFold::NOTICE));
	}

	/** @return void Native install records the fold without writing reviews or user overrides. */
	public function testFreshInstallationRecordsFoldOnly(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [FormsDeleteGrantFold::fold()]);
		(new GrantFoldInstallStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([FormsDeleteGrantFold::ID], GrantFoldGate::installedFresh($rig->config));
		self::assertNull($rig->notices->get(FormsDeleteGrantFold::NOTICE));
		self::assertSame([], $rig->values('owner'));
	}
}
