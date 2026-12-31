<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Sharing;

/** Lists the native Forms ACL for its confirmed owner. */
final class ListFormSharesHandler {
	/** @param ShareFlow $flow Owner-authorized ACL reader. */
	public function __construct(private ShareFlow $flow) {}

	/** @return array<string,mixed> Native ACLs without public URLs. */
	public function handle(array $arguments, string $actor): array {
		return $this->flow->listing($arguments['form_id'], $actor);
	}
}
