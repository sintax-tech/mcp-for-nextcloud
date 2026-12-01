<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Admin;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScope, GroupScopeActivation};
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Settings\GroupScopeRows;
use PHPUnit\Framework\TestCase;

/** Group rows describe saved restrictions only; they never infer a grant or effective member access. */
final class GroupScopeRowsTest extends TestCase {
	/** @return void Only the backend code barrier supplies availability, independently of grants or counts. */
	public function testPresentationDoesNotOpenAnotherFamilyOrRequireAPositiveSelection(): void {
		$rows = (new GroupScopeRows(new GroupScopeActivation(['files' => true])))->forGroup('team', [
			'files' => new GroupScope('team', 'files', '7', []),
		]);
		foreach ($rows as $row) {
			self::assertSame($row['module'] === 'files', $row['active']);
		}
	}

	/** @return void An absent restriction is neutral and shipping activation remains closed. */
	public function testAbsentRestrictionsKeepTheirOwnGroupIdentityAndModuleOrder(): void {
		$rows = (new GroupScopeRows(new GroupScopeActivation()))->forGroup('same-as-a-uid', []);
		self::assertSame(ScopeFamilies::modules(), array_column($rows, 'module'));
		foreach ($rows as $row) {
			self::assertSame('group', $row['subjectType']);
			self::assertSame('same-as-a-uid', $row['groupId']);
			self::assertSame('unrestricted', $row['mode']);
			self::assertNull($row['count']);
			self::assertSame((new GroupScopeActivation())->isActive($row['module']), $row['active']);
			self::assertArrayNotHasKey('uid', $row);
		}
	}

	/** @return void Empty and non-empty restrictions remain distinct from unrestricted. */
	public function testEmptySelectionIsNotReportedAsUnrestrictedOrEffectiveAccess(): void {
		$rows = (new GroupScopeRows(new GroupScopeActivation()))->forGroup('team', [
			'files' => new GroupScope('team', 'files', '7', []),
			'calendar' => new GroupScope('team', 'calendar', '7', ['11', '12']),
		]);
		$byModule = array_column($rows, null, 'module');
		self::assertSame('restricted', $byModule['files']['mode']);
		self::assertSame('restricted', $byModule['calendar']['mode']);
		self::assertSame('unrestricted', $byModule['tasks']['mode']);
		self::assertSame(0, $byModule['files']['count']);
		self::assertSame(2, $byModule['calendar']['count']);
		self::assertNull($byModule['tasks']['count']);
		foreach ($rows as $row) {
			self::assertArrayNotHasKey('allowed', $row);
			self::assertArrayNotHasKey('effective', $row);
			self::assertArrayNotHasKey('items', $row);
		}
	}

	/** @return void Restriction identifiers do not leak through this collection-count summary. */
	public function testSummaryNeverCopiesResourceContentOrResourceIds(): void {
		$rows = (new GroupScopeRows(new GroupScopeActivation()))->forGroup('<team & partners>', [
			'files' => new GroupScope('<team & partners>', 'files', '7', ['42']),
		]);
		self::assertSame(['subjectType', 'groupId', 'module', 'mode', 'count', 'active'], array_keys($rows[0]));
		self::assertStringNotContainsString('42', json_encode($rows, JSON_THROW_ON_ERROR));
		self::assertSame('<team & partners>', $rows[0]['groupId']);
	}

	/** @return void A case-distinct GID must not display another group's saved policy. */
	public function testMismatchingGroupFailsInsteadOfShowingNeutralRows(): void {
		$this->expectException(InvalidArgumentException::class);
		(new GroupScopeRows(new GroupScopeActivation()))->forGroup('team', ['files' => new GroupScope('TEAM', 'files', '7', [])]);
	}

	/** @return void An unknown family cannot disappear and leave an unrestricted-looking summary. */
	public function testUnknownFamilyFailsClosed(): void {
		$this->expectException(InvalidArgumentException::class);
		(new GroupScopeRows(new GroupScopeActivation()))->forGroup('team', ['unknown' => new GroupScope('team', 'files', '7', [])]);
	}

	/** @return void A mislabeled family cannot be shown as another collection type. */
	public function testMismatchingModuleFailsClosed(): void {
		$this->expectException(InvalidArgumentException::class);
		(new GroupScopeRows(new GroupScopeActivation()))->forGroup('team', ['files' => new GroupScope('team', 'calendar', '7', [])]);
	}

	/** @return void Malformed reads never become absence of a restriction. */
	public function testNullAndUntypedStoredValuesFailClosed(): void {
		$refused = 0;
		foreach ([null, [], ['items' => []]] as $value) {
			try {
				(new GroupScopeRows(new GroupScopeActivation()))->forGroup('team', ['files' => $value]);
				self::fail('Malformed saved scope was treated as unrestricted');
			} catch (InvalidArgumentException) {
				$refused++;
			}
		}
		self::assertSame(3, $refused);
	}

	/** @return void A missing group identity is never replaced with a UID or inferred target. */
	public function testEmptyGroupIdentityIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		(new GroupScopeRows(new GroupScopeActivation()))->forGroup('', []);
	}
}
