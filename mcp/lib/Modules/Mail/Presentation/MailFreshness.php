<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;

/** Evidence of freshness, keeping the native folder-tree clock distinct from the MCP message refresh clock. */
final class MailFreshness {
	/** @param object $account Native owned account. @param int $now Observation time. @return array<string,mixed> Folder tree freshness. */
	public static function tree(object $account, int $now): array {
		$timestamp = (int)$account->getMailAccount()->getLastMailboxSync();
		return ['folder_tree_sync_age_seconds' => $timestamp > 0 ? max(0, $now - $timestamp) : null, 'folder_tree_sync_source' => 'mail_account'];
	}

	/** @param int $accountId Scoped account. @param array<string,mixed> $state Refresh state. @return array<string,mixed> Last tree sync initiated by MCP, when known. */
	public static function mcpTree(int $accountId, array $state): array {
		$time = $state[$accountId . ':folders']['success'] ?? null;
		return $time === null ? [] : ['mcp_folder_tree_sync_at' => gmdate(DATE_ATOM, $time), 'mcp_folder_tree_sync_source' => 'mcp'];
	}

	/** @param object|null $mailbox Scoped native folder. @param array<string,mixed> $state MCP refresh state. @param int $now Observation time. @return array<string,mixed> Message cache freshness evidence. */
	public static function messages(?object $mailbox, array $state, int $now): array {
		$key = $mailbox === null ? '' : $mailbox->getAccountId() . ':' . $mailbox->getId();
		$entry = $state[$key] ?? [];
		$generation = $mailbox === null || !isset($entry['success']) ? null : MailCacheGeneration::of($mailbox);
		if ($generation === null || $generation !== ($entry['generation'] ?? null)) {
			return ['message_sync_age_seconds' => null, 'message_sync_reason' => 'no_native_timestamp_or_verified_mcp_sync'];
		}
		return ['message_sync_age_seconds' => max(0, $now - $entry['success']), 'message_sync_source' => 'mcp', 'message_sync_at' => gmdate(DATE_ATOM, $entry['success'])];
	}
}
