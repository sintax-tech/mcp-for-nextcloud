<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Mcp\Apps\{ChatAppsNegotiation, ChatAppsSetting};
use OCA\Mcp\Mcp\Prompts\PromptCatalog;
use OCA\Mcp\Mcp\Protocol\{McpProtocol, ServerIdentity};
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Mail\MailModule;
use OCA\Mcp\Modules\Mail\Reading\MailMessageReading;
use OCA\Mcp\Modules\Mail\Tools\{ListMessages, ReadMessage, ReadThread, SearchMessages};
use OCA\Mcp\Tests\Unit\Modules\Mail\MailScopeWorld;
use OCP\{IAppConfig, IURLGenerator, IUser, IUserManager};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** The inbox, thread and reader use one admitted Mail result on both MCP transports. */
final class MailChatContractTest extends TestCase {
	/** @return void Full text is preserved alongside the projection for legacy clients. */
	public function testLegacyPreservesEveryFieldAndBothTextFallbacks(): void {
		$world = new MailScopeWorld($this);
		$world->app->withMessage(1, ['id' => 51, 'subject' => 'Older', 'sentAt' => 1, 'threadRootId' => '<shared@example.com>']);
		$world->app->withFolder(11, ['id' => 12, 'name' => 'Unsynchronized', 'cached' => false]);
		$registry = $this->registry($world);
		foreach ([
			'mail_list_messages' => [['mailbox_id' => 1, 'limit' => 1], 'inbox'],
			'mail_search_messages' => [['unread' => true, 'limit' => 1], 'inbox'],
			'mail_read_thread' => [['message_id' => 50, 'limit' => 1], 'thread'],
			'mail_read_message' => [['message_id' => 50, 'max_chars' => 2], 'message'],
		] as $tool => [$arguments, $mode]) {
			$legacy = $this->call($world, $registry, $tool, $arguments);
			$disabled = $this->call($world, $registry, $tool, $arguments, enabled: false);
			$modern = $this->call($world, $registry, $tool, $arguments, version: McpProtocol::MODERN_VERSION);
			$modernDisabled = $this->call($world, $registry, $tool, $arguments, enabled: false, version: McpProtocol::MODERN_VERSION);
			self::assertSame($modernDisabled, $modern, $tool);
			self::assertArrayNotHasKey('structuredContent', $modern, $tool);
			self::assertArrayNotHasKey('structuredContent', $disabled, $tool);
			self::assertSame($disabled['content'], $legacy['content'], $tool);
			self::assertSame($disabled['content'], $modern['content'], $tool);
			$text = json_decode($legacy['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			$structured = $legacy['structuredContent'];
			$view = $structured['mail'];
			unset($structured['mail']);
			self::assertSame($text, json_decode(json_encode($structured, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR), $tool);
			self::assertSame($mode, $view['mode'], $tool);
			if ($mode === 'inbox') {
				self::assertSame($text['nextCursor'], $view['nextCursor']);
				self::assertSame(['tool' => $tool, 'arguments' => $arguments], $view['navigation']);
				self::assertSame(count($text['skippedFolders']), $view['skippedCount']);
				self::assertSame(array_column($text['folders'], 'mailboxId'), array_column($view['folders'], 'mailboxId'));
			}
			if ($mode === 'thread') self::assertTrue($view['truncated']);
			if ($mode === 'message') self::assertTrue($view['message']['body']['truncated']);
			self::assertStringNotContainsString('Subject 60', json_encode($view, JSON_THROW_ON_ERROR));
			self::assertStringNotContainsString('Subject 90', json_encode($view, JSON_THROW_ON_ERROR));
		}
	}

	/** @return void An ordinary card read uses the same scoped native body read and makes no flag write. */
	public function testOpeningUnreadMessageLeavesTheMailStateIntact(): void {
		$world = new MailScopeWorld($this);
		$world->app->withMessage(1, ['id' => 51, 'seen' => false, 'serverFlags' => [], 'body' => "Line one\r\nLine two"]);
		$before = $world->app->messages;
		$result = $this->call($world, $this->registry($world), 'mail_read_message', ['message_id' => 51]);
		$card = $result['structuredContent']['mail']['message'];
		self::assertTrue($card['unread']);
		self::assertSame("Line one\nLine two", $card['body']['text']);
		self::assertSame(['imap:status', 'imap:fetch:envelope,size', 'imap:status(selected)', 'imap:body', 'imap:logout'], $world->app->imapCommands());
		self::assertSame($before, $world->app->messages);
	}

	public function testReadRestoresCleanupOfDisplayOnlyMessageHeaders(): void {
		$world = new MailScopeWorld($this);
		$world->app->withMessage(1, [
			'id' => 51, 'messageId' => "<m\u{202E}51\u{0007}@example.com>",
			'inReplyTo' => "<m\u{202E}40\u{0007}@example.com>",
		]);

		$result = $this->call($world, $this->registry($world), 'mail_read_message', ['message_id' => 51]);
		$data = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['message'];

		self::assertSame('<m51@example.com>', $data['messageId']);
		self::assertSame('<m40@example.com>', $data['inReplyTo']);
	}

	/** @return void Only admitted text and attachment metadata are projected; invisible targets cannot act. */
	public function testThirdPartyContentAndActionTargetsAreSeparated(): void {
		$world = new MailScopeWorld($this);
		$world->app->withMessage(1, [
			'id' => 51,
			'html' => "<p>One\u{0007}|\u{200B}|\u{202E}|\u{E0041}|\u{2060} two</p>"
				. '<img src="https://tracker.example.invalid/trace"><script>alert(1)</script><a href="https://example.invalid">Link</a>',
			'from' => [["Sender\u{202E}", "sender\u{200B}@example.invalid"]],
			'to' => [["First\u{2028}Last", 'recipient@example.invalid']],
			'attachmentList' => [
				['id' => '2.1', 'fileName' => 'safe.pdf'],
				['id' => '2.2', 'fileName' => "invi\u{202E}sible.pdf"],
				['id' => "3\u{0007}", 'fileName' => 'tainted-id.pdf'],
			],
		]);
		$world->app->withMessage(1, ['id' => 52, 'subject' => "Abo\u{0007}ut payment\u{E0041}"]);
		$registry = $this->registry($world);
		$result = $this->call($world, $registry, 'mail_read_message', ['message_id' => 51]);
		$model = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['message'];
		self::assertSame("One|�||�|� two\n\nLink", $model['body']['text']);
		self::assertSame('Sender�', $model['from']['addresses'][0]['name']);
		self::assertSame("3\u{0007}", $model['attachments'][2]['id']);
		$card = $result['structuredContent']['mail']['message'];
		self::assertSame("One�|�|�|�|� two\n\nLink", $card['body']['text']);
		self::assertSame(['name' => 'Sender�', 'email' => 'sender�@example.invalid'], $card['from'][0]);
		self::assertSame('First�Last', $card['to'][0]['name']);
		self::assertSame(['safe.pdf', 'invi�sible.pdf', 'tainted-id.pdf'], array_column($card['attachments'], 'name'));
		self::assertSame(['2.1', '2.2', '3�'], array_column($card['attachments'], 'id'));
		self::assertSame([true, false, false], array_column($card['attachments'], 'canRequest'));
		self::assertTrue($card['canRequest']);
		$unsafe = $this->call($world, $registry, 'mail_read_message', ['message_id' => 52])['structuredContent']['mail']['message'];
		self::assertSame('Abo�ut payment�', $unsafe['subject']);
		self::assertFalse($unsafe['canRequest']);

		$hidden = $this->call($world, $registry, 'mail_read_message', ['message_id' => 60]);
		self::assertSame($this->call($world, $registry, 'mail_read_message', ['message_id' => 65535]), $hidden);
		self::assertArrayNotHasKey('structuredContent', $hidden);
	}

	/** @return void The view preserves text shaping across folders, summaries, threads, headers and bodies. */
	public function testNeutralizedViewsPreserveShapingAndRespectTheBodyLimit(): void {
		$world = new MailScopeWorld($this);
		$persian = "می\u{200C}خواهم";
		$family = "👨\u{200D}👩\u{200D}👧";
		$hyphen = "soft\u{00AD}hyphen";
		$initialBom = "\u{FEFF}";
		$world->app->withFolder(11, ['id' => 1, 'name' => "INBOX\u{202E} $persian"]);
		$world->app->withMessage(1, [
			'id' => 51, 'threadRootId' => '<shared@example.com>', 'subject' => $persian,
			'preview' => "$family\u{2029}$hyphen",
			'from' => [[$persian, 'sender@example.invalid']],
			'body' => "$initialBom$hyphen\r\n\t$family\u{FEFF}!",
			'attachmentList' => [['id' => '2', 'fileName' => "$hyphen.pdf"]],
		]);
		$world->app->withMessage(1, ['id' => 52, 'body' => "abc\u{200B}\u{200B}\u{200B}outside"]);
		$registry = $this->registry($world);

		$inbox = $this->call($world, $registry, 'mail_list_messages', ['mailbox_id' => 1])['structuredContent']['mail'];
		self::assertSame("INBOX� $persian", $inbox['folders'][0]['path']);
		$summary = array_column($inbox['messages'], null, 'id')[51];
		self::assertSame($persian, $summary['subject']);
		self::assertSame($persian, $summary['from'][0]['name']);
		self::assertSame($family . '�' . $hyphen, $summary['preview']);
		$thread = $this->call($world, $registry, 'mail_read_thread', ['message_id' => 51])['structuredContent']['mail'];
		self::assertSame($summary, array_column($thread['messages'], null, 'id')[51]);

		$card = $this->call($world, $registry, 'mail_read_message', ['message_id' => 51])['structuredContent']['mail']['message'];
		self::assertSame($persian, $card['subject']);
		self::assertSame("$initialBom$hyphen\n\t$family" . '�!', $card['body']['text']);
		self::assertSame("$hyphen.pdf", $card['attachments'][0]['name']);
		self::assertFalse($card['canRequest']);
		self::assertFalse($card['attachments'][0]['canRequest']);

		$bounded = $this->call($world, $registry, 'mail_read_message', ['message_id' => 52, 'max_chars' => 6]);
		self::assertSame(['text' => 'abc�', 'truncated' => true], $bounded['structuredContent']['mail']['message']['body']);
	}

	/**
	 * @return void The links opt-in preserves model text and projects only destinations with complete display references.
	 */
	public function testLinkDestinationsFollowTheVisibleReferencesInBothPresentations(): void {
		$world = new MailScopeWorld($this);
		$url = 'https://example.invalid/statement?x=1&y=2';
		$world->app->withMessage(1, [
			'id' => 51,
			'html' => "<a href=\"https://example.invalid/statement?x=1&amp;y=2\">Read\u{202E}</a>",
		]);
		$registry = $this->registry($world);
		$tool = 'mail_read_message';
		$args = ['message_id' => 51, 'links' => true];
		$result = $this->call($world, $registry, $tool, $args);
		$textOnly = $this->call($world, $registry, $tool, $args, enabled: false);
		$baseline = $this->call($world, $registry, $tool, array_replace($args, ['links' => false]));
		$body = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['message']['body'];
		$normalBody = json_decode($baseline['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['message']['body'];
		self::assertSame($normalBody['text'] . ' [1]', $body['text']);
		self::assertSame([['number' => 1, 'url' => $url]], $body['links']);
		self::assertSame($textOnly['content'], $result['content']);
		$structured = json_decode(json_encode($result['structuredContent'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($body, $structured['message']['body']);
		self::assertSame([
			'text' => "Read\u{FFFD} [1]",
			'truncated' => false,
			'links' => $body['links'],
		], $result['structuredContent']['mail']['message']['body']);
		self::assertArrayNotHasKey('links', $baseline['structuredContent']['mail']['message']['body']);

		$result = $this->call($world, $registry, $tool, $args + ['max_chars' => 8]);
		$body = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['message']['body'];
		self::assertSame('Read [1]', $body['text']);
		self::assertSame([['number' => 1, 'url' => $url]], $body['links']);
		self::assertSame(['text' => "Read\u{FFFD}", 'truncated' => true, 'links' => []], $result['structuredContent']['mail']['message']['body']);
	}

	/**
	 * @param MailScopeWorld $world scoped native fixture and grant policy
	 * @return ToolRegistry real catalog and tool entry points over the scoped work
	 */
	private function registry(MailScopeWorld $world): ToolRegistry {
		$work = new MailMessageReading($world->app, $world->accounts, $world->messages, $world->timezones, $world->links);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturnMap([
			[ListMessages::class, new ListMessages($work)], [SearchMessages::class, new SearchMessages($work)],
			[ReadMessage::class, new ReadMessage($work)], [ReadThread::class, new ReadThread($work)],
		]);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		return new ToolRegistry([new MailModule($container)], $world->grants, $world->apps, $users, new NullLogger());
	}

	/**
	 * @param MailScopeWorld $world native fixture and policy
	 * @param ToolRegistry $registry real Mail registry
	 * @param string $tool published tool name
	 * @param array<string,mixed> $arguments tool arguments
	 * @param bool $enabled administrator's Chat Apps switch
	 * @param string $version MCP transport version
	 * @return array<string,mixed> protocol tools/call result
	 */
	private function call(MailScopeWorld $world, ToolRegistry $registry, string $tool, array $arguments, bool $enabled = true, string $version = McpProtocol::VERSION): array {
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueBool')->willReturn($enabled);
		$protocol = new McpProtocol($registry, new PromptCatalog(), $world->grants, new NullLogger(),
			new ServerIdentity($world->apps, $this->createStub(IURLGenerator::class)),
			chatApps: new ChatAppsNegotiation(new ChatAppsSetting($config)));
		$params = ['name' => $tool, 'arguments' => (object)$arguments];
		if ($version === McpProtocol::MODERN_VERSION) $params['_meta'] = [McpProtocol::META_VERSION => $version];
		$request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => $params];
		$response = $protocol->handle(json_encode($request, JSON_THROW_ON_ERROR), $version, 'alice');
		self::assertSame(200, $response['status']);
		return $response['body']['result'];
	}
}
