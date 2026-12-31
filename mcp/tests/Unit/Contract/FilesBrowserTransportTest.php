<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use Closure;
use OCA\Mcp\Mcp\Apps\{ChatAppsNegotiation, ChatAppsSetting};
use OCA\Mcp\Mcp\Prompts\PromptCatalog;
use OCA\Mcp\Mcp\Protocol\{McpProtocol, ServerIdentity};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;
use OCP\{IAppConfig, IURLGenerator};
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

/** Files reads retain their original text and publish browser data only through negotiation. */
final class FilesBrowserTransportTest extends FilesToolsTestCase {
	/** @return iterable<string, array{bool,bool,bool}> modern transport, declared MIME and admin switch */
	public static function clients(): iterable {
		yield 'legacy enabled' => [false, false, true];
		yield 'legacy disabled' => [false, false, false];
		yield 'modern declares MIME' => [true, true, true];
		yield 'modern without MIME' => [true, false, true];
		yield 'modern declares MIME but disabled' => [true, true, false];
	}

	/**
	 * @param bool $modern whether the request uses modern capability negotiation
	 * @param bool $declared whether the request declares the MCP Apps MIME
	 * @param bool $enabled whether the admin switch is enabled
	 * @return void
	 */
	#[DataProvider('clients')]
	public function testFilesResultsAndGuideFollowTheTransport(bool $modern, bool $declared, bool $enabled): void {
		$call = $this->caller($modern, $declared, $enabled);
		$hasView = $enabled && (!$modern || $declared);
		$entry = $this->originalEntry('contentType');
		foreach ([
			['files_list', ['path' => '/Documentos'], [$entry], false],
			['files_list', ['path' => '/Documentos', 'limit' => 1], [
				'path' => '/Documentos', 'offset' => 0, 'limit' => 1, 'entries' => [$entry], 'hasMore' => false, 'nextOffset' => null,
			], true],
			['files_search', ['query' => 'ata', 'mode' => 'name'], [
				'search_mode' => 'name_only', 'full_text_active' => false, 'searched_on' => 'name', 'match' => 'substring',
				'searched_scope' => ['path' => '/', 'shares_included' => true], 'inspected' => 1, 'returned' => 1, 'truncated' => false,
				'more_results' => 'not_known', 'pagination' => 'by_file_id', 'next_cursor' => null, 'files' => [$entry],
			], true],
			['files_tree', ['path' => '/Documentos'], [
				'path' => '/Documentos', 'entries' => [$this->originalEntry('mime')], 'count' => 1, 'truncated' => false,
			], true],
		] as [$tool, $arguments, $text, $canRender]) {
			$result = $call($tool, $arguments);
			if ($hasView && $canRender) {
				$structured = $result['structuredContent'];
				self::assertSame(['/Documentos/ata.md'], array_column($structured['filesBrowser']['entries'], 'path'));
				unset($structured['filesBrowser']);
				self::assertSame(json_encode($text, JSON_THROW_ON_ERROR), json_encode($structured, JSON_THROW_ON_ERROR));
				unset($result['structuredContent']);
			}
			self::assertSame(ToolResult::json($text), $result, $tool);
			$guide = $call('mcp_guide', ['tool' => $tool]);
			self::assertSame($hasView, str_contains($guide['content'][0]['text'], 'Compatible chats can browse folders'));
		}
	}

