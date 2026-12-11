<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Prompts\PromptCatalog;
use OCA\Mcp\Mcp\Protocol\McpProtocol;
use OCA\Mcp\Mcp\Protocol\ServerIdentity;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;
use OCA\Mcp\Modules\Files\Integration\AttachmentImportProbe;
use OCA\Mcp\Modules\Files\Integration\ImportTransport;
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\InstalledApp;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Runs discovery, guidance and direct calls through the real attachment probe at the MCP entry point. */
final class AttachmentImportClientTest extends TestCase {
	private const TOOLS = ['files_import_attachment', 'files_replace_with_attachment'];

	/** @return iterable<string,array{string,string,bool}> User-Agent, claimed initialize name and discovery result. */
	public static function clients(): iterable {
		yield 'observed ChatGPT' => ['openai-mcp/1.0.0', 'ChatGPT', true];
		yield 'new version' => ['openai-mcp/2.3', 'ChatGPT', true];
		yield 'product case is ignored' => ['OpenAI-MCP/1.0', 'ChatGPT', true];
		yield 'bare product' => ['openai-mcp', 'ChatGPT', true];
		yield 'first product' => ['openai-mcp/2.3 another-product/1', 'Claude-User', true];
		yield 'lookalike product' => ['openai-mcpx/1', 'ChatGPT', false];
		yield 'second product' => ['Python aiohttp openai-mcp/2.3', 'ChatGPT', false];
		yield 'Claude' => ['Claude-User', 'Claude-User', false];
		yield 'Python client' => ['Python aiohttp', 'Some client', false];
		yield 'client name cannot grant the capability' => ['', 'ChatGPT', false];
	}

