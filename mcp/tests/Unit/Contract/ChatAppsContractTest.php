<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ChatAppsNegotiation};
use OCA\Mcp\Mcp\Protocol\McpProtocol;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{DiscoveryHarness, DiscoveryScenario};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** MCP Apps on the same tool and resource routes as text-only clients. */
final class ChatAppsContractTest extends TestCase {
	private const CLIENT = [
		'extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => [ChatAppsNegotiation::MIME]]],
	];
	private const APP_TOOLS = [
		McpProtocol::TOOL => ChatAppResources::STATUS_URI,
		'calendar_check_availability' => ChatAppResources::AVAILABILITY_URI,
		'calendar_suggest_times' => ChatAppResources::AVAILABILITY_URI,
		'calendar_list_events' => ChatAppResources::AGENDA_URI,
		'deck_list_cards' => ChatAppResources::DECK_URI,
		'deck_list_stacks' => ChatAppResources::DECK_URI,
		'deck_read_card' => ChatAppResources::DECK_URI,
		'tasks_list_tasks' => ChatAppResources::TASKS_URI,
		'tasks_read_task' => ChatAppResources::TASKS_URI,
		'files_list' => ChatAppResources::FILES_URI,
		'files_search' => ChatAppResources::FILES_URI,
		'files_tree' => ChatAppResources::FILES_URI,
		'mail_list_messages' => ChatAppResources::MAIL_URI,
		'mail_search_messages' => ChatAppResources::MAIL_URI,
		'mail_read_message' => ChatAppResources::MAIL_URI,
		'mail_read_thread' => ChatAppResources::MAIL_URI,
		'talk_list_unread' => ChatAppResources::TALK_URI,
		'talk_read_unread' => ChatAppResources::TALK_URI,
		'routines_my_day' => ChatAppResources::MY_DAY_URI,
	];

	/** @return iterable<string, array{string, bool, bool}> wire version, client declaration and administrator switch */
	public static function clients(): iterable {
		foreach (McpProtocol::SUPPORTED_VERSIONS as $version) {
			foreach ([false, true] as $enabled) {
				foreach ([false, true] as $declared) {
					yield "$version/" . (int)$declared . '/' . (int)$enabled => [$version, $declared, $enabled];
				}
			}
		}
	}

