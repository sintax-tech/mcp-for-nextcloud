<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCP\Files\Folder;

/** What one files_search call looks for, and where. */
final class FileSearch {
	/** The name contains the query. */
	public const SUBSTRING = 'substring';
	/** The name starts with the query. */
	public const PREFIX = 'prefix';
	/** The whole name is the query. */
	public const EXACT = 'exact';

	/**
	 * @param string $userId authenticated actor
	 * @param Folder $root the actor's root, which every path of the answer is relative to
	 * @param Folder $scope admitted folder the search runs in, the root itself when the caller gave no path
	 * @param string $path normalized path of the scope
	 * @param string $query text supplied by the caller
	 * @param string $match how a name has to match the query, one of the constants above; the content search ignores it
	 * @param int $limit most entries of the page
	 */
	public function __construct(
		public readonly string $userId,
		public readonly Folder $root,
		public readonly Folder $scope,
		public readonly string $path,
		public readonly string $query,
		public readonly string $match,
		public readonly int $limit,
	) {
	}
}
