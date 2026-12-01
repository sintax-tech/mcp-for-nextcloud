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
				return ['revision' => '7', 'entries' => [['id' => 'rule-' . $index, 'type' => $family, 'rules' => 1, 'createdAt' => $index]],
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
				if ($case === 'private' && $family === 'event') { $value['entries'][] = ['id' => 'opaque', 'type' => 'event', 'rules' => 1, 'createdAt' => 1, 'owner' => 'private']; }
				$provider->method('snapshot')->willReturn($value); $providers[] = $provider;
			}
			try {
				$reader = new ItemProtectionSnapshotReader($execution, $providers);
				$reader->read('alice', $case === 'status' ? [PersonalMarkTarget::card('7')] : []);
				self::fail('Incomplete projection escaped');
			} catch (PolicyUnavailable) { self::assertTrue(true); }
		}
	}
}