	/** @param string $version wire version @param bool $declared client support @param bool $enabled install switch */
	#[DataProvider('clients')]
	public function testDiscoveryResourceAndFallback(string $version, bool $declared, bool $enabled): void {
		$harness = new DiscoveryHarness($this, DiscoveryScenario::attachmentImport(), $enabled);
		$modern = $version === McpProtocol::MODERN_VERSION;
		$params = $modern ? ['_meta' => [McpProtocol::META_VERSION => $version]
			+ ($declared ? [ChatAppsNegotiation::CLIENT_CAPABILITIES => self::CLIENT] : [])] : [];
		$negotiated = $enabled && (!$modern || $declared);
		if ($modern) {
			$discovery = $harness->request('server/discover', $params, $version);
			self::assertSame($enabled, isset($discovery['body']->result->capabilities->extensions->{ChatAppsNegotiation::EXTENSION}));
		} else {
			$init = $harness->request('initialize', ['protocolVersion' => $version,
				'clientInfo' => ['name' => 'host', 'version' => '1.0'], 'capabilities' => $declared ? self::CLIENT : new \stdClass()]);
			self::assertSame($enabled && $declared, isset($init['body']->result->capabilities->extensions->{ChatAppsNegotiation::EXTENSION}));
		}

		$list = $harness->request('tools/list', $params, $version)['body']->result->tools;
		$tools = array_column($list, null, 'name');
		self::assertSame($negotiated, isset($tools[McpProtocol::TOOL]->_meta->ui));
		self::assertSame($negotiated, isset($tools['files_edit']->_meta->ui));
		self::assertSame($negotiated, isset($tools['files_list']->_meta->ui));
		self::assertSame($negotiated, isset($tools['routines_my_day']->_meta->ui));
		self::assertNotEmpty($tools['files_import_attachment']->_meta->{'openai/fileParams'});
		if (!$negotiated) {
			foreach ($tools as $tool) {
				self::assertSame([], array_diff(array_keys((array)($tool->_meta ?? [])), ['openai/fileParams']), $tool->name);
			}
		}
		if ($negotiated) {
			foreach (self::APP_TOOLS as $name => $uri) {
				$meta = $tools[$name]->_meta;
				self::assertSame($uri, $meta->ui->resourceUri);
				self::assertSame($uri, $meta->{'openai/outputTemplate'});
			}
			$serverReads = array_diff(array_keys(self::APP_TOOLS), ['files_tree', 'tasks_read_task', 'routines_my_day']);
			$serverReads = [...$serverReads, 'files_read', 'files_image_view', 'deck_list_boards', 'talk_read_messages'];
			foreach ($list as $tool) {
				self::assertSame(in_array($tool->name, $serverReads, true) ? ['model', 'app'] : ['model'], $tool->_meta->ui->visibility, $tool->name);
				if (!isset(self::APP_TOOLS[$tool->name])) {
					// The plan view belongs to a write whose published schema carries the confirm argument; a write
					// that declared requiresConfirmation: false publishes none and gets no plan view.
					$properties = (array)($tool->inputSchema->properties ?? []);
					$uri = ($tool->annotations->readOnlyHint || !isset($properties['confirm'])) ? null : ChatAppResources::PLAN_URI;
					self::assertSame($uri, $tool->_meta->ui->resourceUri ?? null, $tool->name);
					self::assertSame($uri, $tool->_meta->{'openai/outputTemplate'} ?? null, $tool->name);
				}
			}
			self::assertFalse(isset($tools['files_read']->_meta->ui->resourceUri));
			self::assertFalse(isset($tools['files_image_view']->_meta->ui->resourceUri));
			self::assertFalse(isset($tools['talk_read_messages']->_meta->ui->resourceUri));
		}

		$resources = $harness->request('resources/list', $params, $version)['body']->result->resources;
		$listed = $modern && $negotiated;
		$views = [ChatAppResources::STATUS_URI, ChatAppResources::AVAILABILITY_URI, ChatAppResources::PLAN_URI,
			ChatAppResources::FILES_URI, ChatAppResources::DECK_URI, ChatAppResources::AGENDA_URI, ChatAppResources::TASKS_URI, ChatAppResources::MAIL_URI, ChatAppResources::TALK_URI, ChatAppResources::MY_DAY_URI];
		self::assertSame($listed ? ['mcp://guide', ...$views] : ['mcp://guide'], array_column($resources, 'uri'));
		if ($listed) {
			self::assertSame(ChatAppsNegotiation::MIME, $resources[1]->mimeType);
		}
		foreach ([ChatAppResources::DECK_URI => 'deck-columns', ChatAppResources::AGENDA_URI => 'agenda-days',
			ChatAppResources::TASKS_URI => 'tasks-rows', ChatAppResources::MAIL_URI => 'mail-content', ChatAppResources::TALK_URI => 'talk-conversations', ChatAppResources::MY_DAY_URI => 'myday-grid'] as $uri => $id) {
			$view = $harness->request('resources/read', $params + ['uri' => $uri], $version)['body'];
			if ($negotiated) {
				$content = $view->result->contents[0];
				self::assertSame($uri, $content->uri);
				self::assertSame(ChatAppsNegotiation::MIME, $content->mimeType);
				self::assertSame([], $content->_meta->ui->csp->connectDomains);
				self::assertStringContainsString("connect-src 'none'", $content->text);
				self::assertStringContainsString('id="' . $id . '"', $content->text);
			} else {
				self::assertSame($modern ? -32602 : -32002, $view->error->code);
			}
		}
		$read = $harness->request('resources/read', $params + ['uri' => ChatAppResources::STATUS_URI], $version)['body'];
		if ($negotiated) {
			self::assertFalse(isset($read->result->_meta->ui));
			$content = $read->result->contents[0];
			self::assertSame(ChatAppResources::STATUS_URI, $content->uri);
			self::assertSame(ChatAppsNegotiation::MIME, $content->mimeType);
			self::assertSame([], $content->_meta->ui->csp->connectDomains);
			self::assertSame([], $content->_meta->ui->csp->resourceDomains);
			self::assertSame([], $content->_meta->ui->csp->frameDomains);
			self::assertTrue($content->_meta->ui->prefersBorder);
			self::assertStringContainsString("connect-src 'none'", $content->text);
			self::assertSame(1, preg_match('~(<script type="application/json" id="mcp-branding">)(.*?)</script>~s', $content->text, $branding));
			self::assertSame(['name' => 'Nextcloud example', 'accent' => '#f7ed98', 'logo' => null], json_decode($branding[2], true));
			self::assertSame(file_get_contents(dirname(__DIR__, 3) . '/js/mcp-chat-status.html'),
				str_replace($branding[0], $branding[1] . '{}</script>', $content->text));
		} else {
			self::assertSame($modern ? -32602 : -32002, $read->error->code);
		}
		$plan = $harness->request('resources/read', $params + ['uri' => ChatAppResources::PLAN_URI], $version)['body'];
		if ($negotiated) {
			$content = $plan->result->contents[0];
			self::assertSame(ChatAppResources::PLAN_URI, $content->uri);
			self::assertSame(ChatAppsNegotiation::MIME, $content->mimeType);
			self::assertSame([], $content->_meta->ui->csp->connectDomains);
			self::assertSame([], $content->_meta->ui->csp->resourceDomains);
			self::assertStringContainsString("connect-src 'none'", $content->text);
			self::assertStringContainsString('Nextcloud example', $content->text);
		} else {
			self::assertSame($modern ? -32602 : -32002, $plan->error->code);
		}
		$files = $harness->request('resources/read', $params + ['uri' => ChatAppResources::FILES_URI], $version)['body'];
		if ($negotiated) {
			$content = $files->result->contents[0];
			self::assertSame(ChatAppResources::FILES_URI, $content->uri);
			self::assertSame(ChatAppsNegotiation::MIME, $content->mimeType);
			self::assertSame([], $content->_meta->ui->csp->connectDomains);
			self::assertStringContainsString('id="mcp-files-entries"', $content->text);
		} else {
			self::assertSame($modern ? -32602 : -32002, $files->error->code);
		}
		$unknown = $harness->request('resources/read', $params + ['uri' => 'ui://mcp/../cloud-status-v1.html'], $version)['body'];
		self::assertSame($modern ? -32602 : -32002, $unknown->error->code);
		$agenda = $harness->request('resources/read', $params + ['uri' => ChatAppResources::AVAILABILITY_URI], $version)['body'];
		if ($negotiated) {
			$contents = $agenda->result->contents[0];
			self::assertSame(ChatAppResources::AVAILABILITY_URI, $contents->uri);
			self::assertSame(ChatAppsNegotiation::MIME, $contents->mimeType);
			self::assertSame([], $contents->_meta->ui->csp->connectDomains);
			self::assertStringContainsString('<title>Calendar availability</title>', $contents->text);
		} else {
			self::assertSame($modern ? -32602 : -32002, $agenda->error->code);
		}

		$status = $harness->request('tools/call', $params + ['name' => McpProtocol::TOOL], $version)['body']->result;
		self::assertSame('MCP endpoint available', $status->content[0]->text);
		self::assertFalse(isset($status->_meta->ui));
		$guide = $harness->request('tools/call', $params + ['name' => 'mcp_guide'], $version)['body']->result->content[0]->text;
		self::assertSame($negotiated, str_contains($guide, 'clients that support MCP Apps'));
		self::assertSame($guide, $harness->request('resources/read', $params + ['uri' => 'mcp://guide'], $version)['body']->result->contents[0]->text);
		$mail = $harness->request('tools/call', $params + ['name' => 'mcp_guide', 'arguments' => ['module' => 'mail']], $version)['body']->result->content[0]->text;
		self::assertSame($negotiated, str_contains($mail, 'opens messages without marking them read'));
	}

