<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\Files\Node;
use OCP\ITagManager;
use OCP\Share\IManager;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/** Reads actor-visible metadata without treating an unavailable native API as an empty result. */
final class CrossStorageMetadata {
	/**
	 * @param IAppManager $apps per-user native app enablement
	 * @param ICommentsManager $comments native comments counts
	 * @param ITagManager $favorites actor's personal tags factory
	 * @param ISystemTagManager $tags native tag visibility flags
	 * @param ISystemTagObjectMapper $relations tag relations of the inspected node
	 * @param IManager $shares native sharing providers
	 */
	public function __construct(
		private readonly IAppManager $apps,
		private readonly ICommentsManager $comments,
		private readonly ITagManager $favorites,
		private readonly ISystemTagManager $tags,
		private readonly ISystemTagObjectMapper $relations,
		private readonly IManager $shares,
	) {
	}

	/**
	 * Counts concern this node only, never descendants or another user's private metadata.
	 *
	 * @param Node $node visible source or destination
	 * @param string $actor authenticated actor
	 * @return array{comments:?int,visibleTags:?int,favorite:?bool,sharesByActor:?int}
	 */
	public function snapshot(Node $node, string $actor): array {
		$id = (string)$node->getId();
		return [
			'comments' => $this->read(fn (): ?int => $this->apps->isEnabledForUser('comments', $actor)
				? (int)$this->comments->getNumberOfCommentsForObject('files', $id) : null),
			'visibleTags' => $this->read(fn (): ?int => $this->tagCount($id, $actor)),
			'favorite' => $this->read(function () use ($id, $actor): ?bool {
				$ids = $this->favorites->load('files', [], false, $actor)?->getFavorites();
				return is_array($ids) ? in_array($id, array_map('strval', $ids), true) : null;
			}),
			'sharesByActor' => $this->read(fn (): ?int => $this->shareCount($node, $actor)),
		];
	}

	/** @param string $id node ID @param string $actor authenticated actor @return int|null user-visible tag count */
	private function tagCount(string $id, string $actor): ?int {
		if (!$this->apps->isEnabledForUser('systemtags', $actor)) {
			return null;
		}
		$ids = $this->relations->getTagIdsForObjects([$id], 'files');
		$tags = ($ids[$id] ?? []) === [] ? [] : $this->tags->getTagsByIds($ids[$id]);
		return count(array_filter($tags, static fn ($tag): bool => $tag->isUserVisible()));
	}

	/**
	 * The same user/group/link/room types listed by files_list_shares, with no paging truncation.
	 * @param Node $node visible node
	 * @param string $actor authenticated share initiator
	 * @return int|null count, unknown when sharing is off or a provider is unavailable
	 */
	private function shareCount(Node $node, string $actor): ?int {
		if (!$this->apps->isEnabledForUser('files_sharing', $actor)) {
			return null;
		}
		$total = 0;
		foreach (\OCA\Mcp\Modules\Files\Sharing\ShareAccess::LISTED_TYPES as $type) {
			try {
				$total += count($this->shares->getSharesBy($actor, $type, $node, false, -1, 0, true));
			} catch (\Exception $e) {
				// Match ShareAccess: a missing Talk provider means no room shares.
				if ($type !== \OCP\Share\IShare::TYPE_ROOM) {
					throw $e;
				}
			}
		}
		return $total;
	}

	/** @param callable():mixed $read one native metadata query @return mixed value or null when unavailable */
	private function read(callable $read): mixed {
		try {
			return $read();
		} catch (\Throwable) {
			return null;
		}
	}
}
