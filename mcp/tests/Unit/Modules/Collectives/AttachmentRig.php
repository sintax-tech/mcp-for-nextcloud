<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Collectives;

use OCA\Mcp\Access\FileTypes\{FileTypeGuard, FileWritePolicy};
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Collectives\Integration\PageAttachments;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, AttachmentFiles, CommonMessages, FileNameTaken, LockAwareWrite, NewFileDestination};
use OCP\Files\{IFilenameValidator, Node};
use OCP\{IAppConfig, IConfig, IDBConnection, IUser, IUserSession};
use PHPUnit\Framework\TestCase;

/**
 * The attachment ports of one test over the {@see CollectivesScene} tree: the real page destination in front of doubles
 * of the Files source and of the protected creation, whose failures a test switches on by attachment name.
 */
final class AttachmentRig {
	/** @var list<string> source paths that answer "not found" now */
	public array $unreadable = [];
	/** @var array<string, \Throwable|array<string, mixed>> what the creation of a name throws or answers instead of writing */
	public array $outcomes = [];
	/** @var list<string> names whose creation reached the protected destination, in order */
	public array $written = [];
	/** @var (\Closure(string): void)|null runs after the bytes of a source were read, with its path */
	public ?\Closure $afterRead = null;
	/** @var (\Closure(int): void)|null runs at each look at the destination after a source was read, counted from 1 for every source */
	public ?\Closure $onLook = null;
	/** What every look at a source ends in instead of its facts. */
	public ?\Throwable $sourceFailure = null;
	/** Looks since the last read; null before the first one, when a plan is still being built. */
	private ?int $looks = null;
	/** Node the Files guard hides, by id. */
	public ?int $hidden = null;
	/** The real page destination. */
	public readonly PageAttachments $attachments;

	/** @param TestCase $test owner of the mocks @param CollectivesRig $rig module that gets these ports */
	public function __construct(TestCase $test, CollectivesRig $rig) {
		$mock = \Closure::bind(fn (string $class): object => $this->createMock($class), $test, TestCase::class);
		$tree = CollectivesScene::$tree;
		$tree->mountPath = CollectivesScene::ROOT;
		$files = $mock(AttachmentFiles::class);
		$files->method('inspect')->willReturnCallback(fn (string $uid, array $paths): array => array_map($this->snapshot(...), $paths));
		$files->method('contents')->willReturnCallback(function (string $uid, array $snapshots, int $limit) use ($tree): array {
			$bytes = [];
			foreach ($snapshots as $snapshot) {
				if ($this->snapshot($snapshot['path']) !== $snapshot || $snapshot['size'] > $limit) {
					throw new ToolFailure(CommonMessages::notFound());
				}
				$bytes[] = $tree->nodes[$tree->root . $snapshot['path']]['content'];
				$this->looks = 0;
				$this->afterRead === null || ($this->afterRead)($snapshot['path']);
			}
			return $bytes;
		});
		$sink = $mock(NewFileDestination::class);
		$sink->method('inspect')->willReturnCallback(static function (string $uid, string $path) use ($tree): array {
			if (isset($tree->nodes[$tree->root . $path])) {
				throw new FileNameTaken(CommonMessages::notFound());
			}
			return [];
		});
		$sink->method('create')->willReturnCallback(function (string $uid, string $path, string $bytes, bool $shared, int $parent) use ($tree): array {
			$absolute = $tree->root . $path;
			TestCase::assertSame($tree->nodes[dirname($absolute)]['id'], $parent);
			TestCase::assertArrayNotHasKey($absolute, $tree->nodes);
			$this->written[] = basename($path);
			$outcome = $this->outcomes[basename($path)] ?? null;
			if ($outcome instanceof \Throwable) {
				throw $outcome;
			}
			if ($outcome !== null) {
				return $outcome;
			}
			$id = $tree->addFile($absolute, $bytes, 'image/png');
			return ['verified' => true, 'fileId' => $id, 'etag' => $tree->nodes[$absolute]['etag']];
		});
		$config = $mock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		$user = $mock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $mock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$visibility = $mock(FilesAccessGuard::class);
		$visibility->method('assertVisible')->willReturnCallback(function (Node $node): void {
			if ($node->getId() === $this->hidden) {
				throw new ToolFailure(CommonMessages::notFound());
			}
		});
		$locks = $mock(LockAwareWrite::class);
		$locks->method('assertWritable')->willReturnCallback(function (): void {
			if ($this->looks !== null) {
				$this->looks++;
				$this->onLook === null || ($this->onLook)($this->looks);
			}
		});
		$rig->bind(AttachmentFiles::class, $files);
		$this->attachments = new PageAttachments(new ActorRoot($tree->filesystemRoot(), $session), $visibility,
			new FileTypeGuard(new FileWritePolicy($mock(IAppConfig::class), $mock(IDBConnection::class))), $mock(IFilenameValidator::class),
			$sink, $config, $tree->locking, $locks);
		$rig->bind(PageAttachments::class, $this->attachments);
	}

	/** @param int $count how many @return list<array{source_path:string}> new images of alice, as the tool takes them */
	public function photos(int $count): array {
		$tree = CollectivesScene::$tree;
		$files = [];
		for ($i = 1; $i <= $count; $i++) {
			$tree->addFile($tree->root . '/Photos/photo-' . $i . '.png', 'image ' . $i, 'image/png');
			$files[] = ['source_path' => '/Photos/photo-' . $i . '.png'];
		}
		return $files;
	}

	/** @param string $path actor-relative source @return array<string, mixed> its facts now */
	private function snapshot(string $path): array {
		if ($this->sourceFailure !== null) {
			throw $this->sourceFailure;
		}
		$tree = CollectivesScene::$tree;
		$node = $tree->nodes[$tree->root . $path] ?? null;
		if ($node === null || in_array($path, $this->unreadable, true)) {
			throw new ToolFailure(CommonMessages::notFound());
		}
		return ['path' => $path, 'name' => basename($path), 'fileId' => $node['id'], 'etag' => $node['etag'],
			'size' => strlen($node['content']), 'mime' => $node['mime']];
	}
}
