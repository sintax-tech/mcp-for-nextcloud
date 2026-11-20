<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Favoriting;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCA\Mcp\Modules\Files\Reading\VisibleNode;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;

/** Reads a fresh, signed personal-favorite plan after native read ACL and the whole Files admission gate. */
final class SetFavoritePlan {
	/** Public tool bound into the plan fingerprint. */
	public const TOOL = 'files_set_favorite';

	/** @param FilesCallContext $context actor-root admission @param FilesAccessGuard $guard Files gate @param FavoriteSet $favorites actor's own favorites @param PlanState $states signed state */
	public function __construct(private FilesCallContext $context, private FilesAccessGuard $guard,
		private FavoriteSet $favorites, private PlanState $states) {
	}

	/**
	 * UPDATE and confirm_shared do not apply: even on a received share only this actor's personal favorites change.
	 * A new read invalidates the request cache so a confirmation never approves a stale native state.
	 *
	 * @param string $uid actor
	 * @param array<string,mixed> $arguments validated path and explicit desired boolean
	 * @return array{plan:array<string,mixed>,file_id:int,path:string,favorite:bool,now:bool,noop:bool} fresh admitted plan
	 * @throws ToolFailure when the item or current personal state cannot be read
	 */
	public function build(string $uid, array $arguments): array {
		$path = PathGuard::normalize((string)$arguments['path']);
		$favorite = $arguments['favorite'] === true;
		$this->guard->clearCache();
		return $this->context->run($uid, function (Folder $root) use ($uid, $path, $favorite): array {
			$node = VisibleNode::get($root, $path, $this->guard);
			$id = (int)$node->getId();
			$this->favorites->forget($uid);
			$now = $this->favorites->isFavorite($uid, $id);
			if ($now === null) { throw new ToolFailure(FavoriteMessages::unavailable()); }
			$isDir = NodeAccess::isFolder($node);
			$shown = ['file' => $id, 'path' => $path, 'isDir' => $isDir, 'favorite_now' => $now, 'favorite_after' => $favorite];
			$plan = ['action' => self::TOOL, 'path' => $path, 'isDir' => $isDir, 'favorite_now' => $now,
				'favorite_after' => $favorite, 'nothing_to_do' => $now === $favorite, 'personal_only' => true,
				'consequence' => FavoriteMessages::personalOnly(), 'message' => CommonMessages::planNothingChanged(),
				PlanState::ARGUMENT => $this->states->of(self::TOOL, $uid, $shown)];
			return ['plan' => $plan, 'file_id' => $id, 'path' => $path, 'favorite' => $favorite, 'now' => $now, 'noop' => $now === $favorite];
		});
	}
}
