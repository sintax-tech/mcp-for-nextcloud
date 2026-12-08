<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Talk\Locating;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IURLGenerator;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use Throwable;

/**
 * The file a listed Talk room is bound to, for the room projections the actor already sees (the conversation and
 * unread listings). Talk stores it as objectType 'file' and objectId; the id is resolved in the actor's own tree and
 * shown only when the actor also holds files.read and every alias passes the Files gate. Otherwise, or when anything
 * cannot be resolved, the projection simply carries no file: nothing tells a refused file apart from a missing one,
 * and no link is made up.
 */
final class FileRoomReference {
	/** The native Files viewer route of a file id (Activity references use the same one). */
	private const FILE_ROUTE = 'files.viewcontroller.showFile';

	/**
	 * @param TalkServices $talkServices the object type of file rooms
	 * @param FileAdmission $admission files.read, Guests and a readable Files scope
	 * @param FileAliases $files the file id in the actor's tree, every alias checked
	 * @param IURLGenerator $urls the native Files link of the file
	 */
	public function __construct(
		private TalkServices $talkServices,
		private FileAdmission $admission,
		private FileAliases $files,
		private IURLGenerator $urls,
	) {
	}

	/**
	 * The file entry of one room projection.
	 *
	 * @param object $room native room the actor takes part in
	 * @param string $userId authenticated actor
	 * @return array{file?: array{fileId:int, name:string, path:string, link:string}} empty unless the room is a file
	 *     room whose file the actor may see
	 * @throws PolicyUnavailable when the grant or the Files scope cannot be read for a file room
	 */
	public function project(object $room, string $userId): array {
		try {
			if ((string)$room->getObjectType() !== $this->talkServices->fileObjectType($userId)) {
				return [];
			}
			$objectId = (string)$room->getObjectId();
		} catch (Throwable) {
			return [];
		}
		if (preg_match('/^[1-9]\d{0,18}$/', $objectId) !== 1 || !$this->admission->allows($userId)) {
			return [];
		}
		$file = $this->files->byId($userId, (int)$objectId);
		if ($file === null) {
			return [];
		}
		try {
			$link = $this->urls->linkToRouteAbsolute(self::FILE_ROUTE, ['fileid' => $file->id]);
		} catch (Throwable) {
			return [];
		}
		return ['file' => [...$file->toArray(), 'link' => $link]];
	}
}
