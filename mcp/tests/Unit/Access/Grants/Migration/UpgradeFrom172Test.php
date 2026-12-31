<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\{GrantCatalog, GrantPolicy};
use OCA\Mcp\Access\Grants\Migration\{CalendarGrantFold, DeckCommentsGrantFold, FilesGrantFold, GrantFoldGate, GrantFolds};
use OCA\Mcp\Migration\GrantFoldStep;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** The upgrade a 1.7.2 installation really goes through: every fold of 1.8.0 at once, in the registered order, over the Total access of that release. */
final class UpgradeFrom172Test extends TestCase {
	/** Folds 1.7.2 had recorded. */
	private const APPLIED = [CalendarGrantFold::ID, '1.6.0-mail', FilesGrantFold::ID, DeckCommentsGrantFold::ID];
	/** Catalog of 1.7.2 for the modules that gained operations. */
	private const TOTAL = [
		'deck' => ['read', 'create', 'edit', 'move', 'delete', 'labels', 'comments.read', 'comments.write'],
		'tables' => ['read', 'create', 'edit', 'schema', 'share'],
		'forms' => ['read', 'results', 'create', 'edit'],
	];

	/** @return void whoever had Total, alone or by a group, keeps it, gets no new operation and is asked to review each one */
	public function testEveryNewOperationIsDeniedAndAnnounced(): void {
		$rig = new GrantFoldRig($this);
		$pending = array_values(array_filter(GrantFolds::all(), static fn ($fold): bool => !in_array($fold->id, self::APPLIED, true)));
		foreach (self::TOTAL as $module => $operations) {
			foreach ($operations as $operation) {
				$rig->data->user['owner']['mcp']["grant_{$module}_$operation"] = '1';
			}
		}
		$rig->group('total', self::TOTAL, ['member']);
		$gate = new GrantFoldGate($rig->config, $pending);
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([], $gate->blocked());

		$announced = [];
		foreach (ReviewNotices::IDS as $notice) {
			foreach ($rig->notices->get($notice)['items'] ?? [] as $item) {
				foreach ($item['operations'] ?? [] as $operation) {
					$announced[$item['subject']][] = $operation;
				}
			}
		}
		$policy = new GrantPolicy($rig->config, $rig->userConfig, $rig->writer, $rig->resolver($gate, $this));
		$new = [];
		foreach (self::TOTAL as $module => $operations) {
			foreach (array_diff(GrantCatalog::CATALOG[$module], $operations) as $operation) {
				$new[] = $operation;
				self::assertSame('0', $rig->values('owner')["grant_{$module}_$operation"] ?? null, "$module.$operation");
				self::assertFalse($policy->granted('owner', $module, $operation), "$module.$operation");
				self::assertFalse($policy->granted('member', $module, $operation), "$module.$operation");
			}
			foreach ($operations as $operation) {
				self::assertTrue($policy->granted('owner', $module, $operation), "$module.$operation");
				self::assertTrue($policy->granted('member', $module, $operation), "$module.$operation");
			}
		}
		self::assertContains('import_file', $new);
		foreach (['owner', 'total'] as $subject) {
			self::assertEqualsCanonicalizing($new, $announced[$subject] ?? [], $subject);
		}
	}
}