	/** @return void A text-only caller visits every page in a large directory using only the JSON text. */
	public function testLargeDirectoryCanBePagedWithChatAppsDisabled(): void {
		$this->tree->addFolder('/alice/files/Projetos/subpasta');
		for ($i = 159; $i >= 0; $i--) {
			$this->tree->addFile(sprintf('/alice/files/Projetos/Proposta & revisão #%03d.txt', $i), 'example');
		}
		$call = $this->caller(false, false, false);
		$arguments = ['path' => '/Projetos'];
		$unpaged = $call('files_list', $arguments);
		self::assertArrayNotHasKey('structuredContent', $unpaged);
		$entries = json_decode($unpaged['content'][0]['text'], flags: JSON_THROW_ON_ERROR);
		self::assertCount(161, $entries);
		self::assertSame('subpasta', $entries[0]->name);

		$seen = [];
		$offset = 0;
		do {
			$result = $call('files_list', $arguments + ['limit' => 25, 'offset' => $offset]);
			self::assertArrayNotHasKey('structuredContent', $result);
			$text = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame($arguments['path'], $text['path']);
			self::assertSame(25, $text['limit']);
			self::assertSame($offset, $text['offset']);
			self::assertLessThanOrEqual(25, count($text['entries']));
			self::assertLessThan(24 * 1024, strlen(json_encode($result, JSON_THROW_ON_ERROR)));
			array_push($seen, ...array_column($text['entries'], 'path'));
			$offset = $text['nextOffset'];
			self::assertSame($offset !== null, $text['hasMore']);
		} while ($offset !== null && count($seen) < 200);
		self::assertNull($offset);
		self::assertSame(array_column($entries, 'path'), $seen);
		self::assertEmpty($this->tree->ops);
	}

	/**
	 * @param string $mimeKey original MIME field used by the list or tree
	 * @return array<string, mixed> stable legacy listing fixture for ata.md
	 */
	private function originalEntry(string $mimeKey): array {
		return [
			'name' => 'ata.md', 'path' => '/Documentos/ata.md', 'isDir' => false, 'size' => strlen("# Ata\nolá"),
			'mtime' => gmdate('D, d M Y H:i:s \\G\\M\\T', $this->tree->nodes['/alice/files/Documentos/ata.md']['mtime']),
			$mimeKey => 'text/markdown',
			'access' => ['scope' => 'personal', 'owner' => 'alice', 'ownerDisplayName' => 'Alice',
				'permissions' => ['read' => true, 'update' => true, 'create' => true, 'delete' => true, 'share' => true]],
			'favorite' => false,
		];
	}

	/**
	 * @param bool $modern whether the request uses modern capability negotiation
	 * @param bool $declared whether the request declares the MCP Apps MIME
	 * @param bool $enabled whether the admin switch is enabled
	 * @return Closure(string, array<string,mixed>):array<string,mixed> authenticated calls with the protocol envelope checked
	 */
	private function caller(bool $modern, bool $declared, bool $enabled): Closure {
		$logger = new NullLogger();
		$policy = $this->sharePolicy;
		$policy->setGrant('alice', 'files', 'read', true);
		$registry = new ToolRegistry([$this->module], $policy, $this->apps, $this->users, $logger);
		$config = $this->createStub(IAppConfig::class);
		$config->method('getValueBool')->willReturn($enabled);
		$protocol = new McpProtocol($registry, new PromptCatalog(), $policy, $logger,
			new ServerIdentity($this->apps, $this->createStub(IURLGenerator::class)),
			chatApps: new ChatAppsNegotiation(new ChatAppsSetting($config)));
		$version = $modern ? McpProtocol::MODERN_VERSION : McpProtocol::VERSION;
		$meta = $declared ? ['_meta' => [ChatAppsNegotiation::CLIENT_CAPABILITIES => [
			'extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => [ChatAppsNegotiation::MIME]]],
		]]] : [];
		return static function (string $name, array $arguments) use ($policy, $protocol, $meta, $modern, $version): array {
			$request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
				'params' => $meta + ['name' => $name, 'arguments' => (object)$arguments]];
			$reply = $policy->within('alice', fn (): array => $protocol->handle(
				json_encode($request, JSON_THROW_ON_ERROR), $version, 'alice'));
			self::assertSame(200, $reply['status']);
			self::assertArrayHasKey('result', $reply['body']);
			$result = $reply['body']['result'];
			if ($modern) {
				self::assertSame('complete', $result['resultType']);
				self::assertArrayHasKey(McpProtocol::META_SERVER_INFO, $result['_meta']);
				unset($result['resultType'], $result['_meta']);
			}
			return $result;
		};
	}
}
