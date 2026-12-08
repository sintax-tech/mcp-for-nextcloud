<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Guests;

use OCA\Mcp\Access\Guests\ExternalStorageReading;
use OCA\Mcp\Access\Guests\NativeGuests;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The Guests external-storage rule read with a failure kept apart from a known answer. */
final class ExternalStorageReadingTest extends TestCase {
	private bool $guestsEnabled = true;
	private bool $isGuest = true;
	private bool $externalAllowed = false;
	private ?string $failure = null;
	private int $nativeCalls = 0;

	/** @return ExternalStorageReading the reading over doubles driven by the fields above */
	private function reading(): ExternalStorageReading {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnCallback(function (string $app): bool {
			if ($this->failure === 'apps') {
				throw new RuntimeException('app list unreadable');
			}
			return $app === 'guests' && $this->guestsEnabled;
		});
		$guests = $this->createMock(NativeGuests::class);
		$guests->method('isGuest')->willReturnCallback(function (): bool {
			$this->nativeCalls++;
			if ($this->failure === 'guest') {
				throw new RuntimeException('guest status unreadable');
			}
			return $this->isGuest;
		});
		$guests->method('allowExternalStorage')->willReturnCallback(function (): bool {
			if ($this->failure === 'setting') {
				throw new RuntimeException('setting unreadable');
			}
			return $this->externalAllowed;
		});
		return new ExternalStorageReading($apps, $guests);
	}

	public function testKnownAnswersMatchTheGuestsRule(): void {
		$this->assertTrue($this->reading()->hides('guest'));
		$this->externalAllowed = true;
		$this->assertFalse($this->reading()->hides('guest'));
		$this->externalAllowed = false;
		$this->isGuest = false;
		$this->assertFalse($this->reading()->hides('alice'));
		$this->isGuest = true;
		$this->guestsEnabled = false;
		$this->assertFalse($this->reading()->hides('guest'));
	}

	/** Each native read that fails is unknown, never "hidden" and never "not hidden". */
	public function testAnUnreadableAnswerIsUnknown(): void {
		foreach (['apps', 'guest', 'setting'] as $failure) {
			$this->failure = $failure;
			$this->assertNull($this->reading()->hides('guest'), $failure);
		}
	}

	public function testOneReadPerUserAndRequest(): void {
		$reading = $this->reading();
		$reading->hides('guest');
		$this->failure = 'guest';
		$this->assertTrue($reading->hides('guest'));
		$this->assertSame(1, $this->nativeCalls);
	}
}
