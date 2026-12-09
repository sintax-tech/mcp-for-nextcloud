<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\Migration\FoldRule;
use OCA\Mcp\Access\Grants\Migration\GrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFolds;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** The fold command over stored policies: users, groups, stale keys, the review notice, the marker and idempotency. */
final class GrantFoldRunnerTest extends TestCase {
	private GrantFoldRig $rig;

	protected function setUp(): void {
		$this->rig = new GrantFoldRig($this);
	}

	/** @return GrantFold strict edit, base delete, one operation removed, over the Notes catalog */
	private static function fold(string $id = 'test-notes'): GrantFold {
		return new GrantFold($id, 'notes', [
			new FoldRule('edit', ['edit', 'legacy_split'], FoldRule::ALL),
			new FoldRule('delete', ['delete', 'legacy_occ'], FoldRule::BASE, 'delete', 'note.delete'),
		], ['legacy_gone']);
	}

	public function testUsersGroupsAndStaleKeysAreFoldedOnce(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '1', 'grant_notes_legacy_gone' => '1', 'connected' => '1'];
		$this->rig->data->user['bia']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_delete' => '1', 'grant_notes_legacy_occ' => '0'];
		$this->rig->data->user['caio']['mcp'] = ['grant_notes_legacy_split' => '0'];
		$this->rig->data->user['dani']['mcp'] = ['grant_notes_read' => '0', 'grant_files_edit' => '1'];
		$this->rig->group('staff', ['notes' => ['edit', 'delete', 'legacy_occ', 'legacy_gone'], 'files' => ['read']]);
		$this->rig->group('power', ['notes' => ['edit', 'legacy_split', 'delete']]);
		$this->rig->group('odd', ['notes' => ['legacy_split']]);
		$revision = $this->rig->revision();

		$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));

		$this->assertSame(['connected' => '1', 'grant_notes_edit' => '1'], $this->rig->values('ana'));
		// edit without legacy_split: the Allow goes, the user inherits; delete keeps its own Allow.
		$this->assertSame(['grant_notes_delete' => '1'], $this->rig->values('bia'));
		// A Deny of a source denies the result the user used to inherit.
		$this->assertSame(['grant_notes_edit' => '0'], $this->rig->values('caio'));
		$this->assertSame(['grant_files_edit' => '1', 'grant_notes_read' => '0'], $this->rig->values('dani'));
		$this->assertSame(['files' => ['read'], 'notes' => ['delete']], $this->rig->rows('staff'));
		$this->assertSame(['notes' => ['delete', 'edit']], $this->rig->rows('power'));
		$this->assertSame([], $this->rig->rows('odd'));
		$this->assertNotSame($revision, $this->rig->revision());
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);

		$notice = $this->rig->notices->get(GrantFoldRunner::NOTICE);
		$entries = array_map(static fn (array $c): string => implode(' ', [$c['scope'], (string)$c['subject'], $c['operation'], $c['change'], implode(',', $c['missing'])]), $notice['items']);
		$this->assertSame([
			'group odd edit lost edit',
			'group power delete widened legacy_occ',
			'group staff edit lost legacy_split',
			'user bia edit lost legacy_split',
			'user bia delete widened legacy_occ',
			'user caio edit denied legacy_split',
		], $entries);
		$this->assertSame(6, $notice['total']);

		// Once applied, nothing changes, even with new data under the old names.
		$this->rig->data->user['eva']['mcp'] = ['grant_notes_legacy_split' => '1'];
		$revision = $this->rig->revision();
		$this->assertSame([], $this->rig->runner->run([self::fold()]));
		$this->assertSame(['grant_notes_legacy_split' => '1'], $this->rig->values('eva'));
		$this->assertSame($revision, $this->rig->revision());
		$this->assertSame(6, $this->rig->notices->get(GrantFoldRunner::NOTICE)['total']);
	}

	public function testAnInstallationWithoutOldPoliciesOnlyRecordsTheFold(): void {
		$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));
		$this->assertNull($this->rig->notices->get(GrantFoldRunner::NOTICE));
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
	}

	public function testALaterFoldAppliesAfterAnEarlierOne(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1', 'grant_notes_edit' => '1'];
		$this->rig->runner->run([self::fold()]);
		$second = new GrantFold('test-notes-2', 'notes', [new FoldRule('move', ['move', 'legacy_move'], FoldRule::ALL)]);
		$this->rig->data->user['ana']['mcp']['grant_notes_legacy_move'] = '1';
		$this->assertSame(['test-notes-2'], $this->rig->runner->run([self::fold(), $second]));
		$this->assertSame(['grant_notes_edit' => '1'], $this->rig->values('ana'));
		$this->assertSame('["test-notes","test-notes-2"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
	}

	public function testAnUnreadableMarkerFailsClosedWithoutWriting(): void {
		$this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY] = '{oops';
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1'];
		try {
			$this->rig->runner->run([self::fold()]);
			$this->fail('An unreadable marker must refuse the fold');
		} catch (PolicyUnavailable) {
			$this->assertSame(['grant_notes_legacy_split' => '1'], $this->rig->values('ana'));
		}
	}

	public function testAMalformedGroupRowRollsTheWholeFoldBack(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1', 'grant_notes_edit' => '1'];
		$this->rig->group('staff', ['notes' => ['edit', 'legacy_split']]);
		$this->rig->database->dbal->insert('mcp_group_grants', ['group_key' => hash('sha256', "group\0wrong"), 'group_id' => 'staff', 'module' => 'notes', 'operation' => 'legacy_split']);
		try {
			$this->rig->runner->run([self::fold()]);
			$this->fail('A corrupt group row must refuse the fold');
		} catch (PolicyUnavailable) {
			$this->assertSame(['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '1'], $this->rig->values('ana'));
			$this->assertArrayNotHasKey(GrantFoldRunner::APPLIED_KEY, $this->rig->data->app['mcp'] ?? []);
		}
	}

	public function testTheRepairStepRunsTheFoldsOfThisVersion(): void {
		$output = $this->createMock(IOutput::class);
		$output->expects($this->exactly(count(GrantFolds::all())))->method('info');
		$step = new GrantFoldStep($this->rig->runner);
		$this->assertSame('Fold the MCP grants of merged operations', $step->getName());
		$step->run($output);
		$step->run($this->createMock(IOutput::class));
	}
}
