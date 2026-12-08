<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOrder;
use OCP\IUserManager;
use RuntimeException;

/**
 * One window of the native rows of a search by system tag name, in a stable order.
 *
 * It is the query Folder::searchBySystemTag builds (systemtag equal to the name, for the actor), with two additions
 * the native helper lacks: an order by file ID, so a window is the same window on every call, and the folder itself
 * left out in SQL. The native search drops that folder only after LIMIT/OFFSET, so a window holding it would come back
 * short and could not tell the end of the results apart; here a short window always means the end. One file can still
 * come in several rows (QuerySearchHelper joins every tag with the name, invisible ones too for an administrator), so
 * the rows are only candidates.
 */
final class TaggedCandidates {
	/** @param IUserManager $users the actor's account, which the native search query requires */
	public function __construct(private IUserManager $users) {
	}

	/**
	 * @param Folder $folder folder to search in, with its subfolders
	 * @param string $tagName exact name of the resolved tag
	 * @param string $userId actor
	 * @param int $limit rows in the window
	 * @param int $offset first row of the window
	 * @return list<Node> the window's nodes, ordered by file ID; fewer than $limit only at the end of the results
	 * @throws RuntimeException when the actor's account cannot be resolved
	 */
	public function window(Folder $folder, string $tagName, string $userId, int $limit, int $offset): array {
		$user = $this->users->get($userId) ?? throw new RuntimeException('Unknown actor');
		$operation = SearchBinaryOperator::and(
			new SearchComparison('systemtag', ISearchComparison::COMPARE_EQUAL, $tagName),
			new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_NOT, [new SearchComparison('fileid', ISearchComparison::COMPARE_EQUAL, (int)$folder->getId())]),
		);
		$query = new NameSearchQuery($operation, $limit, $user, [new SearchOrder('fileid', ISearchOrder::DIRECTION_ASCENDING)], $offset);
		return array_values($folder->search($query));
	}
}
