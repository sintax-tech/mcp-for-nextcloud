<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/** Includes the policy ID in the ordinary receipt, with or without a chat card. */
final class WaivedWriteReceipt {
	/** @param array<string,mixed> $result tool result @param string $id policy ID @return array<string,mixed> receipt */
	public static function add(array $result, string $id): array {
		$text = $result['content'][0]['text'] ?? null;
		$data = is_string($text) ? json_decode($text) : null;
		if (($result['isError'] ?? false) || !$data instanceof \stdClass
			|| ($data->requiresConfirmation ?? false) || ($data->requiresSharedConfirmation ?? false)) {
			return $result;
		}
		$result['content'][0]['text'] = ToolResult::encode((array)$data + ['confirmationWaivedBy' => $id]);
		if (isset($result['structuredContent'])) {
			$result['structuredContent'] = (array)$result['structuredContent'] + ['confirmationWaivedBy' => $id];
		}
		return $result;
	}
}
