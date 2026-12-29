<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Batch\BatchReceipt;
use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Reads the outcome of a write from the signals every module already puts in its result.
 *
 * It knows the vocabulary of the receipts, never a tool: a signal that nothing was changed wins over a reservation,
 * and a reservation wins over success. A value that belongs to the user's data (a task status, an absence label, an
 * HTTP code) is in none of the lists, so it never counts as a signal.
 */
final class WriteOutcomeReader {
	/** Flags that say, when true, that the call changed nothing. */
	private const NOTHING_WHEN_TRUE = ['requiresConfirmation', 'requiresSharedConfirmation', 'noop', 'noOp', 'alreadyCancelled'];

	/** Values of `status` or `outcome` that say the call changed nothing. */
	private const NOTHING_STATES = [
		'not_attempted', 'not_applied', 'not_sent', 'notSent', 'not_changed', 'nothing_to_do', 'notCreated', 'refused',
		'rejected', 'preserved', 'absent',
	];

	/** Fields holding a one-time link: the file only changes when the link is used, outside this call. */
	private const LINKS = ['uploadUrl', 'upload_url'];

	/**
	 * Values of `status` or `outcome` that leave the change partial or unconfirmed. After a `concurrent` creation the
	 * item this call made exists beside the one in use.
	 */
	private const INCOMPLETE_STATES = [
		'uncertain', 'partial', 'unconfirmed', 'unverified', 'different', 'stopped', 'copy_differs', 'source_not_removed',
		'stored_differs', 'sentNotCopied', 'concurrent',
	];

	/** Flags that leave a reservation when they are false. */
	private const INCOMPLETE_WHEN_FALSE = [
		'confirmed', 'verified', 'docx_verified', 'complete', 'saved', 'added', 'success', 'captionSent', 'colorApplied',
	];

	/** Lists of what a call could not do. */
	private const INCOMPLETE_WHEN_FILLED = ['failed', 'invitations_failed', 'missingLabels', 'missingAssignees'];

	/** States of a routine step that changed something. */
	private const DONE_STEPS = ['applied', 'partial', 'uncertain'];

	/** An HTTP code from here on is a server error: it never proves that nothing was written. */
	private const SERVER_ERROR = 500;

	/**
	 * @param array<string, mixed> $result MCP result of the write
	 * @return WriteOutcome what the call left behind
	 */
	public function result(array $result): WriteOutcome {
		$data = self::receipt($result);
		if ($data === null) {
			return ($result['isError'] ?? false) === true ? WriteOutcome::Nothing : WriteOutcome::Written;
		}
		return match (true) {
			self::changedNothing($data) => WriteOutcome::Nothing,
			self::leavesReservation($data) => WriteOutcome::Incomplete,
			($result['isError'] ?? false) === true => WriteOutcome::Nothing,
			default => WriteOutcome::Written,
		};
	}

	/**
	 * @param \Throwable $failure what ended a write that had already started
	 * @return WriteOutcome nothing for a refusal; incomplete for anything that does not prove it
	 */
	public function failure(\Throwable $failure): WriteOutcome {
		$refused = match (true) {
			$failure instanceof PartialWriteFailure => false,
			$failure instanceof ToolFailure => $failure->getCode() < self::SERVER_ERROR,
			$failure instanceof PolicyUnavailable => !$failure->uncertain,
			default => false,
		};
		return $refused ? WriteOutcome::Nothing : WriteOutcome::Incomplete;
	}

	/**
	 * @param array<string, mixed> $result MCP result
	 * @return array<string, mixed>|null the receipt it carries, or null when it carries only a sentence
	 */
	private static function receipt(array $result): ?array {
		$text = $result['content'][0]['text'] ?? null;
		$data = is_string($text) ? json_decode($text, true) : null;
		$structured = json_decode((string)json_encode($result['structuredContent'] ?? null, JSON_INVALID_UTF8_SUBSTITUTE), true);
		return is_array($data) || is_array($structured)
			? (is_array($data) ? $data : []) + (is_array($structured) ? $structured : [])
			: null;
	}

