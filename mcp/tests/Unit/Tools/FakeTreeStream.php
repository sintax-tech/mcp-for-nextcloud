<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools;

use OCP\Files\NotPermittedException;

/**
 * PHP stream wrapper (`mcpfaketree://`) backing FakeTree::storage()->fopen(..., 'w') so ExclusiveFileCreation writes
 * real PHP streams through FakeTree while honoring all existing FakeTree test hooks (afterCreate, beforeWrite,
 * failWrite, writeFailure, afterWrite).
 */
final class FakeTreeStream {
	/** @var resource|null Stream context required by PHP 8.2+. */
	public $context;
	/** @var array<int, FakeTree> Active FakeTree instances indexed by spl_object_id(). */
	private static array $trees = [];

	private ?FakeTree $tree = null;
	private string $path = '';
	private bool $wrote = false;
	private bool $failed = false;

	/** Registers the wrapper once and opens a write stream against the given FakeTree absolute path. @return resource|false */
	public static function open(FakeTree $tree, string $absPath) {
		if (!in_array('mcpfaketree', stream_get_wrappers(), true)) {
			stream_wrapper_register('mcpfaketree', self::class);
		}
		$id = spl_object_id($tree);
		self::$trees[$id] = $tree;
		return fopen('mcpfaketree://' . $id . '/' . rawurlencode($absPath), 'w');
	}

	public function stream_open(string $url, string $mode, int $options, ?string &$openedPath): bool {
		$rest = substr($url, strlen('mcpfaketree://'));
		$slash = strpos($rest, '/');
		if ($slash === false) {
			return false;
		}
		$id = (int)substr($rest, 0, $slash);
		$tree = self::$trees[$id] ?? null;
		if ($tree === null) {
			return false;
		}
		$this->tree = $tree;
		$this->path = rawurldecode(substr($rest, $slash + 1));
		$tree->ops[] = 'create ' . $this->path;
		$tree->addFile($this->path, '', 'text/markdown');
		if ($tree->afterCreate !== null) {
			($tree->afterCreate)($this->path);
		}
		return true;
	}

	public function stream_write(string $data): int {
		if ($this->tree === null || $data === '') {
			return 0;
		}
		$tree = $this->tree;
		if (!$this->wrote) {
			$tree->ops[] = 'write ' . $this->path;
		}
		if ($tree->beforeWrite !== null) {
			($tree->beforeWrite)($this->path, $data);
		}
		if ($tree->failWrite) {
			$this->failed = true;
			throw new NotPermittedException();
		}
		if ($tree->writeFailure !== null) {
			$this->failed = true;
			throw $tree->writeFailure;
		}
		if ($tree->shortWrite) {
			$this->failed = true;
			return 0;
		}
		$tree->nodes[$this->path]['content'] .= $data;
		if (!$this->wrote) {
			$tree->nodes[$this->path]['etag'] .= '+';
			$this->wrote = true;
		}
		return strlen($data);
	}

	public function stream_close(): void {
		if ($this->tree !== null && $this->wrote && !$this->failed && $this->tree->afterWrite !== null) {
			($this->tree->afterWrite)($this->path);
		}
	}

	public function stream_stat(): array {
		return ['size' => strlen($this->tree->nodes[$this->path]['content'] ?? '')];
	}
}
