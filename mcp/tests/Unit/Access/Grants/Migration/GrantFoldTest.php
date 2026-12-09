<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use LogicException;
use OCA\Mcp\Access\Grants\Migration\FoldRule;
use OCA\Mcp\Access\Grants\Migration\GrantFold;
use PHPUnit\Framework\TestCase;

/**
 * The fold rules over every combination of stored policies: three individual states per source, every group holding
 * and the code default. The effective model is the resolver's (individual value, else a group that grants, else the
 * default), so the strict rule is proven never to widen and the base rule never to change what the base allowed.
 */
final class GrantFoldTest extends TestCase {
	/** Individual states of one source: absent, Allow, Deny, and an invalid value, which resolves as a deny. */
	private const STATES = [null, '1', '0', 'x'];

	/** @return GrantFold a fold over the Notes catalog with two operations that left it */
	private static function fold(): GrantFold {
		return new GrantFold('test-notes', 'notes', [
			new FoldRule('edit', ['edit', 'legacy_split'], FoldRule::ALL),
			new FoldRule('delete', ['delete', 'legacy_occ'], FoldRule::BASE, 'delete', 'note.delete'),
		], ['legacy_gone']);
	}

	/**
	 * @param string|null $individual stored individual value
	 * @param bool $group whether a group of the user grants it
	 * @param bool $default the code default
	 * @return bool what the resolver answers
	 */
	private static function effective(?string $individual, bool $group, bool $default): bool {
		return $individual !== null ? $individual === '1' : ($group || $default);
	}

	/** @return list<list<string|null>> every combination of individual states of n sources */
	private static function combinations(int $n): array {
		$out = [[]];
		for ($i = 0; $i < $n; ++$i) {
			$next = [];
			foreach ($out as $prefix) {
				foreach (self::STATES as $state) {
					$next[] = [...$prefix, $state];
				}
			}
			$out = $next;
		}
		return $out;
	}

	public function testStrictRuleNeverWidensAtAnyLevel(): void {
		$rule = new FoldRule('edit', ['edit', 'legacy_split', 'legacy_occ'], FoldRule::ALL);
		$checked = 0;
		foreach (self::combinations(3) as $states) {
			$raw = array_combine($rule->sources, $states);
			$value = $rule->individual($raw);
			// Two groups, each holding any subset of the sources, and any defaults of the sources; the result's default
			// is what the fold accepts without a declared widening (no wider than their conjunction).
			foreach (range(0, 7) as $maskA) {
				foreach (range(0, 7) as $maskB) {
					foreach (range(0, 7) as $maskDefault) {
						$heldA = self::subset($rule->sources, $maskA);
						$heldB = self::subset($rule->sources, $maskB);
						$defaults = self::subset($rule->sources, $maskDefault);
						$before = true;
						foreach ($rule->sources as $source) {
							$before = $before && self::effective($raw[$source], in_array($source, $heldA, true) || in_array($source, $heldB, true), in_array($source, $defaults, true));
						}
						$after = self::effective($value, $rule->group($heldA) || $rule->group($heldB), $rule->folded(array_fill_keys($rule->sources, false) + array_fill_keys($defaults, true)));
						$this->assertFalse($after && !$before, (string)json_encode([$states, $heldA, $heldB, $defaults]));
						++$checked;
					}
				}
			}
		}
		$this->assertSame(64 * 64 * 8, $checked);
	}

	public function testStrictIndividualThreeStateTable(): void {
		$rule = new FoldRule('edit', ['edit', 'legacy_split'], FoldRule::ALL);
		$expected = [
			// [edit, legacy_split] => result
			[[null, null], null], [['1', null], null], [[null, '1'], null], [['1', '1'], '1'],
			[['0', null], '0'], [[null, '0'], '0'], [['1', '0'], '0'], [['0', '1'], '0'], [['0', '0'], '0'],
			[['x', '1'], '0'], [['1', 'x'], '0'], [['x', null], '0'],
		];
		foreach ($expected as [$states, $result]) {
			$this->assertSame($result, $rule->individual(['edit' => $states[0], 'legacy_split' => $states[1]]), json_encode($states));
		}
	}

	public function testBaseRuleKeepsExactlyTheBasePolicy(): void {
		$rule = new FoldRule('delete', ['delete', 'legacy_occ'], FoldRule::BASE, 'delete');
		foreach (self::combinations(2) as [$base, $absorbed]) {
			$this->assertSame($base, $rule->individual(['delete' => $base, 'legacy_occ' => $absorbed]));
		}
		$this->assertTrue($rule->group(['delete']));
		$this->assertTrue($rule->group(['delete', 'legacy_occ']));
		$this->assertFalse($rule->group(['legacy_occ']));
		$this->assertFalse($rule->group([]));
	}