	/**
	 * @param array<string, mixed> $data receipt
	 * @return bool whether it says nothing was changed
	 */
	private static function changedNothing(array $data): bool {
		foreach (self::NOTHING_WHEN_TRUE as $flag) {
			if (($data[$flag] ?? false) === true) {
				return true;
			}
		}
		if (array_intersect(self::LINKS, array_keys($data)) !== []) {
			return true;
		}
		$partial = ($data['partial'] ?? false) === true;
		if (!$partial && in_array($data['changed'] ?? null, [false, []], true)) {
			return true;
		}
		if (self::states($data, self::NOTHING_STATES)) {
			// A message the server refused to send still waits in the Outbox.
			return !isset($data['outboxId']);
		}
		if (is_array($data[BatchReceipt::KEY] ?? null)) {
			return self::batchChangedNothing($data);
		}
		if (($data['status'] ?? null) === 'stopped' && is_array($data['steps'] ?? null)) {
			return array_intersect(array_column($data['steps'], 'status'), self::DONE_STEPS) === [];
		}
		// An undo refused by its conflicts put nothing back; one resumed may only have folders left to remove.
		return (!$partial && ($data['undone'] ?? null) === 0 && ($data['removed_dirs'] ?? []) === []) || ($data['splitReceipt']['status'] ?? null) === 'rejected';
	}

	/**
	 * A list whose items were all refused or never tried changed nothing, unless the folder for them was made. When the
	 * items may no longer be shown the receipt cannot tell about the folder either, so it proves nothing.
	 *
	 * @param array<string, mixed> $data receipt of a batch, see {@see BatchReceipt::toArray()}
	 * @return bool whether it says nothing was changed
	 */
	private static function batchChangedNothing(array $data): bool {
		$counts = $data[BatchReceipt::KEY];
		if (($counts[BatchReceipt::APPLIED] ?? null) !== 0 || ($counts[BatchReceipt::UNCERTAIN] ?? null) !== 0
			|| in_array($data['attachment_folder'] ?? null, ['created', 'uncertain'], true)) {
			return false;
		}
		$items = [...($data[BatchReceipt::FAILED] ?? []), ...($data[BatchReceipt::NOT_ATTEMPTED] ?? [])];
		return count(array_column($items, 'label')) === count($items);
	}

	/**
	 * @param array<string, mixed> $data receipt that does not say nothing was changed
	 * @return bool whether part of the change is missing or unconfirmed
	 */
	private static function leavesReservation(array $data): bool {
		if (($data['partial'] ?? false) === true || ($data['confirmed'] ?? null) === 'probable'
			|| ($data['colorApplied'] ?? null) === 'unconfirmed' || isset($data['outboxId'])
			|| ($data['permissions_adjusted'] ?? false) === true
			|| self::states($data, self::INCOMPLETE_STATES)) {
			return true;
		}
		if (is_array($data[BatchReceipt::KEY] ?? null) && ($data[BatchReceipt::KEY][BatchReceipt::APPLIED] ?? null) !== ($data[BatchReceipt::KEY]['total'] ?? null)) {
			return true;
		}
		foreach (self::INCOMPLETE_WHEN_FALSE as $flag) {
			if (($data[$flag] ?? null) === false) {
				return true;
			}
		}
		foreach (self::INCOMPLETE_WHEN_FILLED as $list) {
			if (($data[$list] ?? []) !== []) {
				return true;
			}
		}
		// An undo that stopped halfway lists what did not go back.
		if (($data['conflicts'] ?? []) !== []) {
			return true;
		}
		foreach ($data as $key => $nested) {
			if (is_array($nested) && preg_match('/(Receipt|Result)$/D', (string)$key) === 1
				&& (self::states($nested, self::INCOMPLETE_STATES) || in_array($nested['state'] ?? null, self::INCOMPLETE_STATES, true))) {
				return true;
			}
		}
		return ($data['assignees']['failed'] ?? []) !== [];
	}

	/**
	 * @param array<string, mixed> $data receipt or nested receipt
	 * @param list<string> $states values looked for
	 * @return bool whether its status or outcome is one of them
	 */
	private static function states(array $data, array $states): bool {
		return in_array($data['status'] ?? null, $states, true) || in_array($data['outcome'] ?? null, $states, true);
	}
}
