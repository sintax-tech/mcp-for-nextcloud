<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

/** MCP Apps capability encoding for both eras of the MCP transport. */
final class ChatAppsNegotiation {
	public const EXTENSION = 'io.modelcontextprotocol/ui';
	public const CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';
	public const MIME = 'text/html;profile=mcp-app';

	/** @param ChatAppsSetting $setting whether screen resources can be served */
	public function __construct(private ChatAppsSetting $setting) {}

	/**
	 * @param mixed $capabilities capability object received from the host
	 * @return bool whether the client explicitly supports this view format
	 */
	public static function accepts(mixed $capabilities): bool {
		$extensions = is_array($capabilities) ? ($capabilities['extensions'] ?? null) : null;
		$ui = is_array($extensions) ? ($extensions[self::EXTENSION] ?? null) : null;
		$mimeTypes = is_array($ui) ? ($ui['mimeTypes'] ?? null) : null;
		return is_array($mimeTypes) && array_is_list($mimeTypes) && in_array(self::MIME, $mimeTypes, true);
	}

	/**
	 * @param array<string, mixed> $params JSON-RPC params
	 * @return bool whether to present MCP Apps on this modern request
	 */
	public function modern(array $params): bool {
		return self::accepts($params['_meta'][self::CLIENT_CAPABILITIES] ?? null) && $this->setting->enabled();
	}

	/**
	 * Legacy HTTP has no session. Hosts that understand Apps consume the metadata; other hosts ignore it.
	 *
	 * @return bool whether legacy requests can receive the optional presentation metadata
	 */
	public function legacy(): bool {
		return $this->setting->enabled();
	}

	/** @return array<string, mixed> server capability map to merge into initialize or server/discover */
	public function announcement(): array {
		return $this->setting->enabled() ? ['extensions' => [self::EXTENSION => new \stdClass()]] : [];
	}
}
