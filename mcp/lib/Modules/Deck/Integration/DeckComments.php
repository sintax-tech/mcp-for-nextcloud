<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\AppInfo\Application;
use OCA\Deck\NotFoundException;
use OCA\Deck\Service\CommentService;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException as CommentNotFoundException;
use OCP\ISession;
use Psr\Container\ContainerInterface;
use UnexpectedValueException;

/** Comments on an already admitted Deck card, with native parsing and a single native write. */
final class DeckComments {
	private DeckServiceContext $services;

	/** @param ContainerInterface $container Optional Deck services, resolved only inside an admitted call.
	 * @param ISession $session Session that supplies the native comment author. */
	public function __construct(ContainerInterface $container, ISession $session) {
		$this->services = new DeckServiceContext($container, $session);
	}

	/** @param string $actor Authenticated account.
	 * @param int $cardId Admitted card.
	 * @param int $limit Number of comments to emit.
	 * @param int $offset Number of comments to skip in the same stable order.
	 * @return array{comments:list<array<string,mixed>>,next_offset:?int} Page, newest timestamp and then greatest ID first. */
	public function page(string $actor, int $cardId, int $limit, int $offset): array {
		$this->services->assertUser($actor);
		$manager = $this->manager();
		$nextOffset = $offset + $limit;
		$cursor = 0;
		while ($offset > 0) {
			$size = min($offset, 200);
			$skipped = $this->batch($manager, $cardId, $cursor, $size);
			if (count($skipped) < $size) {
				return ['comments' => [], 'next_offset' => null];
			}
			$cursor = (int)$skipped[$size - 1]->getId();
			$offset -= $size;
		}
		$rows = $this->batch($manager, $cardId, $cursor, $limit + 1);
		return [
			'comments' => array_map(fn (IComment $comment): array => $this->project($manager, $comment, $cardId), array_slice($rows, 0, $limit)),
			'next_offset' => count($rows) > $limit ? $nextOffset : null,
		];
	}

	/** @param string $actor Authenticated account.
	 * @param int $cardId Admitted card.
	 * @param string $message Exact message to submit.
	 * @return list<array{type:string,id:string}> Mentions returned by Nextcloud's parser; creation here is in memory only. */
	public function mentions(string $actor, int $cardId, string $message): array {
		$this->services->assertUser($actor);
		return $this->manager()->create('users', $actor, Application::COMMENT_ENTITY_TYPE, (string)$cardId)
			->setMessage($message)->getMentions();
	}

