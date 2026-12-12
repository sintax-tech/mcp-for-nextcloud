<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Resources\ResourceRegistry;
use OCA\Mcp\Mcp\Resources\NoteResource;
use OCA\Mcp\Mcp\Guide\ToolGuide;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Checkout\CheckoutTokenStore;
use OCA\Mcp\Modules\Files\Extraction\{ExtractedFileText, ToolTextContent, TextExtractor, FileReadLimit};
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;

/** resources/read keeps the same pure text as tools and puts status only in item metadata. */
final class FileResourceContentTest extends FilesToolsTestCase {
	private ResourceRegistry $registry;

	/** Builds the actual resource registry with the same admitted actor tree as the tool tests. */
	protected function setUp(): void {
		parent::setUp();
		$config = $this->config->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$policy->setGrant('alice', 'files', 'read', true);
		$guard = new FilesAccessGuard($config, $this->tagMapper);
		$extractor = new TextExtractor($this->temp, new FileReadLimit($config));
		$tools = new ToolRegistry([$this->module], $policy, $this->apps, $this->users, $this->logger);
		$configMock = $this->config->mock($this);
		$checkout = new CheckoutService($this->createMock(\OCP\IURLGenerator::class), $configMock, $this->createMock(\OCP\AppFramework\Utility\ITimeFactory::class), new TokenHasher($configMock), $this->createMock(CheckoutTokenStore::class), $this->apps, $this->users);
		$this->registry = new ResourceRegistry($tools, $policy, $this->apps, $this->users, $this->visibilityRoot(),
			$guard, new ExtractedFileText(new ToolTextContent($extractor)), $this->createMock(NoteResource::class), new ToolGuide([]), $guard, $checkout);
	}

	/** @return iterable<string,array{string}> file bodies exposed by resources/read */
	public static function pureFileBodies(): iterable {
		yield 'normal' => ["# Plain\r\n"];
		yield 'bom' => ["\u{FEFF}# BOM\r\n😀"];
		yield 'truncated' => [str_repeat('a', ResourceRegistry::MAX_TEXT_CHARS - 1) . '😀tail'];
		yield 'invalid' => ["Jo\xE3o"];
	}

	public function testResourceMarksControlsAndKeepsItsUri(): void {
		$path = "hidden\u{200B}.txt";
		$this->tree->addFile('/alice/files/' . $path, "A\u{200B}\u{E0041}\u{202E}B\r\n", 'text/plain');
		$uri = 'nc://files/' . rawurlencode($path);
		$item = $this->registry->read($uri, 'alice')['contents'][0];
		self::assertSame($uri, $item['uri']);
		self::assertSame("A�B\r\n", $item['text']);
		self::assertSame('/hidden�.txt', $item['_meta']['displayPath']);
		self::assertFalse($item['_meta']['lossless']);
		self::assertSame(5, $item['_meta']['returned_characters']);
		self::assertArrayHasKey('literalness_notice', $item['_meta']);
	}

	/** @param string $bytes stored file bytes @return void */
	#[\PHPUnit\Framework\Attributes\DataProvider('pureFileBodies')]
	public function testFileResourceKeepsTextPureAndMovesStatusIntoItemMetadata(string $bytes): void {
		$this->tree->addFile('/alice/files/body.txt', $bytes, 'text/plain');
		$content = $this->registry->read('nc://files/body.txt', 'alice')['contents'][0];
		$text = mb_scrub($bytes, 'UTF-8');
		$prefix = mb_substr($text, 0, ResourceRegistry::MAX_TEXT_CHARS, 'UTF-8');
		$this->assertSame($prefix, $content['text']);
		$this->assertArrayHasKey('_meta', $content);
		$this->assertSame(mb_strlen($text, 'UTF-8') > ResourceRegistry::MAX_TEXT_CHARS, $content['_meta']['truncated']);
		$this->assertSame(mb_check_encoding($bytes, 'UTF-8'), $content['_meta']['lossless']);
		$this->assertSame(mb_strlen($prefix, 'UTF-8'), $content['_meta']['returned_characters']);
		$this->assertSame(mb_strlen($text, 'UTF-8'), $content['_meta']['total_characters']);
		if (!$content['_meta']['lossless']) {
			$this->assertSame('invalid_utf8', $content['_meta']['lossless_reason']);
		}
	}

}
