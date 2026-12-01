<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

/** Native collection metadata admission, independent of content visibility and existing deny rules. */
interface CollectionResources {
	/**
	 * @param string $actor Administrator UID whose native ACL must admit this collection.
	 * @param CollectionIdentity $identity Exact typed native collection being excluded.
	 * @return void No content is fetched; nonexistent or inaccessible collections are refused.
	 * @throws CollectionUnavailable When the collection is absent or inaccessible.
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable When native metadata cannot be read.
	 */
	public function assertSelectable(string $actor, CollectionIdentity $identity): void;
}