	/** @param string $actor Authenticated account.
	 * @param int $cardId Admitted card.
	 * @param int $replyTo Existing parent ID, or 0 for a root.
	 * @return void Refuses missing and foreign parents identically. */
	public function requireParent(string $actor, int $cardId, int $replyTo): void {
		if ($replyTo === 0) {
			return;
		}
		$this->services->bindUser($actor);
		try {
			$this->native()->getFormatted($cardId, $replyTo);
		} catch (NotFoundException) {
			throw new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden());
		}
	}

	/** @param string $actor Authenticated account.
	 * @param int $cardId Admitted card.
	 * @param string $message Exact approved text.
	 * @param int $replyTo Approved parent ID, or 0 for a root.
	 * @return int Identity returned by the one native write attempt. */
	public function create(string $actor, int $cardId, string $message, int $replyTo): int {
		$this->services->bindUser($actor);
		$id = $this->native()->create($cardId, $message, $replyTo)->getData()['id'] ?? 0;
		if (!is_int($id) || $id < 1) {
			throw new UnexpectedValueException('Deck returned no comment identity');
		}
		return $id;
	}

	/** @param string $actor Authenticated account.
	 * @param int $cardId Freshly admitted card.
	 * @param int $id Identity returned by create().
	 * @param string $message Exact approved message.
	 * @param int $replyTo Approved parent ID, or 0 for a root.
	 * @return array<string,mixed> Verified, neutralized receipt. */
	public function verify(string $actor, int $cardId, int $id, string $message, int $replyTo): array {
		$this->services->bindUser($actor);
		$manager = $this->manager();
		// The cursor query reloads the row from storage even when the manager cached it while updating its parent.
		$read = $this->batch($manager, $cardId, $id, 1, true)[0] ?? null;
		if ($read === null || (int)$read->getId() !== $id || $read->getActorType() !== 'users'
			|| $read->getActorId() !== $actor || $read->getMessage() !== $message || (int)$read->getParentId() !== $replyTo) {
			throw new UnexpectedValueException('The stored comment does not match the approved publication');
		}
		$formatted = $this->native()->getFormatted($cardId, $id);
		return $this->project($manager, $read, $cardId, $formatted['actorDisplayName'], $formatted['mentions']);
	}

	/** @return ICommentsManager Public Nextcloud API used by the Deck service itself. */
	private function manager(): ICommentsManager {
		return $this->services->get(ICommentsManager::class);
	}

	/** @return CommentService Lazily resolved native Deck service. */
	private function native(): CommentService {
		return $this->services->get(CommentService::class);
	}

	/** @param ICommentsManager $manager Public comments manager.
	 * @param int $cardId Admitted card.
	 * @param int $cursor Starting ID, or 0 for the newest comment.
	 * @param int $size Maximum rows to retrieve.
	 * @param bool $includeCursor Whether to return the cursor row itself.
	 * @return list<IComment> Only comments of this exact Deck card. */
	private function batch(ICommentsManager $manager, int $cardId, int $cursor, int $size, bool $includeCursor = false): array {
		$rows = $manager->getCommentsWithVerbForObjectSinceComment(
			Application::COMMENT_ENTITY_TYPE, (string)$cardId, ['comment'], $cursor, 'desc', $size, $includeCursor,
		);
		foreach ($rows as $row) {
			if (!$this->belongs($row, $cardId) || (int)$row->getId() < 1 || (!$includeCursor && (int)$row->getId() === $cursor)) {
				throw new UnexpectedValueException('The native comment page does not match the admitted card or cursor');
			}
		}
		return $rows;
	}

	/** @param ICommentsManager $manager Supplies parent lookup.
	 * @param IComment $comment Comment admitted by batch().
	 * @param int $cardId Admitted card.
	 * @param ?string $authorName Display name from the native Deck receipt, when available.
	 * @param ?array<array{mentionId:string,mentionType:string,mentionDisplayName:string}> $mentions Deck receipt metadata, when available.
	 * @return array<string,mixed> Whitelisted comment fields. Foreign or deleted parents expose no information. */
	private function project(ICommentsManager $manager, IComment $comment, int $cardId, ?string $authorName = null, ?array $mentions = null): array {
		$parent = null;
		if ((int)$comment->getParentId() > 0) {
			try {
				$parent = $manager->get($comment->getParentId());
			} catch (CommentNotFoundException) {
				// A reply remains visible when its parent was deleted.
			}
		}
		return [
			'id' => (int)$comment->getId(),
			'author' => [
				'id' => $comment->getActorId(),
				'type' => $comment->getActorType(),
				'display_name' => $authorName ?? $this->services->displayName($comment->getActorId()),
			],
			'created_at' => $comment->getCreationDateTime()->format(\DateTimeInterface::ATOM),
			'message' => $comment->getMessage(),
			'is_reply' => (int)$comment->getParentId() > 0,
			'reply_to' => $parent !== null && $this->belongs($parent, $cardId) ? (int)$parent->getId() : null,
			'mentions' => $mentions === null
				? $comment->getMentions()
				: array_map(static fn (array $mention): array => [
					'type' => $mention['mentionType'], 'id' => $mention['mentionId'], 'display_name' => $mention['mentionDisplayName'],
				], $mentions),
		];
	}

	/** @param IComment $comment Native comment of unknown origin.
	 * @param int $cardId Admitted card.
	 * @return bool Whether the row belongs to this card's comment collection. */
	private function belongs(IComment $comment, int $cardId): bool {
		return $comment->getObjectType() === Application::COMMENT_ENTITY_TYPE && $comment->getObjectId() === (string)$cardId
			&& $comment->getVerb() === 'comment';
	}
}
