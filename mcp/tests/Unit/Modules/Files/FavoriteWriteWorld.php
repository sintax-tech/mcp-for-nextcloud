<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoriteHandler;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoritePlan;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoritePreview;
use OCA\Mcp\Modules\Files\Favoriting\SetFavoriteReceipt;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Modules\Files\Tools\SetFavorite;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\ITagManager;
use OCP\ITags;
use PHPUnit\Framework\TestCase;

/** Mutable native favorites and Files admission for the personal write, including failures after persistence. */
final class FavoriteWriteWorld {
	/** @var array<string,list<int>> favorites per actor; bob owns the read-only share alice sees */
	public array $ids = ['alice' => [], 'bob' => [42]];
	/** @var list<array{string,int,bool}> one row per native write attempt */
	public array $writes = [];
	/** Native failure mode: '', 'false', 'before' or 'after'. */
	public string $failure = '';
	/** Whether every read fails. */
	public bool $unreadable = false;
	/** Whether the read fails only after the attempt. */
	public bool $readBackFails = false;
	/** Whether MCP admits this node (scope, exclusion, aliases and Guests gate). */
	public bool $visible = true;
	/** Native readability; UPDATE remains false to model a read-only received share. */
	public bool $readable = true;
	/** Fresh grant value. */
	public bool $granted = true;
	/** Node identity, replaced in the same path by a concurrency test. */
	public int $fileId = 42;
	/** Number of actor-store loads so a test can fail only the pre-write resolution. */
	public int $loads = 0;
	/** Native load number that returns null or throws; zero never fails. */
	public int $failLoadAt = 0;
	/** Whether the failing native load throws instead of returning null. */
	public bool $loadThrows = false;
	/** Number of fresh Files admission-cache invalidations. */
	public int $clears = 0;
	public FavoriteSet $favorites;
	public SetFavorite $tool;

	/** @param \Closure(class-string):object $mock factory for typed native doubles @param GrantPolicy|null $policy real endpoint policy when testing its effect contract */
	public function __construct(\Closure $mock, ?GrantPolicy $policy = null) {
		$manager = $mock(ITagManager::class);
		$manager->method('load')->willReturnCallback(function ($type, $defaults, $shared, $uid) use ($mock): ?ITags {
			TestCase::assertSame(['files', [], false], [$type, $defaults, $shared]);
			if (++$this->loads === $this->failLoadAt) {
				if ($this->loadThrows) { throw new \RuntimeException('private store resolution failure'); }
				return null;
			}
			$tags = $mock(ITags::class);
			$tags->method('getFavorites')->willReturnCallback(fn () => $this->unreadable || ($this->readBackFails && $this->writes !== []) ? false : $this->ids[$uid]);
			$tags->method('addToFavorites')->willReturnCallback(fn ($id) => $this->write($uid, $id, true));
			$tags->method('removeFromFavorites')->willReturnCallback(fn ($id) => $this->write($uid, $id, false));
			return $tags;
		});
		$this->favorites = new FavoriteSet($manager);
		$guard = $mock(FilesAccessGuard::class);
		$guard->method('clearCache')->willReturnCallback(function (): void { $this->clears++; });
		$guard->method('assertVisible')->willReturnCallback(function (): void {
			if (!$this->visible) { throw new ToolFailure(CommonMessages::notFound()); }
		});
		$node = $mock(File::class);
		$node->method('getId')->willReturnCallback(fn (): int => $this->fileId);
		$node->method('getPath')->willReturn('/alice/files/shared.txt');
		$node->method('isReadable')->willReturnCallback(fn (): bool => $this->readable);
		$node->method('isUpdateable')->willReturn(false);
		$root = $mock(Folder::class);
		$root->method('get')->willReturn($node);
		$root->method('getId')->willReturn(7);
		$root->method('isReadable')->willReturn(true);
		$roots = $mock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturn($root);
		$config = $mock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('favorite-test-secret');
		if ($policy === null) {
			$policy = $mock(GrantPolicy::class);
			$policy->method('granted')->willReturnCallback(function ($uid, $module, $operation): bool {
				TestCase::assertSame(['files', 'favorites'], [$module, $operation]);
				return $this->granted;
			});
		}
		$plans = new SetFavoritePlan(new FilesCallContext($roots, $guard), $guard, $this->favorites, new PlanState($config));
		$this->tool = new SetFavorite(new SetFavoriteHandler($plans, $policy, $manager, $this->favorites,
			new SetFavoriteReceipt($this->favorites)), new SetFavoritePreview($plans));
	}

	/** @param string $uid actor @param int $id file ID @param bool $favorite desired state @return bool native acknowledgment */
	private function write(string $uid, int $id, bool $favorite): bool {
		$this->writes[] = [$uid, $id, $favorite];
		if ($this->failure === 'false') { return false; }
		if ($this->failure === 'before') { throw new \RuntimeException('private native failure'); }
		$this->ids[$uid] = array_values(array_filter($this->ids[$uid], static fn (int $known): bool => $known !== $id));
		if ($favorite) { $this->ids[$uid][] = $id; }
		if ($this->failure === 'after') { throw new \RuntimeException('private native failure'); }
		return true;
	}
}
