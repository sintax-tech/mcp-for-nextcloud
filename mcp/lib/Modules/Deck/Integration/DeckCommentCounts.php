<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\AppInfo\Application;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\Comments\ICommentsManager;
use Psr\Container\ContainerInterface;
use Throwable;

/** Optional count of readable comments for cards already admitted by the Deck gateway. */
final class DeckCommentCounts {
	public const MAX_CARDS = 10;

	/** @param ContainerInterface $container Lazy access to grants and the native Comments API. */
	public function __construct(private ContainerInterface $container) {}

	/** @param string $actor Authenticated caller.
	 * @param list<int> $ids Already admitted card IDs.
	 * @return array<int,int> Counts for those IDs only, or an empty map when unavailable. */
	public function forCards(string $actor, array $ids): array {
		if ($ids === [] || count($ids) > self::MAX_CARDS) {
			return [];
		}
		try {
			if (!$this->container->get(GrantPolicy::class)->granted($actor, 'deck', 'comments.read')) {
				return [];
			}
			$manager = $this->container->get(ICommentsManager::class);
			$counts = $manager->getNumberOfCommentsForObjects(Application::COMMENT_ENTITY_TYPE, array_map('strval', $ids), null, 'comment');
			$allowed = [];
			foreach ($ids as $id) {
				$count = $counts[$id] ?? 0;
				if (is_numeric($count) && (int)$count >= 0) {
					$allowed[$id] = (int)$count;
				}
			}
			return $allowed;
		} catch (Throwable) {
			return [];
		}
	}
}
