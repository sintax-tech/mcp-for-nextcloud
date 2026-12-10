<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools;

use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Tools\{ToolModule, ToolRegistry, UnknownToolException};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Explicit app visibility changes discovery without bypassing any grant on tools/call. */
final class ChatAppsToolAccessTest extends TestCase {
	/** A view-only tool is admitted through the same user's read policy on every request. */
	public function testViewOnlyToolStillNeedsItsReadGrant(): void {
		$config = (new InMemoryConfig())->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$module = $this->createMock(ToolModule::class);
		$module->method('definitions')->willReturn([[
			'name' => 'files_test_view_read',
			'module' => 'files',
			'operation' => 'read',
			'description' => 'Reads a view item.',
			'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
			'ui' => new ToolUi(visibility: ['app']),
		]]);
		$content = ['content' => [['type' => 'text', 'text' => 'Readable only with files.read']]];
		$module->expects($this->once())->method('call')->with('files_test_view_read', [], 'alice')->willReturn($content);
		$registry = new ToolRegistry([$module], $policy, $this->createMock(IAppManager::class), $this->createMock(IUserManager::class), new NullLogger());

		self::assertNotContains('files_test_view_read', array_column($registry->list('alice'), 'name'));
		$this->assertUnavailable($registry, false);
		$tools = array_column($registry->list('alice', true), null, 'name');
		self::assertSame(['app'], $tools['files_test_view_read']['_meta']['ui']['visibility']);
		self::assertSame($content, $registry->call('files_test_view_read', [], 'alice', true));

		$policy->setGrant('alice', 'files', 'read', false);
		self::assertNotContains('files_test_view_read', array_column($registry->list('alice', true), 'name'));
		$this->assertUnavailable($registry, true);
	}

	/** Removing optional screen data preserves unrelated structured content and never replaces non-JSON text. */
	public function testResultPresentationFiltersOnlyTheDeclaredField(): void {
		$definition = ['ui' => new ToolUi('ui://mcp/test.html', resultKey: 'screen')];
		$text = ['content' => [['type' => 'text', 'text' => 'Human-readable result']]];
		$public = $text + ['structuredContent' => ['other' => ['kept']]];
		$mixed = $text + ['structuredContent' => $public['structuredContent'] + ['screen' => ['hidden']]];
		self::assertSame($public, ToolUi::presentResult($definition, $mixed, false));
		self::assertSame($public, ToolUi::presentResult($definition, $mixed, true));
		self::assertSame($public, ToolUi::presentResult([], $public, false));
	}

	/** @param ToolRegistry $registry active registry @param bool $chatApps whether screen metadata is enabled */
	private function assertUnavailable(ToolRegistry $registry, bool $chatApps): void {
		try {
			$registry->call('files_test_view_read', [], 'alice', $chatApps);
			self::fail('The hidden tool was called');
		} catch (UnknownToolException $refusal) {
			self::assertSame('Unknown tool', $refusal->getMessage());
		}
	}
}
