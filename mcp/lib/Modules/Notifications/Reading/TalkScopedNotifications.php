<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Notifications\Reading;

use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCP\Notification\INotification;

/** Composable Talk filter before projection, visible counting and one-id dismissal metadata. */
final class TalkScopedNotifications {
	/** @param TalkObjectScope $talk current operation's Talk object admission */
	public function __construct(private TalkObjectScope $talk) {}
	/** @param string $actor authenticated inbox owner @param INotification $row owned raw notification @return bool admission before metadata or effects */
	public function allows(string $actor, INotification $row): bool {
		return $row->getApp() !== 'spreed' || $this->talk->allows($actor, $row->getObjectType(), $row->getObjectId());
	}
	/**
	 * @param string $actor authenticated inbox owner
	 * @param array<int,INotification> $rows already shape/ownership-validated raw rows
	 * @param int $limit existing requested page bound
	 * @param callable(int,INotification):array $project existing opaque metadata projection
	 * @return array{items:list<array>,truncated:bool} only admitted rows contribute to truncation
	 */
	public function project(string $actor, array $rows, int $limit, callable $project): array {
		$items = [];
		foreach ($rows as $id => $row) {
			if ($this->allows($actor, $row)) $items[] = $project($id, $row);
		}
		return ['items' => $items, 'truncated' => count($items) === $limit];
	}
}
