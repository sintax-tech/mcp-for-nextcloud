<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

/** Metadata of native collections reachable by the administrator, without MCP grants, scopes or content reads. */
interface CollectionMetadataSource {
	/**
	 * @param string $actor Administrator whose native collection ACL is evaluated.
	 * @return list<array{kind:string,resourceId:string,name:string}> Collection identities and display names only.
	 * @throws \Throwable On native discovery failure; never return a partial or permissive fallback.
	 */
	public function collections(string $actor): array;
}
