<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCP\IConfig;
use OCP\SystemTag\ISystemTagObjectMapper;

/** Files tools over a tree where tag 999 is excluded from MCP access and nothing carries it until a test says so. */
abstract class FolderMoveExclusionTestCase extends FilesToolsTestCase {
	/** Raw value of the exclusion setting. */
	protected string $hiddenConfig = '["999"]';
	/** @var list<int> ids carrying the excluded tag */
	protected array $tagged = [];
	/** @var (\Closure(list<string>): void)|null runs before each tag query, with its ids */
	protected ?\Closure $beforeTagQuery = null;
	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(fn (): string => $this->hiddenConfig);
		$this->nativeTags = $this->createMock(ISystemTagObjectMapper::class);
		$this->nativeTags->method('getTagIdsForObjects')->willReturnCallback(function (array $ids): array {
			($this->beforeTagQuery)?->__invoke($ids);
			return array_combine($ids, array_map(fn ($id): array => in_array((int)$id, $this->tagged, true) ? ['999'] : [], $ids));
		});
		$this->visibilityGuard = new FilesAccessGuard($config, $this->nativeTags, $this->visibilityRoot());
		parent::setUp();
		$this->tree->addFolder('/alice/files/Destination');
	}

	/** Every mount answers with its own storage again, whatever the outcome of the move. */
	protected function assertNativeStorageRestored(): void {
		$this->assertSame($this->tree->mounts->originals, $this->tree->mounts->storages);
	}

	/** Changes the exclusion setting as another request would. @param string $raw stored value */
	protected function configure(string $raw): void {
		$this->hiddenConfig = $raw;
		$this->visibilityGuard->clearCache();
	}

	/** Assigns the excluded tag. @param string $path user-relative path */
	protected function tag(string $path): void {
		$this->tagged[] = $this->tree->nodes['/alice/files' . $path]['id'];
		$this->visibilityGuard->clearCache();
	}
}
