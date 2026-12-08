<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\{ItemProtectionReadProvider, ItemProtectionSnapshotReader};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use PHPUnit\Framework\TestCase;

/** Common facade reads share one existing mutex and never accept a partial or revision-mixed projection. */
final class ItemProtectionSnapshotReaderTest extends TestCase {
	/** @return void All families are read under one lock, with complete status and global ordering. */
	public function testAllFamiliesUseOneMutexAndOneRevision(): void {
		$locked = false;
		$execution = $this->createMock(PolicyExecutionContract::class);
		$execution->expects(self::once())->method('underMutex')->willReturnCallback(static function ($read) use (&$locked) {
			$locked = true; try { return $read(); } finally { $locked = false; }
		});
		$providers = [];
		foreach (['card', 'event', 'occurrence'] as $index => $family) {
			$provider = $this->createMock(ItemProtectionReadProvider::class); $provider->method('family')->willReturn($family);
			$provider->expects(self::once())->method('snapshot')->willReturnCallback(static function (string $actor, array $targets, array $contexts) use (&$locked, $family, $index): array {
				self::assertTrue($locked); self::assertSame('alice', $actor); self::assertSame([], $contexts);
				self::assertCount($family === 'card' ? 1 : 0, $targets);
				return ['revision' => '7', 'entries' => [['id' => 'rule-' . $index, 'type' => ['card' => 'deck.card', 'event' => 'admin.uid', 'occurrence' => 'occurrence.admin.uid'][$family], 'rules' => 1, 'createdAt' => $index]],
					'marks' => [], 'status' => $family === 'card' ? ['deck.card:7' => ['markedByYou' => false, 'protectedByAdministrator' => false]] : []];
			}); $providers[] = $provider;
		}
		$view = (new ItemProtectionSnapshotReader($execution, $providers))->read('alice', [PersonalMarkTarget::card('7')]);
		self::assertSame('7', $view['revision']); self::assertSame(['rule-2', 'rule-1', 'rule-0'], array_column($view['entries'], 'id'));
		self::assertSame(['deck.card:7' => ['markedByYou' => false, 'protectedByAdministrator' => false]], $view['status']);
	}

	/** @return void Missing families, divergent revisions and extra private admin fields all fail the complete read. */
	public function testPartialOrInconsistentViewsNeverEscape(): void {
		foreach (['missing', 'revision', 'private', 'status'] as $case) {
			$execution = $this->createMock(PolicyExecutionContract::class);
			$execution->method('underMutex')->willReturnCallback(static fn ($read) => $read());
			$providers = [];
			foreach (['card', 'event', 'occurrence'] as $family) {
				if ($case === 'missing' && $family === 'occurrence') { continue; }
				$provider = $this->createMock(ItemProtectionReadProvider::class); $provider->method('family')->willReturn($family);
				$value = ['revision' => $case === 'revision' && $family === 'event' ? '8' : '7', 'entries' => [], 'marks' => [], 'status' => []];
				if ($case === 'private' && $family === 'event') { $value['entries'][] = ['id' => 'opaque', 'type' => 'admin.uid', 'rules' => 1, 'createdAt' => 1, 'owner' => 'private']; }
				$provider->method('snapshot')->willReturn($value); $providers[] = $provider;
			}
			try {
				$reader = new ItemProtectionSnapshotReader($execution, $providers);
				$reader->read('alice', $case === 'status' ? [PersonalMarkTarget::card('7')] : []);
				self::fail('Incomplete projection escaped');
			} catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}
	/** @return void A family cannot publish another family's admin type or a malformed personal mark. */
	public function testWrongFamilyAndIncompleteMarksFailTheWholeSnapshot(): void {
		foreach (['family', 'mark'] as $case) {
			$execution = $this->createMock(PolicyExecutionContract::class);
			$execution->method('underMutex')->willReturnCallback(static fn ($read) => $read());
			$providers = [];
			foreach (['card', 'event', 'occurrence'] as $family) {
				$provider = $this->createMock(ItemProtectionReadProvider::class);
				$provider->method('family')->willReturn($family);
				$view = ['revision' => '7', 'entries' => [], 'marks' => [], 'status' => []];
				if ($family === 'card' && $case === 'family') $view['entries'][] = ['id' => 'opaque', 'type' => 'admin.uid', 'rules' => 1, 'createdAt' => 1];
				if ($family === 'event' && $case === 'mark') $view['marks'][] = ['id' => 'opaque', 'kind' => 'event', 'createdAt' => 1];
				$provider->method('snapshot')->willReturn($view); $providers[] = $provider;
			}
			try { (new ItemProtectionSnapshotReader($execution, $providers))->read('alice'); self::fail('Invalid projection escaped'); }
			catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}

	/** @return void Equal creation times are ordered globally by opaque ID, independent of provider iteration. */
	public function testGlobalTieOrderingIsStableAcrossFamilies(): void {
		$execution = $this->createMock(PolicyExecutionContract::class);
		$execution->method('underMutex')->willReturnCallback(static fn ($read) => $read());
		$providers = [];
		foreach (['card' => ['z', 'deck.card'], 'event' => ['a', 'admin.uid'], 'occurrence' => ['m', 'occurrence.admin.uid']] as $family => [$id, $type]) {
			$provider = $this->createMock(ItemProtectionReadProvider::class);
			$provider->method('family')->willReturn($family);
			$provider->method('snapshot')->willReturn(['revision' => '7', 'entries' => [['id' => $id, 'type' => $type, 'rules' => 1, 'createdAt' => 1]], 'marks' => [], 'status' => []]);
			$providers[] = $provider;
		}
		$view = (new ItemProtectionSnapshotReader($execution, $providers))->read('alice');
		self::assertSame(['a', 'm', 'z'], array_column($view['entries'], 'id'));
	}

}
