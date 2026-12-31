<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Tables\Creation\{CreateRowsCheck, CreateRowsHandler, CreateRowsPlan, CreateRowsPreview};
use OCA\Mcp\Modules\Tables\Integration\{RowBatchLock, RowBatchReader, TablesServices};
use OCA\Mcp\Modules\Tables\Writing\{RowWriteFlow, RowWritePlan};
use OCP\Lock\{ILockingProvider, LockedException};
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/** The list of new rows over the same preflight, plan and writer as the single creation, with a lock and a clock a test can move. */
final class CreateRowsRig {
	/** @var array<string, true> locks held now */
	public array $held = [];
	/** @var list<string> locks taken so far */
	public array $taken = [];
	/** False as on a server with file locking switched off: taking a lock works and nothing is held. */
	public bool $locking = true;
	/** @var bool|\Throwable what the MCP policy answers now, or throws */
	public bool|\Throwable $admits = true;
	/** @var list<list<mixed>> what the policy was asked before each row */
	public array $asked = [];
	/** Seconds on the clock of the batch. */
	public float $now = 0.0;
	/** @var list<array{string, array<string, mixed>}> what was logged */
	public array $logged = [];
	public readonly CreateRowsHandler $handler;
	public readonly CreateRowsPreview $preview;

	/**
	 * @param TestCase $test the running test
	 * @param RowWriteFlow $flow the single creation, whose collaborators the list shares
	 * @param TablesServices $app native readers
	 * @param PlanState $states plan states
	 */
	public function __construct(TestCase $test, RowWriteFlow $flow, TablesServices $app, PlanState $states) {
		$locks = \Closure::bind(static fn (): object => TestCase::createStub(ILockingProvider::class), null, TestCase::class)();
		$locks->method('acquireLock')->willReturnCallback(function (string $path): void {
			if (isset($this->held[$path])) {
				throw new LockedException($path);
			}
			if ($this->locking) {
				$this->held[$path] = true;
			}
			$this->taken[] = $path;
		});
		$locks->method('isLocked')->willReturnCallback(fn (string $path): bool => isset($this->held[$path]));
		$locks->method('releaseLock')->willReturnCallback(function (string $path): void {
			unset($this->held[$path]);
		});
		$admission = \Closure::bind(static fn (): object => TestCase::createStub(RenewedAdmission::class), null, TestCase::class)();
		$admission->method('admits')->willReturnCallback(function (mixed ...$question): bool {
			$this->asked[] = $question;
			return $this->admits instanceof \Throwable ? throw $this->admits : $this->admits;
		});
		$logger = new class($this) extends AbstractLogger {
			/** @param CreateRowsRig $rig receives the records */
			public function __construct(private CreateRowsRig $rig) {
			}

			/** {@inheritDoc} */
			public function log($level, \Stringable|string $message, array $context = []): void {
				$this->rig->logged[] = [(string)$message, $context];
			}
		};
		$part = static fn (string $name): object => (fn () => $this->$name)->call($flow);
		$plans = $part('plans');
		\assert($plans instanceof RowWritePlan);
		$reader = new RowBatchReader($app);
		$check = new CreateRowsCheck($part('preflight'), $plans, $reader);
		$plan = new CreateRowsPlan($check, $reader, $plans, $states);
		$this->preview = new CreateRowsPreview($plan);
		$this->handler = new CreateRowsHandler($admission, $plan, $check, $plans, $part('writer'), new RowBatchLock($locks), new BatchClock(fn (): float => $this->now, 0), $logger);
	}

	/**
	 * @param TestCase $test the running test
	 * @param TablesServices $app the fake Tables app
	 * @param string $user session user
	 * @return self the list tool for that user
	 */
	public static function of(TestCase $test, TablesServices $app, string $user = 'alice'): self {
		$flow = TablesWriteWiring::flow($test, $app, $user);
		$plans = (fn () => $this->plans)->call($flow);
		return new self($test, $flow, $app, (fn () => $this->states)->call($plans));
	}
}
