<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Mcp\Modules\Files\Integration\MoveWrapperProbe;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\TestCase;

/** A private wrapper that is not the one the move was written for refuses the move instead of stopping the request. */
final class MoveWrapperProbeTest extends TestCase {
	public function testTheKnownWrapperIsSupported(): void {
		$this->assertTrue(MoveWrapperProbe::supports());
	}

	public function testAMissingOrChangedWrapperIsNot(): void {
		$gone = 'OC\\Files\\Storage\\Wrapper\\Gone';
		$other = new class(['storage' => $this->createMock(IStorage::class)]) {
			public function __construct(array $parameters) {
			}
		};
		$changed = new class(['storage' => $this->createMock(IStorage::class)]) extends Wrapper {
			public function rename(string $source, string $target, array $options = []): bool {
				return false;
			}
		};
		// PHP would not let a subclass change these, so the double is a class of its own with the same types.
		$signature = static fn (string $parameters): string => get_class(eval('return new class([]) {
			public function __construct(array $parameters) {}
			public function rename(' . $parameters . '): bool { return false; }
			public function moveFromStorage(\OCP\Files\Storage\IStorage $a, string $b, string $c): bool { return false; }
			public function acquireLock(string $a, int $b, \OCP\Lock\ILockingProvider $c): void {}
			public function releaseLock(string $a, int $b, \OCP\Lock\ILockingProvider $c): void {}
			public function changeLock(string $a, int $b, \OCP\Lock\ILockingProvider $c): void {}
		};'));
		$this->assertTrue(MoveWrapperProbe::supports($signature('string $a, string $b')), 'the double itself is accepted');
		$shapes = array_map($signature, ['string &$a, string $b', 'string $a, string $b = ""', 'string $a, string ...$b']);
		foreach ([$gone, $other::class, $changed::class, ...$shapes] as $class) {
			$this->assertFalse(MoveWrapperProbe::supports($class));
		}
	}
}
