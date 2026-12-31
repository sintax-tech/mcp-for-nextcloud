<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Compat;

/**
 * Only approved opt-in operations may extend the released upgrade snapshot; every addition is checked, then removed.
 *
 * The integrated 1.6.0 surface is explicit:
 * - FH-63: files_hash uses files.read; no new grant cell.
 * - TA-68: tasks_create_task/tasks_edit_task gain alarms, under tasks.create/tasks.edit; no new grant cell.
 * - NS-57: notifications_send adds notifications.send, denied in every old policy.
 * - DC-64: deck_clone_card uses deck.create, plus the existing labels/edit operations when copying labels/color.
 *   Card color is preserved by the clone's native second write, not a new public argument or grant.
 * - MT-52: mail_list_tags and tag search use mail.read; mail_set_tags adds the denied mail.tags operation
 *   together with mail.read, without creating tags.
 * - EG-66: calendar_create_event/calendar_update_event gain external_guests with calendar.external_guests,
 *   denied in every old policy, in addition to calendar.create/calendar.edit.
 * - PM-73: Files operations are reordered for the admin matrix, with no new grant cell.
 * - PM-74: Calendar absorbs subscription and recurrence operations into the base grants.
 *
 * - UP-65b/UP-65e: files_import_attachment and files_replace_with_attachment add the denied files.import_url, needed
 *   together with files.create or files.edit; no access level grants it.
 *
 * DK-47 adds the two opt-in Deck comment operations in 1.7.0.
 * DK-47b adds the opt-in Deck board sharing operation in 1.8.0.
 * NW-62 adds the read-only opt-in news.read operation in 1.7.0.
 * ReleaseSixCatalogTest, DeckCommentsCatalogTest, and NewsCatalogTest check the tool definitions. The legacy
 * operation matrix must not invent cells for tools or optional arguments that reuse existing operations, nor accept
 * any unreviewed grant or reordering.
 */
final class RoutineCatalogAdditions {
	/** @var array<string,list<string>> Exact denied additions from 1.4.0 through 1.8.0, in matrix order. */
	public const PAIRS = [
		'files' => ['tags', 'comments', 'move_across', 'favorites', 'office_edit', 'import_url'],
		'deck' => ['labels', 'comments.read', 'comments.write', 'share', 'boards'],
		'calendar' => ['availability', 'external_guests'],
		'mail' => ['tags'], 'talk' => ['file.initialize'],
		'activity' => ['read'], 'notifications' => ['read', 'dismiss', 'send'],
		'availability' => ['read', 'absence'], 'status' => ['read', 'edit'],
		'news' => ['read'],
		'routines' => ['prepare', 'meeting', 'mailtask'],
	];
	/** @var list<string> Modules that 1.4.0/1.5.0/1.7.0 introduces; every other module of PAIRS keeps its released operations. */
	private const NEW_MODULES = ['activity', 'notifications', 'availability', 'status', 'news', 'routines'];
	/** @var list<string> The Files matrix order approved in PM-73. */
	private const FILES_ORDER = ['read', 'edit', 'create', 'move', 'move_across', 'restore', 'delete', 'share', 'link', 'tags', 'comments', 'favorites', 'office_edit', 'import_url'];

	/**
	 * @param array<string,list<string>> $catalog Exact approved catalog through 1.3.0.
	 * @return array<string,list<string>> Catalog with the ordered additions from 1.4.0 through 1.8.0.
	 */
	public static function catalog(array $catalog): array {
		foreach (self::PAIRS as $module => $operations) {
			$catalog[$module] = [...($catalog[$module] ?? []), ...$operations];
		}
		$files = $catalog['files'];
		$catalog['files'] = [...array_intersect(self::FILES_ORDER, $files), ...array_diff($files, self::FILES_ORDER)];
		return $catalog;
	}

	/**
	 * @param array<string,list<string>> $baseline Catalog read from the actual released baseline.
	 * @return bool Whether it improperly includes a candidate-only operation.
	 */
	public static function overlaps(array $baseline): bool {
		foreach (self::PAIRS as $module => $operations) {
			if (array_intersect($baseline[$module] ?? [], $operations) !== []) return true;
		}
		return false;
	}

	/**
	 * @param array<string,array<string,bool>> $grants Actual complete candidate answer for one snapshot user.
	 * @return array<string,array<string,bool>> Previous-version observations, without changing any legacy value.
	 * @throws \UnexpectedValueException If any new pair is absent, granted, or a new module has extra operations.
	 */
	public static function previous(array $grants): array {
		foreach (self::PAIRS as $module => $operations) {
			foreach ($operations as $operation) {
				if (($grants[$module][$operation] ?? null) !== false) {
					throw new \UnexpectedValueException("Unexpected $module.$operation default in the legacy matrix");
				}
				unset($grants[$module][$operation]);
			}
			if (in_array($module, self::NEW_MODULES, true)) {
				if ($grants[$module] !== []) throw new \UnexpectedValueException("Unexpected $module operations in the legacy matrix");
				unset($grants[$module]);
			} elseif ($grants[$module] === []) {
				// A fixture without this released module: only the reviewed opt-in operation was there, so nothing legacy is dropped.
				unset($grants[$module]);
			}
		}
		return $grants;
	}
}