	public function testIndividualEntriesNameEveryChangedPolicy(): void {
		$fold = self::fold();
		$this->assertSame([], $fold->individual('u', ['edit' => '1', 'legacy_split' => '1', 'delete' => null, 'legacy_occ' => null, 'legacy_gone' => '1'])['changes']);
		$lost = $fold->individual('u', ['edit' => '1', 'legacy_split' => null]);
		$this->assertSame(['edit' => null, 'delete' => null], $lost['values']);
		$this->assertSame([['scope' => 'user', 'subject' => 'u', 'module' => 'notes', 'operation' => 'edit', 'change' => 'lost', 'note' => null, 'missing' => ['legacy_split']]], $lost['changes']);
		$denied = $fold->individual('u', ['edit' => null, 'legacy_split' => '0']);
		$this->assertSame('0', $denied['values']['edit']);
		$this->assertSame(['denied'], array_column($denied['changes'], 'change'));
		$this->assertSame(['legacy_split'], $denied['changes'][0]['missing']);
		$both = $fold->individual('u', ['edit' => '1', 'legacy_split' => '0']);
		$this->assertSame('0', $both['values']['edit']);
		$this->assertSame(['denied'], array_column($both['changes'], 'change'));
		// An explicit Deny of the result itself stays a Deny and is no news.
		$this->assertSame([], $fold->individual('u', ['edit' => '0', 'legacy_split' => '0'])['changes']);
		$widened = $fold->individual('u', ['delete' => '1', 'legacy_occ' => '0']);
		$this->assertSame('1', $widened['values']['delete']);
		$this->assertSame([['scope' => 'user', 'subject' => 'u', 'module' => 'notes', 'operation' => 'delete', 'change' => 'widened', 'note' => 'note.delete', 'missing' => ['legacy_occ']]], $widened['changes']);
		$this->assertSame([], $fold->individual('u', ['delete' => '1', 'legacy_occ' => '1'])['changes']);
	}

	public function testGroupEntries(): void {
		$fold = self::fold();
		$out = $fold->group('staff', ['edit', 'delete']);
		$this->assertSame(['delete'], $out['grants']);
		$this->assertSame([['lost', 'edit', ['legacy_split']], ['widened', 'delete', ['legacy_occ']]],
			array_map(static fn (array $c): array => [$c['change'], $c['operation'], $c['missing']], $out['changes']));
		$this->assertSame(['edit', 'delete'], $fold->group('staff', ['edit', 'legacy_split', 'delete', 'legacy_occ'])['grants']);
		$this->assertSame([], $fold->group('staff', ['legacy_split', 'legacy_occ'])['grants']);
		$this->assertSame(['lost'], array_column($fold->group('staff', ['legacy_split'])['changes'], 'change'));
	}

	public function testStaleOperationsAreTheSourcesThatAreNoResult(): void {
		$fold = self::fold();
		$this->assertSame(['legacy_gone', 'edit', 'legacy_split', 'delete', 'legacy_occ'], $fold->sources());
		$this->assertSame(['legacy_gone', 'legacy_split', 'legacy_occ'], $fold->stale());
	}

	public function testDefaultsOfWritesAreNotNews(): void {
		$this->assertSame([], self::fold()->defaults());
	}

	public function testAWideningDefaultMustBeDeclared(): void {
		try {
			new GrantFold('test-read', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL)]);
			$this->fail('An undeclared wider default must refuse the fold');
		} catch (LogicException $e) {
			$this->assertSame('A fold would widen a default without declaring it', $e->getMessage());
		}
		$fold = new GrantFold('test-read', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL, null, 'note.read', true)]);
		$this->assertSame([['scope' => 'default', 'subject' => null, 'module' => 'notes', 'operation' => 'read', 'change' => 'widened', 'note' => 'note.read', 'missing' => ['legacy_sub']]], $fold->defaults());
	}

	public function testARenameKeepsItsDefaultWithoutNews(): void {
		$fold = new GrantFold('test-rename', 'notes', [new FoldRule('edit', ['legacy_read'], FoldRule::BASE, 'legacy_read')], ['read_gone']);
		$this->assertSame([], $fold->defaults());
		$this->assertSame(['read_gone', 'legacy_read'], $fold->stale());
	}

	public function testInvalidFoldsAreRefused(): void {
		$cases = [
			static fn () => new GrantFold('Bad Id', 'notes', []),
			static fn () => new GrantFold('x', 'notes', [new FoldRule('nope', ['nope'], FoldRule::ALL)]),
			static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'delete'], FoldRule::ALL)]),
			static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit'], FoldRule::ALL), new FoldRule('edit', ['edit'], FoldRule::ALL)]),
			static fn () => new FoldRule('edit', [], FoldRule::ALL),
			static fn () => new FoldRule('edit', ['edit', 'edit'], FoldRule::ALL),
			static fn () => new FoldRule('edit', ['edit'], FoldRule::ALL, 'edit'),
			static fn () => new FoldRule('edit', ['edit'], FoldRule::BASE),
			static fn () => new FoldRule('edit', ['edit'], FoldRule::BASE, 'other'),
			static fn () => new FoldRule('edit', ['edit'], 'any'),
		];
		foreach ($cases as $i => $case) {
			try {
				$case();
				$this->fail('Case ' . $i . ' must be refused');
			} catch (LogicException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	/** @param list<string> $items @return list<string> the items selected by the bits of $mask */
	private static function subset(array $items, int $mask): array {
		return array_values(array_filter($items, static fn (string $item, int $i): bool => ($mask >> $i & 1) === 1, ARRAY_FILTER_USE_BOTH));
	}
}
