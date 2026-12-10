<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\ModuleDenial;
use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Migration\GrantFoldInstallStep;
use OCA\Mcp\Migration\GrantFoldStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/** Exercises the Files preset fold against real resolution and policy storage. */
final class FilesGrantFoldTest extends TestCase {
	private const OLD_FULL = ['read', 'edit', 'create', 'move', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites'];
	private const ADDED = ['move_across', 'import_url'];

	/** @return void Effective grants stay identical under individual, group and default precedence. */
	public function testUpgradePreservesEffectiveGrantsAndRecordsAffectedSources(): void {
		$rig = new GrantFoldRig($this);
		$fold = FilesGrantFold::fold();
		$gate = new GrantFoldGate($rig->config, [$fold]);
		$before = $this->policy($rig, new GrantFoldGate($rig->config, []));
		$after = $this->policy($rig, $gate);
		$full = array_fill_keys(self::OLD_FULL, '1');
		$individual = [
			'full' => $full,
			'cross' => $full + ['move_across' => '1'],
			'rc' => $full + ['import_url' => '1', 'move_across' => '0'],
			'denied' => ['move_across' => '0'],
			'other' => ['edit' => '1'],
			'inherited' => [],
			'overlap' => $full,
			'default' => [],
		];
		$rig->group('team', ['files' => self::OLD_FULL], ['denied', 'inherited', 'overlap']);
		$rig->group('cross-team', ['files' => [...self::OLD_FULL, 'move_across']], ['denied']);
		$rig->group('rc-team', ['files' => self::ADDED], ['overlap']);
		foreach ($individual as $uid => $grants) {
			foreach ($grants as $operation => $value) {
				$rig->data->user[$uid]['mcp']['grant_files_' . $operation] = $value;
			}
		}
		self::assertSame(['files'], $gate->blocked());
		self::assertFalse($after->granted('cross', 'files', 'move_across'));
		$expected = [
			'full' => [false, false], 'cross' => [true, false], 'rc' => [false, true],
			'denied' => [false, false], 'other' => [false, false], 'inherited' => [false, false],
			'overlap' => [true, true], 'default' => [false, false],
		];
		self::assertSame($expected, self::effective($before, array_keys($individual)));
		$groups = array_map($rig->rows(...), ['team', 'cross-team', 'rc-team']);
		(new GrantFoldStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([], $gate->blocked());
		self::assertSame([FilesGrantFold::ID], GrantFoldGate::applied($rig->config));
		self::assertSame($expected, self::effective($after, array_keys($individual)));
		self::assertSame($groups, array_map($rig->rows(...), ['team', 'cross-team', 'rc-team']));
		$settings = [
			'full' => ['move_across' => '0', 'import_url' => '0'], 'cross' => ['move_across' => '1', 'import_url' => '0'],
			'rc' => ['move_across' => '0', 'import_url' => '1'], 'denied' => ['move_across' => '0', 'import_url' => '0'],
		];
		foreach ($individual as $uid => $grants) {
			$raw = $rig->values($uid);
			foreach ($grants + ($settings[$uid] ?? []) as $operation => $value) {
				self::assertSame($value, $raw['grant_files_' . $operation] ?? null, "$uid/$operation");
			}
			self::assertCount(count($grants + ($settings[$uid] ?? [])), $raw, $uid);
		}
		$notice = $rig->notices->get(FilesGrantFold::NOTICE);
		self::assertSame(['items' => [
			['scope' => 'group', 'subject' => 'cross-team', 'operations' => ['import_url']],
			['scope' => 'group', 'subject' => 'team', 'operations' => self::ADDED],
			['scope' => 'user', 'subject' => 'cross', 'operations' => ['import_url']],
			['scope' => 'user', 'subject' => 'denied', 'operations' => ['import_url']],
			['scope' => 'user', 'subject' => 'full', 'operations' => self::ADDED],
		], 'total' => 5], $notice);
		$revision = $rig->revision();
		self::assertSame([], $rig->runner->resume([$fold]));
		self::assertSame($revision, $rig->revision());
		self::assertSame($notice, $rig->notices->get(FilesGrantFold::NOTICE));
	}

	/** @return void A native fresh install records the fold and leaves the factory grants untouched. */
	public function testFreshInstallOnlyRecordsTheFold(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [FilesGrantFold::fold()]);
		(new GrantFoldInstallStep($rig->runner, $gate))->run($this->createMock(IOutput::class));
		self::assertSame([FilesGrantFold::ID], GrantFoldGate::applied($rig->config));
		self::assertSame([], $gate->blocked());
		self::assertSame(['ana' => [false, false]], self::effective($this->policy($rig, $gate), ['ana']));
		self::assertNull($rig->notices->get(FilesGrantFold::NOTICE));
		self::assertSame([], $rig->values('ana'));
	}

	/** @return void A whole-module denial makes even an otherwise Full individual policy ineligible for the fold. */
	public function testModuleDenialKeepsThePresetFromMatching(): void {
		$rig = new GrantFoldRig($this);
		$gate = new GrantFoldGate($rig->config, [FilesGrantFold::fold()]);
		foreach (self::OLD_FULL as $operation) {
			$rig->data->user['ana']['mcp']['grant_files_' . $operation] = '1';
		}
		$rig->data->user['ana']['mcp'][ModuleDenial::key('files')] = '1';
		$before = $rig->values('ana');
		self::assertSame([FilesGrantFold::ID], $rig->runner->run($gate->folds()));
		self::assertSame($before, $rig->values('ana'));
		self::assertNull($rig->notices->get(FilesGrantFold::NOTICE));
		self::assertFalse($this->policy($rig, $gate)->granted('ana', 'files', 'read'));
	}

	/**
	 * @param GrantFoldRig $rig Fixture storage
	 * @param GrantFoldGate $gate Admission before or after the migration
	 * @return GrantPolicy Production resolver over the stored policy
	 */
	private function policy(GrantFoldRig $rig, GrantFoldGate $gate): GrantPolicy {
		return new GrantPolicy($rig->config, $rig->userConfig, $rig->writer, $rig->resolver($gate, $this));
	}

	/**
	 * @param GrantPolicy $policy Production resolution
	 * @param list<string> $users Fixture users
	 * @return array<string,list<bool>> Effective permissions by user, in the order of the two additions
	 */
	private static function effective(GrantPolicy $policy, array $users): array {
		$effective = [];
		foreach ($users as $uid) {
			$effective[$uid] = $policy->within($uid, static fn (): array => array_map(
				static fn (string $operation): bool => $policy->granted($uid, 'files', $operation), self::ADDED));
		}
		return $effective;
	}
}
