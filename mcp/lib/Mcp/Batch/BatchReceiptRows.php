<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Batch;

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanText};

/** The card rows of a batch receipt: why it stopped and every item that is not done, by name. */
final class BatchReceiptRows {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @param array<string, mixed> $data the decoded textual receipt of any write @return bool whether it is a batch with an item that is not done and verified */
	public static function incomplete(array $data): bool {
		$counts = $data[BatchReceipt::KEY] ?? null;
		return $counts instanceof \stdClass && ($counts->applied ?? null) !== ($counts->total ?? null);
	}

	/**
	 * @param array<string, mixed> $data the decoded textual receipt of any write
	 * @return \Generator<array<string, string>> rows, none for a receipt that is not {@see BatchReceipt::toArray()}
	 */
	public static function of(array $data): \Generator {
		if (!($data[BatchReceipt::KEY] ?? null) instanceof \stdClass) {
			return;
		}
		if (self::incomplete($data) && is_string($data['message'] ?? null)) {
			yield ['kind' => 'warning', 'label' => BatchMessages::incomplete(), 'text' => PlanText::inline($data['message'], PlanCard::MAX_CELL_BYTES)];
		}
		if (is_string($data['stopped'] ?? null)) {
			yield ['kind' => 'warning', 'label' => BatchMessages::stopped(), 'text' => PlanText::inline($data['stopped'], PlanCard::MAX_CELL_BYTES)];
		}
		foreach ([BatchReceipt::FAILED, BatchReceipt::UNCERTAIN, BatchReceipt::NOT_ATTEMPTED] as $status) {
			foreach ((array)($data[$status] ?? []) as $item) {
				if (!$item instanceof \stdClass || !is_int($item->index ?? null)) {
					continue;
				}
				$text = (string)($item->index + 1);
				if (is_string($item->label ?? null)) {
					$text .= ': ' . PlanText::inline($item->label, 300);
				}
				// The reason nothing else was tried is already the "Stopped" row.
				if ($status !== BatchReceipt::NOT_ATTEMPTED && is_string($item->reason ?? null)) {
					$text .= ' — ' . PlanText::inline($item->reason, 400);
				}
				yield ['kind' => 'warning', 'label' => BatchMessages::status($status), 'text' => $text];
			}
		}
	}
}
