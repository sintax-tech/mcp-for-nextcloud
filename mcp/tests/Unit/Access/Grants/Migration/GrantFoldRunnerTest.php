<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\Migration\FoldRule;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFolds;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\SnapshotInvalidated;
use OCA\Mcp\Controller\GrantFoldController;
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Config\ValueType;
use OCP\IRequest;
use OCP\Migration\IOutput;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;

/** The fold command over stored policies: users, groups, members, stale keys, the review notice, the marker and idempotency. */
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
		], ['edit' => false, 'legacy_split' => false, 'delete' => false, 'legacy_occ' => false, 'legacy_gone' => false], ['legacy_gone']);
	}

	/** @return list<string> the review entries, one compact line each */
	private function entries(): array {
		return array_map(static fn (array $c): string => implode(' ', [$c['scope'], (string)$c['subject'], $c['operation'], $c['change'], implode(',', $c['missing'])]),
			$this->rig->notices->get(GrantFoldRunner::NOTICE)['items'] ?? []);
	}

	public function testUsersGroupsMembersAndStaleKeysAreFoldedOnce(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '1', 'grant_notes_legacy_gone' => '1', 'connected' => '1'];
		$this->rig->data->user['bia']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_delete' => '1', 'grant_notes_legacy_occ' => '0'];
		$this->rig->data->user['caio']['mcp'] = ['grant_notes_legacy_split' => '0'];
		$this->rig->data->user['dani']['mcp'] = ['grant_notes_read' => '0', 'grant_files_edit' => '1'];
		$this->rig->group('staff', ['notes' => ['edit', 'delete', 'legacy_occ', 'legacy_gone'], 'files' => ['read']], ['caio', 'eva']);
		$this->rig->group('power', ['notes' => ['edit', 'legacy_split', 'delete']], ['fabi']);
		$this->rig->group('splitters', ['notes' => ['legacy_split']], ['eva']);
		$this->rig->group('odd', ['notes' => ['legacy_split']], ['gil'], 'needs_confirm');
		$revision = $this->rig->revision();

		$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));

		$this->assertSame(['connected' => '1', 'grant_notes_edit' => '1'], $this->rig->values('ana'));
		// Bia loses edit without legacy_split and keeps her explicit Deny of the absorbed cancellation grant.
		$this->assertSame(['grant_notes_delete' => '0'], $this->rig->values('bia'));
		// Caio's explicit Deny survives even when staff no longer grants edit.
		$this->assertSame(['grant_notes_edit' => '0'], $this->rig->values('caio'));
		$this->assertSame(['grant_files_edit' => '1', 'grant_notes_read' => '0'], $this->rig->values('dani'));
		// eva had edit from staff and legacy_split from splitters: she keeps edit individually.
		$this->assertSame(['grant_notes_edit' => '1'], $this->rig->values('eva'));
		$this->assertSame([], $this->rig->values('fabi'));
		$this->assertSame(['files' => ['read'], 'notes' => ['delete']], $this->rig->rows('staff'));
		$this->assertSame(['notes' => ['delete', 'edit']], $this->rig->rows('power'));
		$this->assertSame([], $this->rig->rows('splitters'));
		// A group waiting for confirmation is folded by the same rule, and grants nothing until it is active again.
		$this->assertSame([], $this->rig->rows('odd'));
		$this->assertSame([], $this->rig->values('gil'));
		$this->assertNotSame($revision, $this->rig->revision());
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
		$this->assertSame([
			'group odd edit lost edit',
			'group power delete widened legacy_occ',
			'group splitters edit lost edit',
			'group staff edit lost legacy_split',
			'user bia edit lost legacy_split',
			'user bia delete lost legacy_occ',
			'user caio edit lost legacy_split',
			'user eva edit kept ',
		], $this->entries());
	}

	public function testReadsMixedValuesAndKeepsNumericUserIds(): void {
		$this->rig->data->user['123']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '01'];
		$this->rig->typed['123']['grant_notes_legacy_split'] = 1;
		$this->rig->data->user['456']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '1'];

		$this->rig->runner->run([self::fold()]);

		$this->assertSame(['grant_notes_edit' => '0'], $this->rig->values('123'));
		$this->assertSame(['grant_notes_edit' => '1'], $this->rig->values('456'));
		$this->assertContains('123', $this->rig->cleared);
		$this->assertSame(array_map(static fn (string $source): array => ['grant_notes_' . $source, ValueType::MIXED, true], self::fold()->sources()), $this->rig->bulkReads);
	}

	public function testReadsAnAdminEditMadeBeforeTakingTheMutex(): void {
		$this->rig->group('staff', ['notes' => ['edit', 'legacy_split']], ['ana']);
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1'];
		$this->rig->onGroupRead = function (): void {
			$this->rig->onGroupRead = null;
			$this->rig->data->user['ana']['mcp']['grant_notes_legacy_split'] = '0';
		};

		$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));
		$this->assertSame(['grant_notes_edit' => '0'], $this->rig->values('ana'));
	}

	public function testConcurrentWinnerTurnsTheOtherRunIntoANoOp(): void {
		$this->rig->group('staff', ['notes' => ['edit']], ['ana']);
		$this->rig->onGroupRead = function (): void {
			$this->rig->onGroupRead = null;
			$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));
		};

		$this->assertSame([], $this->rig->runner->run([self::fold()]));
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
		$this->assertSame(['group staff edit lost legacy_split'], $this->entries());
	}

	public function testCountsEveryPolicyAndOnlyKeepsTheFirstPageOfEntries(): void {
		for ($i = 0; $i < 505; ++$i) {
			$this->rig->group(sprintf('group-%03d', $i), ['notes' => ['edit']], [], 'needs_confirm');
		}
		$this->rig->runner->run([self::fold()]);

		$notice = $this->rig->notices->get(GrantFoldRunner::NOTICE);
		$this->assertSame(505, $notice['total']);
		$this->assertCount(500, $notice['items']);
		$this->assertSame('group-499', $notice['items'][499]['subject']);
		$this->assertCount(count(self::fold()->sources()), $this->rig->bulkReads);
		$this->assertLessThan(35, $this->rig->database->queryCount);
	}

	public function testAReplayedTransactionRecordsEachAppliedIdOnce(): void {
		$fold = new GrantFold('test-notes', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL, null, 'note.read', true)], ['read' => true, 'legacy_sub' => false]);
		$before = $this->rig->data->app;
		// After the mutex update, inject a retryable failure at the final revision update. The config double has
		// no backing database, so restore its pre-transaction contents as the native rollback would.
		$this->rig->database->beforeStatement = function () use ($before): void {
			$this->rig->database->beforeStatement = function () use ($before): void {
				$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
				$this->rig->data->app = $before;
				throw new SnapshotInvalidated();
			};
		};

		$this->assertSame(['test-notes'], $this->rig->runner->run([$fold]));
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
		$this->assertSame(['default  read widened legacy_sub'], $this->entries());
	}

	public function testFailedRepairBlocksAdmissionUntilTheAdminEndpointAppliesIt(): void {
		$this->rig->group('a-first', ['notes' => ['edit']]);
		$this->rig->group('b-second', ['notes' => ['edit']]);
		$gate = new GrantFoldGate($this->rig->config, [self::fold()]);
		$this->rig->data->app['mcp']['service_enabled'] = '1';
		$this->rig->data->user['ana']['mcp'] = ['eligible' => '1', 'connected' => '1'];
		$resolver = $this->rig->resolver($gate, $this);
		$policy = new GrantPolicy($this->rig->config, $this->rig->userConfig, $this->rig->writer, $resolver);
		$step = new GrantFoldStep($this->rig->runner, $gate);
		$controller = new GrantFoldController('mcp', $this->createMock(IRequest::class), $this->rig->runner, $gate, new NullLogger());
		$fail = function (): void {
			// Fail after the first affected group changed, before writing the marker.
			$this->rig->database->beforeStatement = function (): void {
				$this->rig->database->beforeStatement = function (): void {
					$this->rig->database->beforeStatement = static function (): void {
						throw new PolicyUnavailable('Injected write failure');
					};
				};
			};
		};
		$fail();

		try {
			$step->run($this->createMock(IOutput::class));
			$this->fail('The attempted repair must fail');
		} catch (PolicyUnavailable) {
			$this->assertSame(['notes' => ['edit']], $this->rig->rows('a-first'));
		}
		$this->assertSame(['notes'], $gate->blocked());
		$this->assertFalse($policy->granted('ana', 'notes', 'read'));
		$this->assertFalse($policy->grantedAny('ana', 'notes', ['read', 'edit']));
		$effective = $resolver->begin('ana')->resolveEffective('notes', 'read');
		$this->assertFalse($effective->allowed);
		$this->assertSame('grant_fold', $effective->reasonCode);
		$this->assertTrue($policy->granted('ana', 'files', 'read'));
		$fail();
		$this->assertSame(503, $controller->retry()->getStatus());
		$this->assertSame(['notes'], $gate->blocked());

		$this->assertSame(200, $controller->retry()->getStatus());
		$this->assertSame([], $gate->blocked());
		$this->assertTrue($policy->granted('ana', 'notes', 'read'));
		$this->assertTrue($resolver->begin('ana')->resolveEffective('notes', 'read')->allowed);
		$this->assertSame([], $this->rig->rows('a-first'));
		$this->assertSame(200, $controller->retry()->getStatus());
	}

	public function testRemovedGroupMembershipCannotBecomeAnIndividualAllow(): void {
		$this->rig->group('staff', ['notes' => ['edit']], ['ana']);
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1'];
		// The group membership changes after preparation, before the attempt obtains the policy mutex.
		$this->rig->database->beforeStatement = function (): void {
			$this->rig->members['staff'] = [];
		};

		$this->assertSame(['test-notes'], $this->rig->runner->run([self::fold()]));
		$this->assertSame([], $this->rig->values('ana'));
		$this->assertSame(['group staff edit lost legacy_split', 'user ana edit lost edit'], $this->entries());
	}

	public function testAnInstallRetryUsesTheInstallPathWithoutReviewNotices(): void {
		$fold = new GrantFold('test-read', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL, null, 'note.read', true)], ['read' => true, 'legacy_sub' => false]);
		$gate = new GrantFoldGate($this->rig->config, [$fold]);
		$install = new GrantFoldInstallStep($this->rig->runner, $gate);
		$this->rig->database->beforeStatement = static function (): void {
			throw new PolicyUnavailable('Injected mutex failure');
		};
		try {
			$install->run($this->createMock(IOutput::class));
			$this->fail('Install must fail before recording the fold');
		} catch (PolicyUnavailable) {
			$this->assertSame(['notes'], $gate->blocked());
		}
		$controller = new GrantFoldController('mcp', $this->createMock(IRequest::class), $this->rig->runner, $gate, new NullLogger());
		$this->assertSame(200, $controller->retry()->getStatus());
		$this->assertSame([], $gate->blocked());
		$this->assertSame('["test-read"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
		$this->assertNull($this->rig->notices->get(GrantFoldRunner::NOTICE));
	}

	public function testRunningAgainChangesNothing(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_edit' => '1', 'grant_notes_legacy_split' => '1'];
		$this->rig->runner->run([self::fold()]);
		$this->rig->data->user['eva']['mcp'] = ['grant_notes_legacy_split' => '1'];
		$revision = $this->rig->revision();
		$this->assertSame([], $this->rig->runner->run([self::fold()]));
		$this->assertSame(['grant_notes_legacy_split' => '1'], $this->rig->values('eva'));
		$this->assertSame($revision, $this->rig->revision());
	}

	public function testAGroupThatGaveOnlyTheStricterSourceKeepsTheResultItsMembersHad(): void {
		$fold = new GrantFold('test-logs', 'logs', [new FoldRule('read', ['read', 'legacy_msg'], FoldRule::ALL)], ['read' => true, 'legacy_msg' => false]);
		$this->rig->group('mail-readers', ['logs' => ['legacy_msg']], ['ana', 'bia']);
		$this->rig->data->user['bia']['mcp'] = ['grant_logs_read' => '0'];
		$this->rig->data->user['caio']['mcp'] = ['grant_logs_legacy_msg' => '1'];
		$this->rig->runner->run([$fold]);
		$this->assertSame(['logs' => ['read']], $this->rig->rows('mail-readers'));
		$this->assertSame([], $this->rig->values('ana'));
		$this->assertSame(['grant_logs_read' => '0'], $this->rig->values('bia'));
		// The old read came from the default, which is denied now: an explicit Allow keeps it.
		$this->assertSame(['grant_logs_read' => '1'], $this->rig->values('caio'));
		$this->assertContains('default  read lost legacy_msg', $this->entries());
	}

	public function testARenameKeepsIndividualAllowWhenTheGroupAlsoAllowsIt(): void {
		$fold = new GrantFold('test-rename', 'notes', [
			new FoldRule('move', ['legacy_move'], FoldRule::BASE, 'legacy_move'),
		], ['legacy_move' => false]);
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_move' => '1'];
		$this->rig->group('staff', ['notes' => ['legacy_move']], ['ana', 'bia']);
		$this->rig->runner->run([$fold]);
		$this->assertSame(['grant_notes_move' => '1'], $this->rig->values('ana'));
		$this->assertSame([], $this->rig->values('bia'));
		$this->assertSame(['notes' => ['move']], $this->rig->rows('staff'));
	}

	public function testBothMultiSourceRenameModesKeepIndividualAllows(): void {
		$fold = new GrantFold('test-multi-rename', 'notes', [
			new FoldRule('edit', ['legacy_edit', 'legacy_extra'], FoldRule::BASE, 'legacy_edit'),
			new FoldRule('delete', ['legacy_a', 'legacy_b'], FoldRule::ALL),
		], ['legacy_edit' => false, 'legacy_extra' => false, 'legacy_a' => false, 'legacy_b' => false]);
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_edit' => '1', 'grant_notes_legacy_a' => '1', 'grant_notes_legacy_b' => '1'];
		$this->rig->group('staff', ['notes' => ['legacy_edit', 'legacy_extra', 'legacy_a', 'legacy_b']], ['ana', 'bia']);
		$this->rig->runner->run([$fold]);
		$this->assertSame(['grant_notes_delete' => '1', 'grant_notes_edit' => '1'], $this->rig->values('ana'));
		$this->assertSame([], $this->rig->values('bia'));
		$this->assertSame(['notes' => ['delete', 'edit']], $this->rig->rows('staff'));
	}

	public function testAFreshInstallRecordsTheFoldsWithoutANotice(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1'];
		$this->assertSame(['test-notes'], $this->rig->runner->markInstalled([self::fold()]));
		$this->assertNull($this->rig->notices->get(GrantFoldRunner::NOTICE));
		$this->assertSame('["test-notes"]', $this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY]);
		$this->assertSame([], $this->rig->runner->run([self::fold()]));
		$this->assertSame([], $this->rig->runner->markInstalled([self::fold()]));
	}

	public function testAnUpgradeWithoutOldPoliciesListsOnlyTheDefaults(): void {
		$read = new GrantFold('test-read', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL, null, 'note.read', true)], ['read' => true, 'legacy_sub' => false]);
		$this->assertSame(['test-read'], $this->rig->runner->run([$read]));
		$this->assertSame(['default  read widened legacy_sub'], $this->entries());
	}

	public function testALaterFoldAppliesAfterAnEarlierOne(): void {
		$this->rig->data->user['ana']['mcp'] = ['grant_notes_legacy_split' => '1', 'grant_notes_edit' => '1'];
		$this->rig->runner->run([self::fold()]);
		$second = new GrantFold('test-notes-2', 'notes', [new FoldRule('move', ['move', 'legacy_move'], FoldRule::ALL)], ['move' => false, 'legacy_move' => false]);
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

	public function testAMalformedGroupRowRefusesTheFoldBeforeAnyWrite(): void {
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

	public function testTheRepairStepsRunTheFoldsOfThisVersion(): void {
		$step = new GrantFoldStep($this->rig->runner);
		$this->assertSame('Fold the MCP grants of merged operations', $step->getName());
		$step->run($this->createMock(IOutput::class));
		$install = new GrantFoldInstallStep($this->rig->runner, new GrantFoldGate($this->rig->config));
		$this->assertSame('Record the MCP grant folds of this version', $install->getName());
		$install->run($this->createMock(IOutput::class));
		$expected = array_map(static fn (GrantFold $fold): string => $fold->id, GrantFolds::all());
		$this->assertSame($expected, json_decode($this->rig->data->app['mcp'][GrantFoldRunner::APPLIED_KEY] ?? '[]', true));
	}
}
