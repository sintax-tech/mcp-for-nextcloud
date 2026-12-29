<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Mcp\Batch\BatchPlan;
use OCA\Mcp\Mcp\Confirmation\PlanState;

/**
 * The plan state of a list of messages. It binds the list and, for each message, which of the asked flags the plan showed
 * as changing and which as already so.
 *
 * A message that is gone since the plan has no state left to compare, and must fail alone instead of undoing the approval of the others.
 * So the value carries what was approved of each message in clear, one digit per position, followed by the signature of the
 * list with those digits: a missing message is taken at its approved digit, any other must still have it. The digits say
 * nothing the plan did not show, and cannot be edited without the instance secret. 34 hexadecimal digits of signature are 136 bits.
 */
final class MailFlagBatchState {
	/** Digit of a flag that changes, by name; a message's digit is their sum. */
	private const BITS = ['seen' => 1, 'flagged' => 2];

	/** @param PlanState $states the instance's plan states */
	public function __construct(private PlanState $states) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $list the ids, account, folder, generation and asked flags
	 * @param list<object|null> $messages OCA\Mail\Db\Message of each position, null for one that is gone
	 * @param MailFlagRequest $flags the asked state
	 * @param string $approved the state a confirmed call carries, empty for a plan
	 * @return string that same state while it still holds, or the one of a new plan
	 */
	public function of(string $userId, array $list, array $messages, MailFlagRequest $flags, string $approved = ''): string {
		$current = array_map(static fn (?object $message): ?string => $message === null ? null : self::digit($message, $flags), $messages);
		$digits = str_repeat('0', BatchPlan::MAX_ITEMS);
		foreach ($current as $index => $digit) {
			$digits[$index] = $digit ?? ($approved[$index] ?? '0');
		}
		return $digits . substr($this->states->of(MailFlagBatchRequest::TOOL, $userId, $list + ['changes' => $digits]), 0, 64 - BatchPlan::MAX_ITEMS);
	}

	/** @param object $message OCA\Mail\Db\Message @param MailFlagRequest $flags the asked state @return string which asked flags its cached state lacks */
	private static function digit(object $message, MailFlagRequest $flags): string {
		return (string)array_sum(array_intersect_key(self::BITS, $flags->changes(MailFlagPlan::cached($message))));
	}
}
