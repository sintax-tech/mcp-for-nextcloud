<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Tables\Integration\NodeShareAccess;

/** Lists the caller-visible direct access to an admitted table or view. */
final class ListSharesHandler {
	/** @param NodeShareAccess $shares Scoped native sharing directory. */
	public function __construct(private NodeShareAccess $shares) {}

	/** @param array<string,mixed> $args Validated node selectors. @param string $uid Authenticated actor. @return array<string,mixed> MCP result. */
	public function handle(array $args, string $uid): array {
		return ToolResult::json($this->shares->list($args['node_type'], $args['node_id'], $uid));
	}
}
