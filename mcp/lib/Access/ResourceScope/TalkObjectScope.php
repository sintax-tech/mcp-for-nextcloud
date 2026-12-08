<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Access\ResourceScope;

/** Admission of raw Talk notification objects before projecting even opaque metadata or dismissing them. */
interface TalkObjectScope {
	/**
	 * @param string $actor authenticated inbox owner
	 * @param string $type exact native producer object type, before notification formatting
	 * @param string $id exact native object identity, never a formatted link or subject
	 * @return bool whether this operation may expose or act on the notification
	 * @throws \OCA\Mcp\Access\Policy\PolicyUnavailable when the source policy or native boundary is unavailable
	 */
	public function allows(string $actor, string $type, string $id): bool;
}
