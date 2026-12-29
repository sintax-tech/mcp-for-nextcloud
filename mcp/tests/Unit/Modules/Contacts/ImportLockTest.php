<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Importing\ImportLock;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/** The import lock when the locking of the server fails: never a hidden result, a lock left behind on purpose, or somebody else's lock released. */
final class ImportLockTest extends TestCase {
	private const UID = '3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92';

	/** @var list<array{0:string, 1:string, 2:array<string, mixed>}> level, message and context of what was logged */
	public array $logged = [];

	/** @return void a failure after the key was taken releases it, and the work does not run */
	public function testAFailureAfterTheKeyWasTakenReleasesIt(): void {
		$locks = new FailingLocks('after');
		self::assertStringContainsString('could not lock', $this->refusal($locks));
		self::assertSame([false, ['acquire', 'release']], [$locks->held, $locks->calls]);
	}

	/** @return void a key somebody else holds is refused as in progress and never released, whatever fails */
	public function testTheKeyOfAnotherImportIsNeverReleased(): void {
		foreach (['none' => 'in progress', 'before' => 'in progress', 'after' => 'in progress', 'check' => 'could not lock'] as $step => $said) {
			$locks = new FailingLocks($step);
			$locks->held = true;
			self::assertStringContainsString($said, $this->refusal($locks), $step);
			self::assertSame([true, []], [$locks->held, $locks->calls], $step);
		}
	}

	/** @return void a failed release keeps the result and is logged with a hash of the UID, never the UID */
	public function testAFailedReleaseKeepsTheResult(): void {
		self::assertSame('receipt', $this->lock(new FailingLocks('release'))->run(self::UID, static fn (): string => 'receipt'));
		[[$level, $message, $context]] = $this->logged;
		self::assertSame(['warning', ImportLock::key(self::UID)], [$level, $context['key']]);
		self::assertStringNotContainsString(self::UID, $message . $context['key'] . $context['exception']->getMessage());
	}

	/** @return void a failed release does not hide why the work failed */
	public function testAFailedReleaseKeepsTheFailureOfTheWork(): void {
		$this->expectExceptionMessage('Unexpected CardDAV status');
		$this->lock(new FailingLocks('release'))->run(self::UID, static fn () => throw new \RuntimeException('Unexpected CardDAV status'));
	}

	/**
	 * @param FailingLocks $locks locking of the server
	 * @return string the refusal, after checking that the work did not run
	 */
	private function refusal(FailingLocks $locks): string {
		try {
			$this->lock($locks)->run(self::UID, static fn () => self::fail('the work ran'));
		} catch (ToolFailure $refusal) {
			return $refusal->getMessage();
		}
	}

	/**
	 * @param FailingLocks $locks locking of the server
	 * @return ImportLock the lock, whose log goes to {@see self::$logged}
	 */
	private function lock(FailingLocks $locks): ImportLock {
		return new ImportLock($locks, new class($this) extends AbstractLogger {
			/** @param ImportLockTest $test where the entries are kept */
			public function __construct(private ImportLockTest $test) {
			}

			/** {@inheritDoc} */
			public function log($level, \Stringable|string $message, array $context = []): void {
				$this->test->logged[] = [$level, (string)$message, $context];
			}
		});
	}
}
