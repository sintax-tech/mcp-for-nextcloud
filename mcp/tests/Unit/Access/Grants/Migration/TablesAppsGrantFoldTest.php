<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\TablesAppsGrantFold;
use OCA\Mcp\Access\Grants\Migration\{GrantFoldGate, GrantFolds};
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Verifies fail-closed admission, explicit user denials and the group review notice. */
final class TablesAppsGrantFoldTest extends TestCase {
	private const PREVIOUS = ['read', 'create', 'edit', 'schema', 'share', 'delete'];
	private const ADDED = ['apps'];

	/** @return void Old Total retains access, new cells stay denied and repeated repairs are idempotent. */
	public function testUpgradeRecordsExplicitDenialsAndReview(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [TablesAppsGrantFold::fold()]);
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
		self::assertSame([TablesAppsGrantFold::ID], GrantFoldGate::applied($rig->config));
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
		self::assertArrayNotHasKey('grant_tables_apps', $rig->values('editor'), 'only who had Total is asked to review');
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'shared', 'operations' => self::ADDED],
			['scope' => 'user', 'subject' => 'owner', 'operations' => self::ADDED],
		], 'total' => 2], $rig->notices->get(TablesAppsGrantFold::NOTICE));
		self::assertSame([], $rig->runner->resume($gate->folds()));
	}

	/** @return void Every new preset grant is explicitly denied from a 1.7.2 snapshot in production fold order. */
	public function testAllPendingFoldsPreserveFullPoliciesFrom172(): void {
		$rig = new GrantFoldRig($this);
		$folds = GrantFolds::all();
		$legacy = ['1.6.0-calendar', '1.6.0-mail', '1.6.0-files-full', '1.7.0-deck-comments'];
		self::assertSame($legacy, $rig->runner->markInstalled(array_slice($folds, 0, count($legacy))));
		$catalog = [
			'tables' => ['read', 'create', 'edit', 'schema', 'share'],
			'forms' => ['read', 'results', 'create', 'edit'],
			'deck' => ['read', 'create', 'edit', 'move', 'delete', 'labels', 'comments.read', 'comments.write'],
		];
		foreach ($catalog as $module => $operations) {
			foreach ($operations as $operation) $rig->data->user['ana']['mcp']['grant_' . $module . '_' . $operation] = '1';
		}
		$rig->group('full172', $catalog, ['member']);
		$expected = [
			'forms_settings' => ['forms', 'settings'], 'deck_share' => ['deck', 'share'], 'forms_share' => ['forms', 'share'],
			'deck_boards' => ['deck', 'boards'], 'forms_link' => ['forms', 'link'], 'tables_delete' => ['tables', 'delete'],
			'forms_delete' => ['forms', 'delete'], 'tables_apps' => ['tables', 'apps'], 'tables_import' => ['tables', 'import_file'],
		];
		self::assertSame(array_map(static fn (string $notice): string => '1.8.0-' . str_replace('_', '-', $notice),
			array_keys($expected)), $rig->runner->run($folds));
		foreach ($expected as $notice => [$module, $operation]) {
			self::assertSame('0', $rig->values('ana')['grant_' . $module . '_' . $operation] ?? null, $notice);
			self::assertSame(['items' => [
				['scope' => 'group', 'subject' => 'full172', 'operations' => [$operation]],
				['scope' => 'user', 'subject' => 'ana', 'operations' => [$operation]],
			], 'total' => 2], $rig->notices->get($notice), $notice);
		}
	}

	/** @return void Native install records the fold without writing reviews or user overrides. */
	public function testFreshInstallationRecordsFoldOnly(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [TablesAppsGrantFold::fold()]);
		(new GrantFoldInstallStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([TablesAppsGrantFold::ID], GrantFoldGate::installedFresh($rig->config));
		self::assertNull($rig->notices->get(TablesAppsGrantFold::NOTICE));
		self::assertSame([], $rig->values('owner'));
	}
}
