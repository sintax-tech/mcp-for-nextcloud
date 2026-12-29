<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Batch;

use OCA\Mcp\L10n\Translator;

/** The wording every batch shares: its warning, its refusals and its receipt. */
final class BatchMessages {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/** @return string plan notice: what was already written stays when a later item fails */
	public static function notAtomic(): string {
		return Translator::t('This is not all or nothing: if an item fails, the ones already done stay.');
	}

	/**
	 * @param string $argument name of the list argument
	 * @param int $index zero-based position in that list
	 * @param string $reason client-safe reason
	 * @return string the refusal of a whole batch because of one item
	 */
	public static function refused(string $argument, int $index, string $reason): string {
		return Translator::t('Item %1$d (%2$s): %3$s', [$index + 1, self::path($argument, $index), $reason]) . ' '
			. Translator::t('Nothing was changed.');
	}

	/** @param string $argument list argument @param int $index zero-based position @return string the argument path of one item */
	public static function path(string $argument, int $index): string {
		return $argument . '[' . $index . ']';
	}

	/** @param int $index zero-based position of the earlier item @return string an item repeats an earlier one */
	public static function repeated(int $index): string {
		return Translator::t('It repeats item %d of the list.', [$index + 1]);
	}

	/** @param array{total:int, applied:int, failed:int, uncertain:int, not_attempted:int} $counts @return string the outcome in one sentence */
	public static function summary(array $counts): string {
		$parts = [Translator::t('%1$d of %2$d done and verified', [$counts['applied'], $counts['total']])];
		if ($counts['failed'] > 0) {
			$parts[] = Translator::t('%d failed', [$counts['failed']]);
		}
		if ($counts['uncertain'] > 0) {
			$parts[] = Translator::t('%d uncertain', [$counts['uncertain']]);
		}
		if ($counts['not_attempted'] > 0) {
			$parts[] = Translator::t('%d not attempted', [$counts['not_attempted']]);
		}
		return implode(', ', $parts) . '.';
	}

	/** @return string how to go on after an incomplete batch */
	public static function recovery(): string {
		return Translator::t('Do not repeat the whole list. Check uncertain items first, then plan again with only the items still missing.');
	}

	/** @return string the batch stopped because its time was over */
	public static function timeUp(): string {
		return Translator::t('The time for this call ran out.');
	}

	/** @return string refusal when the time was over before the first item started */
	public static function nothingInTime(): string {
		return self::timeUp() . ' ' . Translator::t('Nothing was changed.');
	}

	/** @param string $status one of the statuses of {@see BatchReceipt} @return string its label on the card */
	public static function status(string $status): string {
		return match ($status) {
			BatchReceipt::FAILED => Translator::t('Failed'),
			BatchReceipt::UNCERTAIN => Translator::t('Uncertain'),
			BatchReceipt::NOT_ATTEMPTED => Translator::t('Not attempted'),
			default => Translator::t('Done'),
		};
	}

	/** @return string label of the outcome of a batch with something not done */
	public static function incomplete(): string {
		return Translator::t('Incomplete');
	}

	/** @return string label of the reason a batch stopped */
	public static function stopped(): string {
		return Translator::t('Stopped');
	}
}
