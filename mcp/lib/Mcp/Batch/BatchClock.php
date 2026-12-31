<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Batch;

use Closure;

/**
 * How long a confirmed batch may keep starting items. The window stays below the 60 seconds after which common proxies
 * give up, and no further item starts without the reserve, so the receipt still reaches the client. An item already
 * running is never interrupted.
 */
final class BatchClock {
	/** Seconds a batch may use, planning included. */
	public const WINDOW = 50;
	/** Seconds that must be left before another item starts. */
	public const RESERVE = 10;

	private Closure $clock;
	private int $limit;

	/**
	 * @param Closure(): float|null $clock monotonic seconds; null uses hrtime()
	 * @param int|null $limit PHP execution time limit in seconds, 0 for none; null reads max_execution_time
	 */
	public function __construct(?Closure $clock = null, ?int $limit = null) {
		$this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
		$this->limit = $limit ?? (int)ini_get('max_execution_time');
	}

	/** @return float the moment this batch has to be over, for {@see self::allowsAnother()} */
	public function start(): float {
		return ($this->clock)() + ($this->limit > 0 ? min(self::WINDOW, $this->limit) : self::WINDOW);
	}

	/** @param float $end what {@see self::start()} answered @return bool whether the reserve is still left */
	public function allowsAnother(float $end): bool {
		return $end - ($this->clock)() >= self::RESERVE;
	}
}
