<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\News;

/**
 * Untyped native News V2 service and entity calls plus reviewed trailing parameters and scanner name-clash exclusions.
 */
final class NewsApiUsage {
	/** Static constant holder only. */
	private function __construct() {
	}

	/**
	 * Positional calls made through `$this->container->get(...)` and returned native entities.
	 *
	 * @var array<string, list<string>>
	 */
	public const POSITIONAL = [
		'OCA\\News\\Service\\FolderServiceV2::findAllForUser' => ['userId'],
		'OCA\\News\\Service\\FeedServiceV2::findAllForUser' => ['userId'],
		'OCA\\News\\Service\\ItemServiceV2::findAllWithFilters' => ['userId', 'type', 'limit', 'offset', 'oldestFirst'],
		'OCA\\News\\Service\\ItemServiceV2::findAllInFeedWithFilters' => ['userId', 'feedId', 'limit', 'offset', 'hideRead', 'oldestFirst'],
		'OCA\\News\\Service\\ItemServiceV2::findAllInFolderWithFilters' => ['userId', 'folderId', 'limit', 'offset', 'hideRead', 'oldestFirst'],
		'OCA\\News\\Service\\ItemServiceV2::newest' => ['userId'],
		'OCA\\News\\Service\\ItemServiceV2::find' => ['userId', 'id'],
		'OCA\\News\\Db\\Folder::getId' => [],
		'OCA\\News\\Db\\Folder::getName' => [],
		'OCA\\News\\Db\\Folder::getParentId' => [],
		'OCA\\News\\Db\\Folder::getOpened' => [],
		'OCA\\News\\Db\\Feed::getId' => [],
		'OCA\\News\\Db\\Feed::getTitle' => [],
		'OCA\\News\\Db\\Feed::getUrl' => [],
		'OCA\\News\\Db\\Feed::getLink' => [],
		'OCA\\News\\Db\\Feed::getFolderId' => [],
		'OCA\\News\\Db\\Feed::getUnreadCount' => [],
		'OCA\\News\\Db\\Feed::getOrdering' => [],
		'OCA\\News\\Db\\Feed::getPinned' => [],
		'OCA\\News\\Db\\Feed::getUpdateErrorCount' => [],
		'OCA\\News\\Db\\Item::getId' => [],
		'OCA\\News\\Db\\Item::getFeedId' => [],
		'OCA\\News\\Db\\Item::getTitle' => [],
		'OCA\\News\\Db\\Item::getAuthor' => [],
		'OCA\\News\\Db\\Item::getPubDate' => [],
		'OCA\\News\\Db\\Item::getUrl' => [],
		'OCA\\News\\Db\\Item::isUnread' => [],
		'OCA\\News\\Db\\Item::isStarred' => [],
		'OCA\\News\\Db\\Item::getBody' => [],
	];

	/**
	 * Reviewed optional trailing parameters omitted by NewsGateway.
	 *
	 * @var array<string, array<string, string>>
	 */
	public const REVIEWED_TRAILING = [
		'OCA\\News\\Service\\FolderServiceV2::findAllForUser' => [
			'params' => '[]: NewsGateway loads all active folders owned by the user and handles ordering in Reading',
		],
		'OCA\\News\\Service\\FeedServiceV2::findAllForUser' => [
			'params' => '[]: NewsGateway loads all active feeds owned by the user so unreadCount and folderId stay consistent',
		],
		'OCA\\News\\Service\\ItemServiceV2::findAllWithFilters' => [
			'search' => '[]: NewsGateway does not send text search terms',
			'id' => '0: no feed restriction unless the gateway explicitly passes a feed ID together with STARRED',
		],
		'OCA\\News\\Service\\ItemServiceV2::findAllInFeedWithFilters' => ['search' => '[]: NewsGateway does not send text search terms'],
		'OCA\\News\\Service\\ItemServiceV2::findAllInFolderWithFilters' => ['search' => '[]: NewsGateway does not send text search terms'],
	];

	/**
	 * Method names lib/ calls on other classes that happen to collide with News service or entity members.
	 *
	 * @var array<string, string>
	 */
	public const NAME_CLASHES = [];
}
