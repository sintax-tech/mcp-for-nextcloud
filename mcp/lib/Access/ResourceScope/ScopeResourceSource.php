<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

/**
 * The native resources of one scope family that a target user can reach in Nextcloud (contracts B.4, B.6, F4),
 * independent of the user's MCP grants, saved scope and exclusions. Only collection names and paths, never content.
 * Paging, search, ordering and the translation of failures belong to the admin enumeration that calls it.
 *
 * A native failure is thrown as is, never answered as an empty or partial list.
 */
interface ScopeResourceSource {
	/**
	 * @param string $uid target user
	 * @param string $module scope module served by this source
	 * @param list<string> $ids canonical ids of the module's family
	 * @return list<string> the ids the user cannot reach natively, in the given order
	 * @throws \Throwable when the user's resources cannot be read
	 */
	public function inaccessible(string $uid, string $module, array $ids): array;

	/**
	 * Every candidate of the user, unpaged and unfiltered: the children of $parent for a hierarchical family, or
	 * every collection of a flat one.
	 *
	 * @param string $uid target user
	 * @param string $module scope module served by this source
	 * @param string|null $parent canonical id of the parent collection; null for the top level
	 * @return array{items:list<array{id:string, name:string, path:?string, excluded:bool}>, parent:?array{id:string, name:string, path:?string, excluded:bool}}
	 * @throws \InvalidArgumentException for a parent the user cannot reach, or any parent in a flat family
	 * @throws \Throwable when the user's resources cannot be read
	 */
	public function candidates(string $uid, string $module, ?string $parent): array;

	/**
	 * @param string $uid target user
	 * @param string $module scope module served by this source
	 * @param list<string> $ids canonical ids of a saved scope
	 * @return array<string, array{id:string, name:string, path:?string, excluded:bool}> the reachable ones, by id
	 * @throws \Throwable when the user's resources cannot be read
	 */
	public function named(string $uid, string $module, array $ids): array;
}