	/** A modern declaration is evaluated on every request; invalid MIME types select text. */
	public function testModernCapabilityDoesNotCarryOver(): void {
		$harness = new DiscoveryHarness($this, DiscoveryScenario::allOn());
		$version = McpProtocol::MODERN_VERSION;
		$with = ['_meta' => [ChatAppsNegotiation::CLIENT_CAPABILITIES => self::CLIENT]];
		$unsupported = ['_meta' => [ChatAppsNegotiation::CLIENT_CAPABILITIES =>
			['extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => ['text/html']]]]]];
		self::assertTrue(isset($harness->request('tools/list', $with, $version)['body']->result->tools[0]->_meta->ui));
		self::assertFalse(isset($harness->request('tools/list', [], $version)['body']->result->tools[0]->_meta->ui));
		self::assertFalse(isset($harness->request('tools/list', $unsupported, $version)['body']->result->tools[0]->_meta->ui));
	}

	/** @return void Plan responses are chat messages and every published write remains model-only. */
	public function testPlanReplyGuidanceDoesNotExposeWritesToTheCard(): void {
		$harness = new DiscoveryHarness($this, DiscoveryScenario::allOn());
		$version = McpProtocol::MODERN_VERSION;
		$params = ['_meta' => [ChatAppsNegotiation::CLIENT_CAPABILITIES => self::CLIENT]];
		$tools = $harness->request('tools/list', $params, $version)['body']->result->tools;
		$writes = array_filter($tools, static fn (object $tool): bool => !$tool->annotations->readOnlyHint);
		self::assertNotEmpty($writes);
		foreach ($writes as $tool) {
			self::assertSame(['model'], $tool->_meta->ui->visibility, $tool->name);
		}
		foreach ([[], ['module' => 'files'], ['tool' => 'files_replace']] as $arguments) {
			$guide = $harness->request('tools/call', $params + ['name' => 'mcp_guide', 'arguments' => (object)$arguments], $version)['body']->result->content[0]->text;
			foreach (['latest plan you showed in this conversation', 'its action and target both match',
				'ask the user which proposal they mean', 'matching cancellation discards the plan without a write',
				'confirm: true and the original plan_state', 'show the new plan and get fresh approval'] as $rule) {
				self::assertStringContainsString($rule, $guide);
			}
		}
	}
}
