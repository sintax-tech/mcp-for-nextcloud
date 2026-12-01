<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\AdministrativeItemRule;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Policy\PolicyConflict;
use PHPUnit\Framework\TestCase;

/** Administrative directory remains opaque and paginates the complete shared projection. */
final class ItemProtectionDirectoryFacadeTest extends TestCase {
	/** @return void Non-admin and disabled sessions are rejected before all policy reads. */
	public function testEntriesDerivesTheEnabledAdministratorFromSession(): void {
		$f = new FacadeFixture($this);
		$f->admin = false;
		try {
			$f->directory()->entries(1);
			self::fail('Non-administrator admitted');
		} catch (InvalidArgumentException) {
			self::assertSame(0, $f->reads);
		}
		$f->admin = true;
		$f->enabled = false;
		$this->expectException(InvalidArgumentException::class);
		$f->directory()->entries(1);
	}

	/** @return void Global order, ties, second page and total rule count do not depend on provider pages. */
	public function testGlobalPaginationAndOpaquePersonalList(): void {
		$f = new FacadeFixture($this);
		$families = ['card' => 'deck.card', 'event' => 'admin.uid', 'occurrence' => 'occurrence.admin.uid'];
		for ($i = 0; $i < 75; $i++) {
			$family = array_keys($families)[$i % 3];
			$id = sprintf('%032x', $i + 1);
			$f->views[$family]['entries'][] = ['id' => $id, 'type' => $families[$family], 'rules' => 2, 'createdAt' => 100];
			$mark = ['id' => $id, 'kind' => $family, 'createdAt' => 100];
			$mark += $family === 'card' ? ['cardId' => (string)($i + 1)] : ['uid' => 'own-uid', 'pointer' => null];
			if ($family === 'occurrence') {
				$mark['rid'] = 'date:20261201';
			}
			$f->views[$family]['marks'][] = $mark;
		}
		$page = $f->directory()->entries(2);
		self::assertSame(150, $page['totalRules']);
		self::assertCount(25, $page['entries']);
		self::assertSame(sprintf('%032x', 51), $page['entries'][0]['id']);
		self::assertFalse($page['hasMore']);
		self::assertSame(['id', 'type', 'rules', 'createdAt'], array_keys($page['entries'][0]));
		$own = $f->personal()->list('alice', 2);
		self::assertCount(25, $own['items']);
		foreach ($own['items'] as $mark) {
			self::assertArrayNotHasKey('protectedByAdministrator', $mark);
		}
	}

	/** @return void Administrative card input never reads native content or promotes a private mark. */
	public function testCardAdministrativeDispatchHasNoNativeLookup(): void {
		$f = new FacadeFixture($this);
		$f->native->expects(self::never())->method('assertReadable');
		$f->cards->expects(self::once())->method('addAdministrative')->with('0', 'alice', '7')
			->willReturn(['revision' => '1', 'receiptId' => null, 'changed' => true]);
		self::assertTrue($f->directory()->addAdministrativeRule('alice', '0', AdministrativeItemRule::card('7'))['changed']);
	}

	/** @return void Event administrative input and removal use the real engine, with required revision CAS. */
	public function testAdministrativeEventAndStaleRevisionRemainInTheExistingEngine(): void {
		$f = new FacadeFixture($this);
		$rule = AdministrativeItemRule::event(EventExclusionIdentity::administrative('scheduled', 'private-uid', null));
		$result = $f->directory()->addAdministrativeRule('alice', '0', $rule);
		self::assertTrue($result['changed']);
		self::assertSame(['revision', 'changed', 'receiptId'], array_keys($result));
		$this->expectException(PolicyConflict::class);
		$f->directory()->addAdministrativeRule('alice', '0', $rule);
	}

	/** @return void Personal entries can be removed administratively, by exact saved family and without fallback. */
	public function testRemoveRoutesOnlyTheOpaqueEntryFamily(): void {
		$f = new FacadeFixture($this);
		$f->views['card']['entries'] = [['id' => 'opaque', 'type' => 'deck.card.personal', 'rules' => 1, 'createdAt' => 1]];
		$f->cards->expects(self::once())->method('removeAdministrative')->with('0', 'alice', 'opaque')
			->willReturn(['revision' => '1', 'receiptId' => null, 'changed' => true]);
		self::assertTrue($f->directory()->remove('alice', '0', 'opaque')['changed']);
		$this->expectException(InvalidArgumentException::class);
		$f->directory()->remove('alice', '0', 'missing');
	}

	/** @return void Page bounds are checked before the shared snapshot is read. */
	public function testInvalidPageDoesNotReadPolicy(): void {
		$f = new FacadeFixture($this);
		try {
			$f->directory()->entries(10001);
			self::fail('Invalid page admitted');
		} catch (InvalidArgumentException) {
			self::assertSame(0, $f->reads);
		}
	}
}
