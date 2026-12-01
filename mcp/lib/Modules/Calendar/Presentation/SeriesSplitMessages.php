<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\L10n\Translator;

/** Source texts of splitting a series, translated in pt_BR, es and de. */
final class SeriesSplitMessages {
	/** Static source texts only. */
	private function __construct() {}

	/** @return string The first occurrence would leave an empty old series; the whole series is edited instead. */
	public static function firstOccurrence(): string {
		return Translator::t('splitFrom is the first occurrence of the series. To change the whole series, call calendar_update_event without splitFrom.');
	}

	/** @return string The identity is absent, excluded or beyond the end of the series. */
	public static function notOccurrence(): string {
		return Translator::t('splitFrom is not an occurrence of this series. Use the original start of an existing, not excluded occurrence after the first one.');
	}

	/** @return string An extra date outside the rule cannot start a new series that keeps the rule's phase. */
	public static function outOfPhase(): string {
		return Translator::t('splitFrom is an extra date outside the repetition rule. Split at an occurrence of the rule instead.');
	}

	/** @return string The occurrences before the cut cannot be stored as a series of their own without changing an identity or a duration. */
	public static function earlierUnrepresentable(): string {
		return Translator::t('The occurrences before splitFrom cannot be kept as a series of their own without changing when they happen or how long they last. Change this series in the Calendar app instead.');
	}

	/** @return string The running server would leave an occurrence of one side outside the range its searches use. */
	public static function unindexable(): string {
		return Translator::t('Nextcloud would not find every occurrence of one of the two series when it searches a period of time, so the split is refused. Change this series in the Calendar app instead.');
	}

	/** @return string The split selector belongs to its own branch of the update tool. */
	public static function exclusive(): string {
		return Translator::t('splitFrom cannot be combined with recurrenceId or participationStatus.');
	}

	/** @param int $count Future exceptions that would lose their exact occurrence. @return string Refusal before any write, with the way out. */
	public static function affected(int $count): string {
		return Translator::n(
			'This change would leave %n future exception of the series without its exact occurrence. Adjust it first, or split without changing the repetition pattern.',
			'This change would leave %n future exceptions of the series without their exact occurrences. Adjust them first, or split without changing the repetition pattern.',
			$count);
	}

	/** @return string The confirmed split has no effect yet; nothing is written. */
	public static function effectPending(): string {
		return Translator::t('Splitting a series cannot be confirmed yet. Nothing was written.');
	}

	/** @return string Both lists are a forecast; the call asks to schedule them and email invitations are on. */
	public static function forecastNote(): string {
		return Translator::t('These invitation messages are a forecast computed by the Nextcloud scheduling broker; nothing has been sent. After approval, Nextcloud may schedule them, by email and in the calendars of guests on this server.');
	}

	/** @return string Both lists are a forecast the call does not schedule. */
	public static function forecastSuppressed(): string {
		return Translator::t('These invitation messages are a forecast computed by the Nextcloud scheduling broker; nothing has been sent. Without send_invitations, this split schedules none of them.');
	}

	/** @return string Both lists are a forecast; email invitations are off, so only guests on this server may get them. */
	public static function forecastLocal(): string {
		return Translator::t('These invitation messages are a forecast computed by the Nextcloud scheduling broker; nothing has been sent. Email invitations are off on this server, so after approval only guests on this server may receive them in their calendars.');
	}

	/** @return string The confirmed effect writes twice, in a fixed order, without a transaction. */
	public static function twoWrites(): string {
		return Translator::t('The confirmed split creates the new series first and changes the old series only after the new one is read back. The two writes are not one transaction and are never retried or rolled back.');
	}
}
