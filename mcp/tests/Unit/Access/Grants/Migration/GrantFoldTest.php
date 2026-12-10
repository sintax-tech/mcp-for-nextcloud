<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Grants\Migration;

use LogicException;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\FoldRule;
use OCA\Mcp\Access\Grants\Migration\GrantFold;
use PHPUnit\Framework\TestCase;

/**
 * The fold over every combination of stored policies a user can sit in: four individual states per source, two
 * granting groups holding any subset of the sources, membership in none, either or both, and the old defaults. The
 * effective model is the resolver's (individual value, else a granting group, else the default). It proves, per
 * subject, that the new effective access is exactly the rule applied to the old one: nobody gains outside a declared
 * default widening or a base rule, and nobody loses more than the conjunction (or the base) takes.
 */
final class GrantFoldTest extends TestCase {
	/** Individual states of one source: absent, Allow, Deny, and an invalid value, which resolves as a deny. */
	private const STATES = [null, '1', '0', 'x'];

	/** @return list<array{GrantFold, FoldRule}> folds covering both modes and every default shape the catalog allows */
	private static function cases(): array {
		$out = [];
		// Writes: every default denied. Strict edit, base delete.
		$writes = new GrantFold('test-notes', 'notes', [
			new FoldRule('edit', ['edit', 'legacy_split'], FoldRule::ALL),
			new FoldRule('delete', ['delete', 'legacy_occ'], FoldRule::BASE, 'delete', 'note.delete'),
		], ['edit' => false, 'legacy_split' => false, 'delete' => false, 'legacy_occ' => false]);
		$out[] = [$writes, $writes->rules[0]];
		$out[] = [$writes, $writes->rules[1]];
		// A read allowed by default joined with a denied source, the result denied by default from now on (the Mail case).
		$logs = new GrantFold('test-logs', 'logs', [new FoldRule('read', ['read', 'legacy_msg'], FoldRule::ALL)], ['read' => true, 'legacy_msg' => false]);
		$out[] = [$logs, $logs->rules[0]];
		// The same join with a declared wider default (the Calendar subscriptions case).
		$notes = new GrantFold('test-read', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::ALL, null, 'note.read', true)], ['read' => true, 'legacy_sub' => false]);
		$out[] = [$notes, $notes->rules[0]];
		// A rename whose base was allowed by default and the absorbed source was not.
		$rename = new GrantFold('test-rename', 'notes', [new FoldRule('read', ['legacy_read', 'legacy_more'], FoldRule::BASE, 'legacy_read', 'note.more')], ['legacy_read' => true, 'legacy_more' => false]);
		$out[] = [$rename, $rename->rules[0]];
		$renameWrite = new GrantFold('test-write-rename', 'notes', [new FoldRule('edit', ['legacy_edit'], FoldRule::BASE, 'legacy_edit')], ['legacy_edit' => false]);
		$out[] = [$renameWrite, $renameWrite->rules[0]];
		$readBase = new GrantFold('test-read-base', 'notes', [new FoldRule('read', ['read', 'legacy_sub'], FoldRule::BASE, 'read', 'note.read')], ['read' => true, 'legacy_sub' => false]);
		$out[] = [$readBase, $readBase->rules[0]];
		$renameAll = new GrantFold('test-rename-all', 'notes', [new FoldRule('edit', ['legacy_a', 'legacy_b'], FoldRule::ALL)], ['legacy_a' => false, 'legacy_b' => false]);
		$out[] = [$renameAll, $renameAll->rules[0]];
		return $out;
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

	/** @param list<string> $items @return list<string> the items selected by the bits of $mask */
	private static function subset(array $items, int $mask): array {
		return array_values(array_filter($items, static fn (string $item, int $i): bool => ($mask >> $i & 1) === 1, ARRAY_FILTER_USE_BOTH));
	}

	public function testEveryUserEndsWithExactlyTheRuleOverWhatTheyHad(): void {
		$checked = 0;
		foreach (self::cases() as [$fold, $rule]) {
			$sources = $rule->sources;
			$newDefault = GrantPolicy::defaultGranted($fold->module, $rule->result);
			foreach (self::combinations(count($sources)) as $states) {
				$raw = array_combine($sources, $states);
				foreach (range(0, (1 << count($sources)) - 1) as $maskA) {
					foreach (range(0, (1 << count($sources)) - 1) as $maskB) {
						foreach (range(0, 3) as $membership) {
							$groups = [];
							if (($membership & 1) === 1) { $groups[] = self::subset($sources, $maskA); }
							if (($membership & 2) === 2) { $groups[] = self::subset($sources, $maskB); }
							$after = array_map(static fn (array $held): array => $fold->group('g', $held)['grants'], $groups);
							$values = $fold->user('u', $raw, $groups, $after)['values'];
							$old = static function (string $source) use ($raw, $groups, $fold): bool {
								if ($raw[$source] !== null) { return $raw[$source] === '1'; }
								foreach ($groups as $held) { if (in_array($source, $held, true)) { return true; } }
								return $fold->oldDefaults[$source];
							};
							$expected = $rule->target($old) && !array_filter($sources, static fn (string $s): bool => $raw[$s] !== null && $raw[$s] !== '1');
							$stored = $values[$rule->result];
							$now = $stored !== null ? $stored === '1' : ($newDefault || in_array(true, array_map(static fn (array $g): bool => in_array($rule->result, $g, true), $after), true));
							$context = (string)json_encode([$fold->id, $rule->result, $raw, $groups, $values]);
							$explicitDeny = array_filter($sources, static fn (string $s): bool => $raw[$s] !== null && $raw[$s] !== '1') !== [];
							if ($explicitDeny) {
								$this->assertSame('0', $stored, 'explicit denial: ' . $context);
								$this->assertFalse($stored === null || $stored === '1', 'a future group allows the result: ' . $context);
							} elseif ($rule->target(static fn (string $source): bool => $raw[$source] === '1')) {
								$this->assertSame('1', $stored, 'explicit allow: ' . $context);
							}
							if ($rule->defaultWidens) {
								// The approved widening reaches only a source left to the default, never an explicit Deny.
								$this->assertTrue($now || !$expected, 'loss: ' . $context);
								$explicitDeny = array_filter($sources, static fn (string $s): bool => $raw[$s] !== null && $raw[$s] !== '1') !== [];
								$this->assertSame(!$explicitDeny, $now, 'widening: ' . $context);
							} else {
								$this->assertSame($expected, $now, $context);
							}
							++$checked;
						}
					}
				}
			}
		}
		$this->assertSame(7 * 16 * 64 + 4 * 16, $checked);
	}

	public function testAGroupNeverGivesAMemberMoreThanTheirOwnTarget(): void {
		// A group row is added only where the rule holds for the group itself, so it holds for every member.
		$logs = new GrantFold('test-logs', 'logs', [new FoldRule('read', ['read', 'legacy_msg'], FoldRule::ALL)], ['read' => true, 'legacy_msg' => false]);
		$this->assertSame(['read'], $logs->group('mail-readers', ['legacy_msg'])['grants'], 'messages only: the old read came from the default');
		$this->assertSame([], $logs->group('readers', ['read'])['grants']);
		$this->assertSame(['read'], $logs->group('both', ['read', 'legacy_msg'])['grants']);
		// A member who denied read individually keeps the Deny.
		$this->assertSame('0', $logs->user('u', ['read' => '0', 'legacy_msg' => null], [['legacy_msg']], [['read']])['values']['read']);
		// The Mail case of PM-76: messages allowed, read left to the old default, the new default denied: an explicit Allow.
		$this->assertSame('1', $logs->user('u', ['read' => null, 'legacy_msg' => '1'], [], [])['values']['read']);
	}

	public function testNoKeyIsWrittenWhereGroupsAndTheDefaultAlreadyAnswer(): void {
		[$fold] = self::cases()[0];
		$this->assertSame(['edit' => null, 'delete' => null], $fold->user('u', ['edit' => null, 'legacy_split' => null, 'delete' => null, 'legacy_occ' => null], [['edit', 'legacy_split']], [['edit']])['values']);
		// Two groups gave the two halves of the conjunction: the user keeps edit individually.
		$kept = $fold->user('u', ['edit' => null, 'legacy_split' => null, 'delete' => null, 'legacy_occ' => null], [['edit'], ['legacy_split']], [[], []]);
		$this->assertSame('1', $kept['values']['edit']);
		$this->assertSame(['kept'], array_column($kept['changes'], 'change'));
		// A stored value that still says the same stays as it is.
		$this->assertSame('1', $fold->user('u', ['edit' => '1', 'legacy_split' => '1'], [], [])['values']['edit']);
		$this->assertSame('0', $fold->user('u', ['edit' => 'x', 'legacy_split' => null], [], [])['values']['edit']);
	}

	public function testReviewEntriesNameEveryChangedSubject(): void {
		[$fold] = self::cases()[0];
		$entries = static fn (array $changes): array => array_map(static fn (array $c): string => implode(' ', [$c['scope'], (string)$c['subject'], $c['operation'], $c['change'], implode(',', $c['missing']), implode(',', $c['covered'])]), $changes);
		$this->assertSame([], $fold->user('u', ['edit' => '1', 'legacy_split' => '1', 'delete' => null, 'legacy_occ' => null], [], [])['changes']);
		$this->assertSame(['user u edit lost legacy_split '], $entries($fold->user('u', ['edit' => '1', 'legacy_split' => null], [], [])['changes']));
		$baseLoss = $fold->user('u', ['delete' => '1', 'legacy_occ' => '0'], [], [])['changes'];
		$this->assertSame(['user u delete lost legacy_occ '], $entries($baseLoss));
		$this->assertNull($baseLoss[0]['note']);
		// Only the absorbed source was allowed: what it gave is lost, and the notice says so.
		$this->assertSame(['user u delete absorbed delete legacy_occ'], $entries($fold->user('u', ['delete' => '0', 'legacy_occ' => '1'], [], [])['changes']));
		$this->assertSame(['group g edit lost legacy_split ', 'group g delete widened legacy_occ '], $entries($fold->group('g', ['edit', 'delete'])['changes']));
		$this->assertSame(['group g delete absorbed delete legacy_occ'], $entries($fold->group('g', ['legacy_occ'])['changes']));
		$this->assertSame([], $fold->defaults());
		[$logs] = self::cases()[2];
		$this->assertSame(['default  read lost legacy_msg '], $entries($logs->defaults()));
		[$read] = self::cases()[3];
		$this->assertSame(['default  read widened legacy_sub '], $entries($read->defaults()));
		$this->assertSame('note.read', $read->defaults()[0]['note']);
		[$rename] = self::cases()[4];
		$this->assertSame(['default  read widened legacy_more '], $entries($rename->defaults()));
	}

	public function testStaleOperationsAreTheSourcesThatAreNoResult(): void {
		$fold = new GrantFold('test-notes', 'notes', [
			new FoldRule('edit', ['edit', 'legacy_split'], FoldRule::ALL),
			new FoldRule('delete', ['delete', 'legacy_occ'], FoldRule::BASE, 'delete'),
		], ['edit' => false, 'legacy_split' => false, 'delete' => false, 'legacy_occ' => false, 'legacy_gone' => true], ['legacy_gone']);
		$this->assertSame(['legacy_gone', 'edit', 'legacy_split', 'delete', 'legacy_occ'], $fold->sources());
		$this->assertSame(['legacy_gone', 'legacy_split', 'legacy_occ'], $fold->stale());
	}

	public function testInvalidFoldsAreRefused(): void {
		$writes = ['edit' => false, 'legacy' => false];
		$cases = [
			'id' => static fn () => new GrantFold('Bad Id', 'notes', [], []),
			'result outside the catalog' => static fn () => new GrantFold('x', 'notes', [new FoldRule('nope', ['nope'], FoldRule::ALL)], ['nope' => false]),
			'stale still in catalog' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'delete'], FoldRule::ALL)], ['edit' => false, 'delete' => false]),
			'duplicate result' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit'], FoldRule::ALL), new FoldRule('edit', ['edit'], FoldRule::ALL)], ['edit' => false]),
			'missing old default' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'legacy'], FoldRule::ALL)], ['edit' => false]),
			'extra old default' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'legacy'], FoldRule::ALL)], $writes + ['other' => false]),
			'undeclared widening' => static fn () => new GrantFold('x', 'notes', [new FoldRule('read', ['read', 'legacy'], FoldRule::ALL)], ['read' => true, 'legacy' => false]),
			'narrowing' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'legacy'], FoldRule::ALL)], ['edit' => true, 'legacy' => true]),
			'declared but not widening' => static fn () => new GrantFold('x', 'notes', [new FoldRule('edit', ['edit', 'legacy'], FoldRule::ALL, null, null, true)], $writes),
			'empty sources' => static fn () => new FoldRule('edit', [], FoldRule::ALL),
			'repeated source' => static fn () => new FoldRule('edit', ['edit', 'edit'], FoldRule::ALL),
			'base in ALL' => static fn () => new FoldRule('edit', ['edit'], FoldRule::ALL, 'edit'),
			'BASE without base' => static fn () => new FoldRule('edit', ['edit'], FoldRule::BASE),
			'base outside sources' => static fn () => new FoldRule('edit', ['edit'], FoldRule::BASE, 'other'),
			'unknown mode' => static fn () => new FoldRule('edit', ['edit'], 'any'),
		];
		foreach ($cases as $name => $case) {
			try {
				$case();
				$this->fail($name . ' must be refused');
			} catch (LogicException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
