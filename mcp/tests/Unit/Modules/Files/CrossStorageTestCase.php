<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Integration\CrossStorageMetadata;
use OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess;
use OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan;
use OCA\Mcp\Modules\Files\Reorganization\MovePlanner;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\Tools\Files\CopyMovePolicyFixture;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;

/** Shared real Files graph for cross-storage flow and refusal regressions. */
abstract class CrossStorageTestCase extends FilesToolsTestCase {
	/** @var bool current supplemental grant */
	protected bool $crossAllowed = true;

	/** @var bool supplemental policy read fails */
	protected bool $crossUnavailable = false;

	/** @return void build the ordinary Files graph with the extra permission and native metadata adapters */
	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFolder('/alice/files/Team', ['storageId' => 'team', 'scope' => 'team']);
		$this->enabled = ['files_versions', 'files_sharing', 'systemtags', 'comments'];
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(function (string $uid, string $module, string $op): bool {
			self::assertSame(['alice', 'files', 'move_across'], [$uid, $module, $op]);
			if ($this->crossUnavailable) {
				throw new \OCA\Mcp\Access\Policy\PolicyUnavailable();
			}
			return $this->crossAllowed;
		});
		$comments = $this->createMock(\OCP\Comments\ICommentsManager::class);
		$comments->method('getNumberOfCommentsForObject')->willReturn(3);
		$tags = $this->createMock(\OCP\ITagManager::class);
		$personal = $this->createMock(\OCP\ITags::class);
		$personal->method('getFavorites')->willReturn([$this->tree->nodes['/alice/files/Documentos/ata.md']['id']]);
		$tags->method('load')->with('files', [], false, 'alice')->willReturn($personal);
		$metadata = new CrossStorageMetadata($this->apps, $comments, $tags, $this->tagManager, $this->tagMapper, $this->tree->shareManager());
		$access = new NodeAccessInfo($this->users, $this->tree->shareManager());
		$guard = new SharedWriteGuard($access);
		$reorg = FilesCatalogWiring::reorganization($access, $guard, $this->report(), $this->users,
			$this->visibilityGuard, locks: $this->locks->service($this), fileTypes: CopyMovePolicyFixture::guard($this),
			crossStorage: new CrossStorageAccess($policy), crossStoragePlan: new CrossStoragePlan($metadata));
		$this->module = FilesCatalogWiring::replacing($this->module, [
			Reorganization::class => $reorg,
			MovePlanner::class => new MovePlanner($reorg->copyMoveContext(), $access, $guard, $this->visibilityGuard),
		]);
	}

	/** @return array{from:string,to:string} one cross-storage move */
	protected function arguments(): array {
		return ['from' => '/Documentos/ata.md', 'to' => '/Team/ata.md'];
	}

	/** @param string $tool published tool @param array<string,mixed> $args actual client arguments @return array<string,mixed> actual registry envelope */
	protected function registryCall(string $tool, array $args): array {
		$this->sharePolicy->setGrant('alice', 'files', 'move', true);
		return (new \OCA\Mcp\Mcp\Tools\ToolRegistry([$this->module], $this->sharePolicy, $this->apps, $this->users, $this->logger))->call($tool, $args, 'alice');
	}
}