	/**
	 * @param string $agent User-Agent header of this client
	 * @param string $clientName The self-reported name from initialize
	 * @param bool $available Whether this client supports the attachment convention
	 * @return void All MCP entry points obey the same attachment capability.
	 */
	#[DataProvider('clients')]
	public function testAttachmentAvailability(string $agent, string $clientName, bool $available): void {
		$protocol = $this->protocol($agent);
		$initialize = self::request($protocol, 'initialize', ['protocolVersion' => McpProtocol::VERSION,
			'clientInfo' => ['name' => $clientName, 'version' => '1.0']]);
		self::assertSame(McpProtocol::VERSION, $initialize['result']['protocolVersion']);
		$tools = array_column(self::request($protocol, 'tools/list')['result']['tools'], null, 'name');
		self::assertArrayHasKey('files_list', $tools);
		foreach (self::TOOLS as $name) {
			self::assertSame($available, isset($tools[$name]));
			if ($available) {
				self::assertSame(['file'], $tools[$name]['_meta']['openai/fileParams']);
				$file = $tools[$name]['inputSchema']['properties']['file'];
				self::assertSame('object', $file['type']);
				self::assertSame(['download_url', 'file_id'], $file['required']);
				self::assertSame([
					'download_url' => 'string', 'file_id' => 'string', 'mime_type' => 'string', 'file_name' => 'string',
				], array_map(static fn (array $property): string => $property['type'], $file['properties']));
			} else {
				$call = self::request($protocol, 'tools/call', ['name' => $name, 'arguments' => [
					'path' => '/fixture.pdf', 'file' => ['file_id' => 'fixture', 'download_url' => 'https://files.oaiusercontent.com/fixture'],
					'confirm' => true,
				]]);
				self::assertSame(-32602, $call['error']['code']);
				self::assertSame('Unknown tool', $call['error']['message']);
			}
		}
		foreach ([[], ['module' => 'files'], ['tool' => 'files_list']] as $arguments) {
			$guide = self::request($protocol, 'tools/call', ['name' => 'mcp_guide', 'arguments' => $arguments]);
			$content = json_encode($guide['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			$includesAttachments = $available && !isset($arguments['tool']);
			foreach ([...self::TOOLS, 'openai/fileParams', 'files.import_url'] as $word) {
				self::assertSame($includesAttachments, str_contains($content, $word), $word);
			}
		}
	}

	/** @return iterable<string, array{mixed}> unresolved references as sent by the client */
	public static function unresolvedReferences(): iterable {
		yield 'native ID as a string' => ['file-SECRET-MARKER'];
		yield 'object with ID only' => [['file_id' => 'file-SECRET-MARKER']];
		yield 'object with empty URL' => [['download_url' => '', 'file_id' => 'file-SECRET-MARKER']];
		yield 'object with null URL' => [['download_url' => null, 'file_id' => 'file-SECRET-MARKER']];
		yield 'oversized internal reference' => [[
			'download_url' => 'sediment://file-SECRET-MARKER/' . str_repeat('a', 8192),
			'file_id' => 'file-SECRET-MARKER',
		]];
	}

	/** @return iterable<string, array{string,?string}> HTTPS authority and the safe host to log */
	public static function oversizedLinkAuthorities(): iterable {
		yield 'parseable authority' => ['files.oaiusercontent.com', 'files.oaiusercontent.com'];
		yield 'missing authority' => ['', null];
	}

	/**
	 * @param string $authority authority in the supplied HTTPS link
	 * @param string|null $host safe host to log, if available
	 * @return void oversized HTTPS links are refused before dispatch
	 */
	#[DataProvider('oversizedLinkAuthorities')]
	public function testOversizedLinksAreRejectedByTheValidatorWithoutLeakingTheUrl(string $authority, ?string $host): void {
		$url = 'https://' . $authority . '/private-attachment-path?signature=SECRET-MARKER-' . str_repeat('a', 8192);
		$logger = $this->createMock(LoggerInterface::class);
		$warning = 'MCP chat attachment refused: {reason}';
		$context = ['app' => 'mcp', 'reason' => 'invalid_link'];
		if ($host !== null) {
			$warning .= ' ({host})';
			$context['host'] = $host;
		}
		$logger->expects(self::exactly(2))->method('warning')->with($warning, $context);
		$protocol = $this->protocol('openai-mcp/1.0.0', logger: $logger);
		foreach (self::TOOLS as $tool) {
			$call = self::request($protocol, 'tools/call', ['name' => $tool, 'arguments' => [
				'path' => '/fixture.pdf', 'file' => ['download_url' => $url, 'file_id' => 'file-1'],
				'confirm' => true,
			]]);
			self::assertSame(-32602, $call['error']['code']);
			self::assertStringContainsString('The attachment link is malformed or does not use HTTPS.', $call['error']['message']);
			$response = json_encode($call, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			foreach (['https://', 'files.oaiusercontent.com', '/private-attachment-path', 'signature=', 'SECRET-MARKER'] as $part) {
				self::assertStringNotContainsString($part, $response);
			}
		}
	}

	/**
	 * @param mixed $file input that arrived without a download link
	 * @return void both tools give actionable advice before dispatching a plan or write
	 */
	#[DataProvider('unresolvedReferences')]
	public function testUnresolvedReferencesReceiveMissingLinkAdvice(mixed $file): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::exactly(2))->method('warning')->with(
			'MCP chat attachment refused: {reason}',
			['app' => 'mcp', 'reason' => 'missing_link'],
		);
		$protocol = $this->protocol('openai-mcp/1.0.0', logger: $logger);
		foreach (self::TOOLS as $tool) {
			$call = self::request($protocol, 'tools/call', ['name' => $tool, 'arguments' => [
				'path' => '/fixture.pdf', 'file' => $file, 'confirm' => true,
			]]);
			self::assertSame(-32602, $call['error']['code']);
			self::assertStringContainsString('ChatGPT did not provide the attachment download link.', $call['error']['message']);
			self::assertStringContainsString('Attach the file again in this conversation and refresh the connector.', $call['error']['message']);
			self::assertStringNotContainsString('SECRET-MARKER', json_encode($call, JSON_THROW_ON_ERROR));
		}
	}

	/** @return void A client with only the create-side grant gets no guidance about replacing from an attachment. */
	public function testGuideNamesOnlyTheAttachmentToolTheAccountCanUse(): void {
		$protocol = $this->protocol('openai-mcp/1.0.0', canEdit: false);
		$list = self::request($protocol, 'tools/list')['result']['tools'];
		self::assertContains(self::TOOLS[0], array_column($list, 'name'));
		self::assertNotContains(self::TOOLS[1], array_column($list, 'name'));
		foreach ([['module' => 'files'], ['tool' => self::TOOLS[0]]] as $arguments) {
			$guide = self::request($protocol, 'tools/call', ['name' => 'mcp_guide', 'arguments' => $arguments]);
			$content = json_encode($guide['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			self::assertStringContainsString('openai/fileParams', $content);
			self::assertStringNotContainsString(self::TOOLS[1], $content);
		}
	}

	/**
	 * @param string $agent HTTP User-Agent
	 * @param bool $canEdit Whether the account can replace an existing file
	 * @param LoggerInterface|null $logger recorder for refusal warnings
	 * @return McpProtocol Endpoint over the real Files catalog and probe
	 */
	private function protocol(string $agent, bool $canEdit = true, ?LoggerInterface $logger = null): McpProtocol {
		$data = new InMemoryConfig();
		$data->app['mcp'][AttachmentImportSettings::ENABLED_KEY] = 'yes';
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (['import_url', 'create'] as $operation) {
			$policy->setGrant('alice', 'files', $operation, true);
		}
		$policy->setGrant('alice', 'files', 'edit', $canEdit);
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->with('User-Agent')->willReturn($agent);
		$probe = new AttachmentImportProbe(new AttachmentImportSettings($config), new ImportTransport($config), $request);
		$logger ??= new NullLogger();
		$apps = $this->createMock(IAppManager::class);
		InstalledApp::mock($apps);
		$modules = (new ModuleBuilder($this))->modules([FilesModule::class]);
		$registry = new ToolRegistry($modules, $policy, $apps, $this->createMock(IUserManager::class), $logger,
			capabilities: new CapabilityRegistry([$probe], $logger));
		return new McpProtocol($registry, new PromptCatalog(), $policy, $logger, new ServerIdentity($apps, $this->createMock(IURLGenerator::class)));
	}

	/**
	 * @param McpProtocol $protocol MCP endpoint
	 * @param string $method JSON-RPC method
	 * @param array<string,mixed> $params JSON-RPC params
	 * @return array<string,mixed> The response body
	 */
	private static function request(McpProtocol $protocol, string $method, array $params = []): array {
		$raw = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params], JSON_THROW_ON_ERROR);
		return $protocol->handle($raw, McpProtocol::VERSION, 'alice')['body'];
	}
}
