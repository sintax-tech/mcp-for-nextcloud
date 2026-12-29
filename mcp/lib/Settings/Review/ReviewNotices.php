<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\Review;

use OCA\Mcp\Access\Grants\Migration\DeckCommentsGrantFold;
use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\FormsSettingsGrantFold;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Settings\ReadActivationNotices;

/**
 * The review notices the admin page shows, one block per stored notice, until the administrator dismisses it
 * (ReviewNoticeController). The words live in templates/admin/review/<id>.php, which turns the stored entries into
 * translated lines; templates/admin/review-notices.php draws every notice the same way. Another notice joins by
 * adding its id to IDS and its template.
 */
final class ReviewNotices {
	/** Notices the page knows, in the order it shows them. */
	public const IDS = [GrantFoldRunner::NOTICE, FilesGrantFold::NOTICE, DeckCommentsGrantFold::NOTICE, FormsSettingsGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\FormsShareGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\DeckShareGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\DeckBoardsGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\FormsLinkGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\TablesDeleteGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\FormsDeleteGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\TablesAppsGrantFold::NOTICE, \OCA\Mcp\Access\Grants\Migration\TablesImportGrantFold::NOTICE, ReadActivationNotices::NOTICE];

	/**
	 * @param ReviewNoticeStore $store stored notices
	 * @param ReadActivationNotices|null $readActivation reconcile native app availability; supplied by the container
	 */
	public function __construct(private ReviewNoticeStore $store, private ?ReadActivationNotices $readActivation = null) {}

	/** @return list<array{id:string, items:list<array<string, mixed>>, total:int}> the notices to show */
	public function forAdmin(): array {
		$this->readActivation?->refresh();
		$out = [];
		foreach (self::IDS as $id) {
			$notice = $this->store->get($id);
			if ($notice !== null) {
				$out[] = ['id' => $id, 'items' => $notice['items'], 'total' => $notice['total']];
			}
		}
		return $out;
	}
}
