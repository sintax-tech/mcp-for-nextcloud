<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Deck;

use OCA\Deck\Service\CommentService;
use OCP\IDBConnection;
use OCP\Server;

/** Observes the exact Deck reader and checks the disposable recipient for native mention notifications. */
final class CardCommentFixture {
	/** @param array<string,mixed> $arguments Disposable fixture card and recipient.
	 * @return array{comments:array,mentionNotifications:int} Independent native observations. */
	public static function observe(array $arguments): array {
		$id = (int)$arguments['cardId'];
		$comments = Server::get(CommentService::class)->list($id)->getData();
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select($query->func()->count('*'))
			->from('notifications')
			->where($query->expr()->eq('app', $query->createNamedParameter('deck')))
			->andWhere($query->expr()->eq('user', $query->createNamedParameter($arguments['recipient'])))
			->andWhere($query->expr()->eq('object_id', $query->createNamedParameter((string)$id)))
			->andWhere($query->expr()->eq('subject', $query->createNamedParameter('card-comment-mentioned')));
		$result = $query->executeQuery();
		try {
			return ['comments' => $comments, 'mentionNotifications' => (int)$result->fetchOne()];
		} finally {
			$result->closeCursor();
		}
	}
}
