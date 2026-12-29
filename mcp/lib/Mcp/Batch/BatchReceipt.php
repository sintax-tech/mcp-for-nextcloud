<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Batch;

use OCA\Mcp\Platform\Text\VisibleText;

/**
 * What happened to every item of a confirmed batch. Each item ends in exactly one group: applied (written and read
 * back), failed (nothing was written), uncertain (something may have been written) or not_attempted, which is every item
 * nobody recorded. It only counts and presents: the module writes, checks and decides whether to go on.
 */
final class BatchReceipt {
	/** Written and verified. */
	public const APPLIED = 'applied';
	/** Refused with nothing written. */
	public const FAILED = 'failed';
	/** The write may have left something behind. */
	public const UNCERTAIN = 'uncertain';
	/** Never started. */
	public const NOT_ATTEMPTED = 'not_attempted';
	/** Key of the counts, by which {@see BatchReceiptRows} recognizes a batch receipt. */
	public const KEY = 'batch';

	/** @var array<string, array<int, array<string, mixed>>> recorded items by status and index */
	private array $groups = [self::APPLIED => [], self::FAILED => [], self::UNCERTAIN => []];
	private ?string $stopped = null;
	/** @var array<int, true> items the receipt names only by position */
	private array $concealed = [];

	/** @param list<string> $labels name a person recognizes each item by, in request order */
	public function __construct(private array $labels) {
	}

	/** @param int $index item @param array<string, mixed> $facts verified facts of the new state */
	public function applied(int $index, array $facts = []): void {
		$this->record(self::APPLIED, $index, $facts);
	}

	/** @param int $index item @param string $reason client-safe reason; nothing was written for it */
	public function failed(int $index, string $reason): void {
		$this->record(self::FAILED, $index, ['reason' => $reason]);
	}

	/** @param int $index item @param string $reason client-safe reason; something may have been written */
	public function uncertain(int $index, string $reason): void {
		$this->record(self::UNCERTAIN, $index, ['reason' => $reason]);
	}

	/**
	 * Takes back an applied item whose result is no longer the one that was verified. Whatever is there now belongs to
	 * somebody else, so the receipt keeps only its position.
	 *
	 * @param int $index applied item
	 * @param string $reason client-safe reason
	 */
	public function doubted(int $index, string $reason): void {
		if (!isset($this->groups[self::APPLIED][$index])) {
			throw new \LogicException('Only an applied batch item can be doubted');
		}
		unset($this->groups[self::APPLIED][$index]);
		$this->groups[self::UNCERTAIN][$index] = ['index' => $index, 'reason' => $reason];
		ksort($this->groups[self::UNCERTAIN]);
	}

	/** @param string $reason client-safe reason no further item starts */
	public function stop(string $reason): void {
		$this->stopped = $reason;
	}

	/** @param list<int>|null $indexes items that may not be shown any more, null for all: the receipt keeps their group and position, nothing else */
	public function conceal(?array $indexes): void {
		$this->concealed = array_fill_keys($indexes ?? array_keys($this->labels), true);
	}

	/** @return bool whether no item has an outcome yet */
	public function untouched(): bool {
		return array_filter($this->groups) === [];
	}

	/**
	 * @param array<string, mixed> $facts what the module says about the whole batch
	 * @return array<string, mixed> counts, one-sentence outcome, the module's facts and the items of each group
	 */
	public function toArray(array $facts = []): array {
		$groups = array_map('array_values', $this->groups);
		$recorded = array_replace(...array_values($this->groups));
		$groups[self::NOT_ATTEMPTED] = [];
		foreach (array_keys($this->labels) as $index) {
			if (!isset($recorded[$index])) {
				$groups[self::NOT_ATTEMPTED][] = $this->item($index) + ($this->stopped === null ? [] : ['reason' => $this->stopped]);
			}
		}
		$groups = array_map(fn (array $items): array => array_map(
			fn (array $item): array => isset($this->concealed[$item['index']]) ? ['index' => $item['index']] : $item, $items), $groups);
		$counts = ['total' => count($this->labels)] + array_map('count', $groups);
		$message = BatchMessages::summary($counts);
		if ($counts[self::APPLIED] < $counts['total']) {
			$message .= ' ' . BatchMessages::recovery();
		}
		return [self::KEY => $counts, 'message' => $message] + ($this->stopped === null ? [] : ['stopped' => $this->stopped]) + $facts + $groups;
	}

	/** @param string $status group @param int $index item @param array<string, mixed> $facts what is known about it */
	private function record(string $status, int $index, array $facts): void {
		if (!isset($this->labels[$index]) || isset(array_replace(...array_values($this->groups))[$index])) {
			throw new \LogicException('A batch item has exactly one outcome');
		}
		$this->groups[$status][$index] = $this->item($index) + $facts;
	}

	/** @param int $index item @return array{index:int, label:string} how the receipt names it */
	private function item(int $index): array {
		return ['index' => $index, 'label' => VisibleText::markControls($this->labels[$index])];
	}
}
