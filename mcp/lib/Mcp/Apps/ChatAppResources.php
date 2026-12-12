<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** Packaged HTML with public instance branding. Request URIs never resolve to user-supplied paths. */
final class ChatAppResources {
	public const PLAN_URI = 'ui://mcp/write-plan-v1.html';
	public const STATUS_URI = 'ui://mcp/cloud-status-v1.html';
	public const AVAILABILITY_URI = 'ui://mcp/calendar-availability-v1.html';
	public const FILES_URI = 'ui://mcp/cloud-files-v1.html';
	public const DECK_URI = 'ui://mcp/deck-board-v1.html';
	public const AGENDA_URI = 'ui://mcp/calendar-agenda-v1.html';
	public const TASKS_URI = 'ui://mcp/tasks-v1.html';
	public const MAIL_URI = 'ui://mcp/mail-v1.html';
	public const TALK_URI = 'ui://mcp/talk-unread-v1.html';
	public const MY_DAY_URI = 'ui://mcp/routines-my-day-v1.html';

	/** Branding is a JSON data block so the iframe needs no network access. */
	private const BRANDING_TAG = '<script type="application/json" id="mcp-branding">';

	/** @param InstanceBranding $branding global, administrator-defined Nextcloud appearance */
	public function __construct(private InstanceBranding $branding) {}

	/** @var array<string, array{asset:string, name:string, title:string, description:string}> shipped views by URI */
	private const VIEWS = [
		self::STATUS_URI => [
			'asset' => 'mcp-chat-status.html',
			'name' => 'mcp_status_view',
			'title' => 'MCP connection status',
			'description' => 'Shows whether the MCP connection is available.',
		],
		self::AVAILABILITY_URI => [
			'asset' => 'mcp-chat-availability.html',
			'name' => 'calendar_availability_view',
			'title' => 'Calendar availability',
			'description' => 'Shows checked time slots and lets the user share a choice with the conversation.',
		],
		self::PLAN_URI => [
			'asset' => 'mcp-chat-plan.html',
			'name' => 'mcp_write_plan_view',
			'title' => 'Write plan and receipt',
			'description' => 'Review the proposed change or its execution receipt.',
		],
		self::FILES_URI => [
			'asset' => 'mcp-chat-files.html',
			'name' => 'mcp_files_view',
			'title' => 'Nextcloud Files',
			'description' => 'Browse and preview files that the connected user can read.',
		],
		self::DECK_URI => [
			'asset' => 'mcp-chat-deck.html',
			'name' => 'mcp_deck_view',
			'title' => 'Nextcloud Deck',
			'description' => 'Browse readable Deck boards and select a card for the conversation.',
		],
		self::AGENDA_URI => [
			'asset' => 'mcp-chat-agenda.html',
			'name' => 'calendar_agenda_view',
			'title' => 'Nextcloud Agenda',
			'description' => 'Browse readable calendar events by day and select an event for the conversation.',
		],
		self::TASKS_URI => [
			'asset' => 'mcp-chat-tasks.html',
			'name' => 'mcp_tasks_view',
			'title' => 'Nextcloud Tasks',
			'description' => 'Browse and select tasks from an admitted task list.',
		],
		self::MAIL_URI => [
			'asset' => 'mcp-chat-mail.html',
			'name' => 'mail_view',
			'title' => 'Nextcloud Mail',
			'description' => 'Browse readable mail and ask the chat to help with a message or attachment.',
		],
		self::TALK_URI => [
			'asset' => 'mcp-chat-talk.html',
			'name' => 'talk_unread_view',
			'title' => 'Nextcloud Talk',
			'description' => 'Review readable unread Talk conversations and recent messages.',
		],
		self::MY_DAY_URI => [
			'asset' => 'mcp-chat-my-day.html',
			'name' => 'routines_my_day_view',
			'title' => 'My day',
			'description' => 'Read-only daily summary across Calendar, Tasks, Mail and Talk.',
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
		$branding = json_encode($this->branding->current(), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
		$text = str_replace(self::BRANDING_TAG . '{}</script>', self::BRANDING_TAG . $branding . '</script>', $text);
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
