<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\{GrantFoldGate, TablesAppsGrantFold, TablesDeleteGrantFold, TablesImportGrantFold};
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Verifies fail-closed admission, explicit user denials and the group review notice. */
final class TablesImportGrantFoldTest extends TestCase {
	private const PREVIOUS = ['read', 'create', 'edit', 'schema', 'share', 'delete', 'apps'];
	private const ADDED = ['import_file'];

	/** @return void Old Total retains access, new cells stay denied and repeated repairs are idempotent. */
	public function testUpgradeRecordsExplicitDenialsAndReview(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [TablesImportGrantFold::fold()]);
		foreach (self::PREVIOUS as $operation) {
			$rig->data->user['owner']['mcp']['grant_tables_' . $operation] = '1';
		}
		$rig->data->user['reader']['mcp']['grant_tables_read'] = '1';
		foreach (array_slice(self::PREVIOUS, 0, -1) as $operation) {
			$rig->data->user['editor']['mcp']['grant_tables_' . $operation] = '1';
		}
		$rig->group('shared', ['tables' => self::PREVIOUS], ['member']);
		$originalGroup = $rig->rows('shared');
		self::assertSame(['tables'], $gate->blocked());
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([TablesImportGrantFold::ID], GrantFoldGate::applied($rig->config));
		self::assertSame([], $gate->blocked());
		self::assertSame($originalGroup, $rig->rows('shared'));
		$policy = new GrantPolicy($rig->config, $rig->userConfig, $rig->writer, $rig->resolver($gate, $this));
		foreach (['owner', 'member'] as $uid) {
			foreach (self::PREVIOUS as $operation) {
				self::assertTrue($policy->granted($uid, 'tables', $operation));
			}
			foreach (self::ADDED as $operation) {
				self::assertFalse($policy->granted($uid, 'tables', $operation));
				self::assertSame($uid === 'owner' ? '0' : null, $rig->values($uid)['grant_tables_' . $operation] ?? null);
			}
		}
		self::assertSame(['grant_tables_read' => '1'], $rig->values('reader'));
		self::assertArrayNotHasKey('grant_tables_import_file', $rig->values('editor'), 'only who had Total is asked to review');
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'shared', 'operations' => self::ADDED],
			['scope' => 'user', 'subject' => 'owner', 'operations' => self::ADDED],
		], 'total' => 2], $rig->notices->get(TablesImportGrantFold::NOTICE));
		self::assertSame([], $rig->runner->resume($gate->folds()));
	}

	/** @return void Native install records the fold without writing reviews or user overrides. */
	public function testFreshInstallationRecordsFoldOnly(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [TablesImportGrantFold::fold()]);
		(new GrantFoldInstallStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([TablesImportGrantFold::ID], GrantFoldGate::installedFresh($rig->config));
		self::assertNull($rig->notices->get(TablesImportGrantFold::NOTICE));
		self::assertSame([], $rig->values('owner'));
	}

	/** @return void Someone who comes from before deleting and applications existed gets every denial and one notice for each. */
	public function testAnUpgradeFromBeforeDeletingAddsEveryDenial(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [TablesDeleteGrantFold::fold(), TablesAppsGrantFold::fold(true), TablesImportGrantFold::fold(true, true)]);
		foreach (['read', 'create', 'edit', 'schema', 'share'] as $operation) {
			$rig->data->user['owner']['mcp']['grant_tables_' . $operation] = '1';
		}
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame(['0', '0', '0'], [$rig->values('owner')['grant_tables_delete'], $rig->values('owner')['grant_tables_apps'], $rig->values('owner')['grant_tables_import_file']]);
		foreach ([TablesDeleteGrantFold::NOTICE => 'delete', TablesAppsGrantFold::NOTICE => 'apps', TablesImportGrantFold::NOTICE => 'import_file'] as $notice => $operation) {
			self::assertSame([['scope' => 'user', 'subject' => 'owner', 'operations' => [$operation]]], $rig->notices->get($notice)['items'], $notice);
		}
	}
}
