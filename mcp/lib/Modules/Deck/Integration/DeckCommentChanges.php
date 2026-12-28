<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\AppInfo\Application;
use OCA\Deck\Service\CommentService;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use OCP\ISession;
use Psr\Container\ContainerInterface;
use UnexpectedValueException;

/** Changes only the caller's own comment on a card already admitted by the scoped gateway. */
final class DeckCommentChanges {
	private DeckServiceContext $services;

	/** @param ContainerInterface $container Lazily resolves the optional Deck service.
	 * @param ISession $session Session that supplies the native author. */
	public function __construct(ContainerInterface $container, ISession $session) {
		$this->services = new DeckServiceContext($container, $session);
	}

	/** @param string $actor Authenticated actor.
	 * @param int $cardId Admitted card identity.
	 * @param int $commentId Requested comment identity.
	 * @return array{message:string,parent_id:int} Exact text and parent of the caller's comment. */
	public function snapshot(string $actor, int $cardId, int $commentId): array {
		$this->services->bindUser($actor);
		try {
			$row = $this->manager()->get((string)$commentId);
			if ($row->getId() === (string)$commentId && $row->getObjectType() === Application::COMMENT_ENTITY_TYPE
				&& $row->getObjectId() === (string)$cardId && $row->getVerb() === 'comment'
				&& $row->getActorType() === 'users' && $row->getActorId() === $actor) {
				return ['message' => $row->getMessage(), 'parent_id' => (int)$row->getParentId()];
			}
		} catch (NotFoundException) {
			// Use the same refusal for every ineligible comment.
		}
		throw new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden());
	}

	/** @param string $actor Authenticated actor.
	 * @param int $cardId Admitted card identity.
	 * @param int $commentId Owned comment identity.
	 * @param string|null $message New text, or null to delete.
	 * @return void Attempts the native change once under the bound actor. */
	public function change(string $actor, int $cardId, int $commentId, ?string $message): void {
		$this->services->bindUser($actor);
		/** @var CommentService $native */
		$native = $this->services->get(CommentService::class);
		if ($message === null) {
			$native->delete($cardId, $commentId);
		} else {
			$native->update($cardId, $commentId, $message);
		}
	}

	/** @param int $commentId Original comment identity.
	 * @return void Verifies the native manager no longer finds the deleted identity. */
	public function verifyDeleted(int $commentId): void {
		try {
			$this->manager()->get((string)$commentId);
		} catch (NotFoundException) {
			return;
		}
		throw new UnexpectedValueException('The deleted comment is still present');
	}

	/** @param int $parentId Parent identity from a verified reply.
	 * @return bool Whether the original comment no longer exists. */
	public function parentMissing(int $parentId): bool {
		try {
			$this->manager()->get((string)$parentId);
		} catch (NotFoundException) {
			return true;
		}
		return false;
	}

	/** @return ICommentsManager Public Nextcloud API used by the Deck service itself. */
	private function manager(): ICommentsManager {
		return $this->services->get(ICommentsManager::class);
	}
}
