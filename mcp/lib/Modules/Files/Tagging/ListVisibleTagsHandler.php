<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Tagging;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use RuntimeException;

/**
 * One page of the instance's user-visible system tags, as the native catalog keeps them, without the MCP exclusion tags.
 *
 * The catalog is ISystemTagManager::getAllTags(true): only tags whose native visibility is on, for administrators too,
 * in the native order (name). The tags the administrator selected to hide files from MCP are removed before the page
 * is cut, so neither they nor their number can be told from the answer; the page says only where the next one starts.
 * can_assign is the native canUserAssignTag of the actor. An exclusion selection that cannot be read, an unknown actor
 * or a failing catalog fails the call: nothing is listed then. Tags are never created, renamed or deleted here.
 */
final class ListVisibleTagsHandler {
	/** Page size when the caller gives none. */
	public const DEFAULT_LIMIT = 100;
	/** Largest page a call may ask for. */
	public const MAX_LIMIT = 500;

	/**
	 * @param ISystemTagManager $tags native tag catalog and assignment permission
	 * @param IUserManager $users the actor's account, for the native permission check
	 * @param FilesAccessGuard $guard source of the MCP exclusion tag IDs and of their readability
	 */
	public function __construct(
		private ISystemTagManager $tags,
		private IUserManager $users,
		private FilesAccessGuard $guard,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments: optional limit and offset
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the page: order, offset, limit, next_offset and the tags
	 * @throws PolicyUnavailable when the MCP exclusion selection cannot be read
	 * @throws RuntimeException when the actor's account cannot be resolved
	 */
	public function handle(array $arguments, string $userId): array {
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$offset = (int)($arguments['offset'] ?? 0);
		$user = $this->users->get($userId) ?? throw new RuntimeException('Unknown actor');
		$hidden = $this->guard->getHiddenTagIds();
		if (!$this->guard->isConfigurationValid()) {
			throw new PolicyUnavailable('Cannot read the exclusion tags');
		}
		$visible = array_values(array_filter($this->tags->getAllTags(true),
			static fn (ISystemTag $tag): bool => $tag->isUserVisible() && !in_array((string)$tag->getId(), $hidden, true)));
		$page = array_slice($visible, $offset, $limit);
		return ToolResult::json([
			'order' => 'name',
			'offset' => $offset,
			'limit' => $limit,
			'next_offset' => $offset + $limit < count($visible) ? $offset + $limit : null,
			'tags' => array_map(fn (ISystemTag $tag): array => FileTagList::display([
				'id' => (string)$tag->getId(),
				'name' => $tag->getName(),
				'user_visible' => true,
				'user_assignable' => $tag->isUserAssignable(),
				'can_assign' => $this->tags->canUserAssignTag($tag, $user),
			]), $page),
		]);
	}
}
