<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Static, data-free HTML served by the MCP resource registry. URIs never resolve to user-supplied paths. */
final class ChatAppResources {
	public const STATUS_URI = 'ui://mcp/cloud-status-v1.html';

	/** @var array<string, array{asset:string, name:string, title:string, description:string}> shipped views by URI */
	private const VIEWS = [
		self::STATUS_URI => [
			'asset' => 'mcp-chat-status.html',
			'name' => 'mcp_status_view',
			'title' => 'MCP connection status',
			'description' => 'Shows whether the MCP connection is available.',
		],
	];

	/** @return list<array{uri:string, name:string, title:string, description:string, mimeType:string}> resource descriptors */
	public function list(): array {
		$resources = [];
		foreach (self::VIEWS as $uri => $view) {
			['name' => $name, 'title' => $title, 'description' => $description] = $view;
			$resources[] = ['uri' => $uri, 'name' => $name, 'title' => $title, 'description' => $description, 'mimeType' => ChatAppsNegotiation::MIME];
		}
		return $resources;
	}

	/**
	 * @param string $uri registered view URI
	 * @return array{contents: list<array<string, mixed>>} HTML content with the sandbox policy on the content item
	 * @throws ToolFailure if the URI or its packaged view cannot be found
	 */
	public function read(string $uri): array {
		$asset = self::VIEWS[$uri]['asset'] ?? null;
		$text = $asset === null ? false : @file_get_contents(dirname(__DIR__, 3) . '/js/' . $asset);
		if ($text === false) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return ['contents' => [[
			'uri' => $uri,
			'mimeType' => ChatAppsNegotiation::MIME,
			'text' => $text,
			'_meta' => ['ui' => [
				'csp' => ['connectDomains' => [], 'resourceDomains' => [], 'frameDomains' => []],
				'prefersBorder' => true,
			]],
		]]];
	}
}
