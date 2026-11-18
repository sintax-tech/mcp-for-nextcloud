<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tagging;

/**
 * The user-visible tags of an item before and after a files_set_tag change, as the plan shows them.
 *
 * The native relation and catalog answer an administrator with invisible tags too (canUserSeeTag), so this keeps only
 * the tags whose native user_visible flag is on, as files_list_visible_tags does: an invisible tag never appears in
 * either list, by name or ID, and leaves no gap that could be counted. The MCP exclusion tags were already removed by
 * {@see FileTagList}.
 */
final class VisibleAssignments {
	/** Static projection only. */
	private function __construct() {
	}

	/**
	 * @param list<array{id:string,name:string,user_visible:bool,user_assignable:bool,can_assign:bool}> $current tags of the item, exclusion tags removed
	 * @param list<array{id:string,name:string,user_visible:bool,user_assignable:bool,can_assign:bool}> $catalog tags the actor may see, exclusion tags removed
	 * @param array{id:string,name:string} $tag the tag the call names
	 * @param bool $assigned whether the call assigns it
	 * @return array{0:list<array{id:string,name:string}>,1:list<array{id:string,name:string}>} the user-visible tags now and after the change
	 */
	public static function of(array $current, array $catalog, array $tag, bool $assigned): array {
		$before = self::visible($current);
		$others = array_values(array_filter($before, static fn (array $one): bool => $one['id'] !== $tag['id']));
		$shown = in_array($tag['id'], array_column(self::visible($catalog), 'id'), true);
		$after = match (true) {
			!$assigned || !$shown => $others,
			count($others) !== count($before) => $before,
			default => [...$before, ['id' => $tag['id'], 'name' => $tag['name']]],
		};
		return [$before, $after];
	}

	/**
	 * @param list<array{id:string,name:string,user_visible:bool,user_assignable:bool,can_assign:bool}> $tags native tag rows
	 * @return list<array{id:string,name:string}> the user-visible ones, as ID and name, in the same order
	 */
	private static function visible(array $tags): array {
		$visible = array_filter($tags, static fn (array $one): bool => $one['user_visible'] === true);
		return array_values(array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name']], $visible));
	}
}
