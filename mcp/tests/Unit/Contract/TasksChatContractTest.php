<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\{ChatAppsNegotiation, ChatAppsSetting};
use OCA\Mcp\Mcp\Prompts\PromptCatalog;
use OCA\Mcp\Mcp\Protocol\{McpProtocol, ServerIdentity};
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\Tools\Tasks\Handler\TaskListingCase;
use OCP\App\IAppManager;
use OCP\{IAppConfig, IURLGenerator, IUser, IUserManager};
use Psr\Log\NullLogger;

/** Verifies both task reads through the MCP wire and their existing scope and classification decisions. */
final class TasksChatContractTest extends TaskListingCase {
	/** @return void List pages preserve all text fields and project precisely the admitted task IDs. */
	public function testListingUsesOnlyTheAdmittedPage(): void {
		$this->owner = 'principals/users/bob';
		$tags = "CATEGORIES:Work\r\nRELATED-TO;RELTYPE=PARENT:parent\r\n";
		$this->tasks = [
			'private' => $this->task('private', 'Hidden private', $tags . "CLASS:PRIVATE\r\n"),
			'confidential' => $this->task('confidential', 'Hidden confidential', $tags . "CLASS:CONFIDENTIAL\r\n"),
			'outside' => $this->task('outside', 'Different category'),
			'first' => $this->task('first', 'First task', $tags . "DUE;VALUE=DATE:20260930\r\nPRIORITY:1\r\n"),
			'next' => $this->task('next', 'Second task', $tags),
		];
		$args = ['calendar' => self::PATH, 'category' => 'Work', 'parent' => 'parent', 'limit' => 1];
		$result = $this->assertBasePreserved('tasks_list_tasks', $args);
		self::assertSame('list', $result['mode']);
		self::assertSame(['path' => self::PATH, 'name' => 'Tasks'], $result['list']);
		self::assertSame('America/Sao_Paulo', $result['timeZone']);
		self::assertSame('2026-10-01', $result['today']);
		self::assertSame(['first'], array_column($result['items'], 'uid'));
		self::assertSame('2026-09-30', $result['items'][0]['due']);
		self::assertSame(1, $result['items'][0]['priority']);
		self::assertSame(['limit' => 1, 'offset' => 0, 'hasMore' => true, 'nextOffset' => 1], $result['page']);
		self::assertSame(['includeCompleted' => false, 'category' => 'Work', 'parent' => 'parent'], $result['filters']);
		$result = $this->assertBasePreserved('tasks_list_tasks', $args + ['offset' => 1]);
		self::assertSame(['next'], array_column($result['items'], 'uid'));
		self::assertSame(['limit' => 1, 'offset' => 1, 'hasMore' => false, 'nextOffset' => null], $result['page']);
		self::assertSame([], $this->assertBasePreserved('tasks_list_tasks', ['calendar' => self::PATH, 'category' => 'Missing'])['items']);
	}

	/** @return void Rich detail remains intact for text clients, and a refused task has no card. */
	public function testDetailKeepsTextFieldsAndHonoursScope(): void {
		$this->owner = 'principals/users/bob';
		$this->tasks['t1'] = $this->task('t1', "Review\u{200B}\u{E0041}", "DESCRIPTION:Original\u{202E} task\u{2028} description\r\nPRIORITY:5\r\n");
		$args = ['calendar' => self::PATH, 'uid' => 't1'];
		$result = $this->assertBasePreserved('tasks_read_task', $args);
		self::assertSame('detail', $result['mode']);
		self::assertArrayNotHasKey('page', $result);
		self::assertSame(['t1'], array_column($result['items'], 'uid'));
		self::assertSame('Review�', $result['items'][0]['summary']);
		self::assertSame('Original� task� description', $result['items'][0]['description']);
		self::assertArrayNotHasKey('icalendar', $result['items'][0]);
		$this->tasks['t1'] = $this->task('t1', 'Hidden', "CLASS:CONFIDENTIAL\r\n");
		$hidden = $this->call('tasks_read_task', $args, true);
		self::assertArrayNotHasKey('structuredContent', $hidden);
		self::assertTrue($hidden['isError']);
		$this->scope->restrict('tasks', []);
		$outside = $this->call('tasks_list_tasks', ['calendar' => self::PATH], true);
		self::assertArrayNotHasKey('structuredContent', $outside);
		self::assertTrue($outside['isError']);
	}

