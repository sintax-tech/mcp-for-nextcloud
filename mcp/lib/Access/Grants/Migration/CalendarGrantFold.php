<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/**
 * The 1.6.0 fold of the Calendar grants (#74), as the user decided on 09/12/2026:
 *
 * - subscriptions into read: read governs, including the default, and the review lists which policies gain access to
 *   subscribed calendars. An individual Deny of subscriptions becomes an individual Deny of read and is listed for
 *   review. Subscribed calendars stay read-only, untrusted and inside the resource scope.
 * - occurrence.edit and series.split into edit, occurrence.delete into delete, recurrence removed: the base operation
 *   governs in the absence of an explicit Deny. An explicit Deny of a folded source remains a Deny of its result, so
 *   an explicit Deny of recurrence applies to create, edit and delete. The review notice reports gains and losses. The safeguards stay in the tools: the plan
 *   says when a change reaches the whole series, splits it or cancels one occurrence, and every write needs confirm.
 */
final class CalendarGrantFold {
	/** Fold id, recorded once applied. */
	public const ID = '1.6.0-calendar';
	/** Base operations that now cover series and preserve an explicit Deny of recurrence. */
	public const RECURRENCE_INTO = ['create', 'edit', 'delete'];
	/** Defaults of the 1.5.0 operations: read allowed, every other one denied. */
	public const OLD_DEFAULTS = ['read' => true, 'subscriptions' => false, 'create' => false, 'recurrence' => false, 'edit' => false,
		'occurrence.edit' => false, 'series.split' => false, 'delete' => false, 'occurrence.delete' => false];
	/** Review note keys, worded in templates/admin/review/grant_fold.php. */
	public const NOTE_READ = 'calendar.read.subscriptions';
	public const NOTE_CREATE = 'calendar.create.series';
	public const NOTE_EDIT = 'calendar.edit.series';
	public const NOTE_DELETE = 'calendar.delete.occurrences';

	/** Prevents instantiation of the fold definition. */
	private function __construct() {
	}

	/** @return GrantFold the fold of the Calendar grants */
	public static function fold(): GrantFold {
		$recurrence = static fn (string $operation): array => in_array($operation, self::RECURRENCE_INTO, true) ? ['recurrence'] : [];
		return new GrantFold(self::ID, 'calendar', [
			new FoldRule('read', ['read', 'subscriptions'], FoldRule::BASE, 'read', self::NOTE_READ),
			new FoldRule('create', ['create', ...$recurrence('create')], FoldRule::BASE, 'create', self::NOTE_CREATE),
			new FoldRule('edit', ['edit', 'occurrence.edit', 'series.split', ...$recurrence('edit')], FoldRule::BASE, 'edit', self::NOTE_EDIT),
			new FoldRule('delete', ['delete', 'occurrence.delete', ...$recurrence('delete')], FoldRule::BASE, 'delete', self::NOTE_DELETE),
		], self::OLD_DEFAULTS, ['recurrence']);
	}
}