	public function testSerializedTaskMarksExtendedFieldsAndAttendeeNames(): void {
		$hidden = \OCA\Mcp\Tests\Unit\Support\HiddenText::controls();
		$this->tasks['t1'] = $this->task('t1', 'Review', "X-CUSTOM:Custom{$hidden}\r\nCONTACT:Desk{$hidden}\r\n"
			. "ATTENDEE;CN=\"Guest{$hidden}\":mailto:guest@example.invalid\r\nORGANIZER;CN=\"Owner{$hidden}\":mailto:owner@example.invalid\r\n");
		$body = $this->json($this->call('tasks_read_task', ['calendar' => self::PATH, 'uid' => 't1'], false));
		self::assertSame('t1', $body['uid']);
		foreach (['X-CUSTOM:Custom�', 'CONTACT:Desk�', 'CN=Guest�:mailto:guest', 'CN=Owner�:mailto:owner'] as $text) {
			self::assertStringContainsString($text, $body['icalendar']);
		}
		self::assertStringNotContainsString($hidden, $body['icalendar']);
	}

	/** @return void Only floating DATE-TIME values carry the card flag, in either account timezone. */
	public function testFloatingDueIsAViewFieldForBothReads(): void {
		$this->tasks = [
			'floating' => $this->task('floating', 'Floating task', "DUE:20261213T010000\r\n"),
			'utc' => $this->task('utc', 'UTC task', "DUE:20261213T010000Z\r\n"),
			'dated' => $this->task('dated', 'Date-only task', "DUE;VALUE=DATE:20261213\r\n"),
			'timed' => $this->task('timed', 'Zoned task', "DUE;TZID=Europe/Berlin:20261213T010000\r\n"),
		];
		foreach (['America/Sao_Paulo', 'Europe/Berlin'] as $zone) {
			$this->timeZone = $zone;
			$list = $this->assertBasePreserved('tasks_list_tasks', ['calendar' => self::PATH]);
			self::assertSame($zone, $list['timeZone']);
			$flags = array_column($list['items'], 'dueFloating', 'uid');
			self::assertSame(['floating' => true, 'utc' => false, 'dated' => false, 'timed' => false], $flags);
			$detail = $this->assertBasePreserved('tasks_read_task', ['calendar' => self::PATH, 'uid' => 'floating']);
			self::assertSame($zone, $detail['timeZone']);
			self::assertTrue($detail['items'][0]['dueFloating']);
			self::assertSame('2026-12-13T01:00:00+00:00', $detail['items'][0]['due']);
		}
	}

	/** @param string $tool task read tool name
	 * @param array<string,mixed> $args tool arguments
	 * @return array<string,mixed> UI-only projection from the identical successful legacy response */
	private function assertBasePreserved(string $tool, array $args): array {
		$base = $this->call($tool, $args, false);
		self::assertArrayNotHasKey('structuredContent', $base);
		$modern = $this->call($tool, $args, true, McpProtocol::MODERN_VERSION);
		self::assertSame($this->call($tool, $args, false, McpProtocol::MODERN_VERSION), $modern);
		self::assertSame($base['content'], $modern['content']);
		$app = $this->call($tool, $args, true);
		self::assertSame($base['content'], $app['content']);
		$structured = $app['structuredContent'];
		$negotiated = $this->call($tool, $args, true, McpProtocol::MODERN_VERSION, true);
		self::assertSame($app['content'], $negotiated['content']);
		self::assertSame($structured, $negotiated['structuredContent']);
		$view = $structured['tasksView'];
		unset($structured['tasksView']);
		self::assertSame($this->json($base), $structured);
		return $view;
	}

	/** @param string $tool task read tool name
	 * @param array<string,mixed> $args tool arguments
	 * @param bool $enabled server switch
	 * @param string $version wire version
	 * @param bool $acceptApps whether the client declares app capabilities in a modern request
	 * @return array<string,mixed> normalized MCP result */
	private function call(string $tool, array $args, bool $enabled, string $version = McpProtocol::VERSION, bool $acceptApps = false): array {
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueBool')->willReturn($enabled);
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('grantedAny')->willReturnCallback(static fn ($user, $module, $ops) => $module === 'tasks' && in_array('read', $ops, true));
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		$logger = new NullLogger();
		$protocol = new McpProtocol(new ToolRegistry([$this->module], $policy, $apps, $users, $logger), new PromptCatalog(), $policy,
			$logger, new ServerIdentity($apps, $this->createStub(IURLGenerator::class)),
			chatApps: new ChatAppsNegotiation(new ChatAppsSetting($config)));
		$params = ['name' => $tool, 'arguments' => $args];
		if ($acceptApps) {
			$params['_meta'][ChatAppsNegotiation::CLIENT_CAPABILITIES] = [
				'extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => [ChatAppsNegotiation::MIME]]],
			];
		}
		$message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params];
		$response = $protocol->handle(json_encode($message, JSON_THROW_ON_ERROR), $version, 'alice');
		self::assertSame(200, $response['status']);
		self::assertArrayHasKey('result', $response['body']);
		return json_decode(json_encode($response['body']['result'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
	}
}
