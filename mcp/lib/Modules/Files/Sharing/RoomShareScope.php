<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Sharing;

use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCP\Share\IShare;

/** Entire room-share references are omitted before Files lists count, page or name their recipients. */
final class RoomShareScope {
	/** @param TalkObjectScope $talk current operation's Talk object boundary */
	public function __construct(private TalkObjectScope $talk) {}
	/** @param string $actor authenticated share owner @param IShare $share native share before formatting @return bool whether the share may contribute to a list */
	public function allows(string $actor, IShare $share): bool {
		return $share->getShareType() !== IShare::TYPE_ROOM || $this->talk->allows($actor, 'room', (string)$share->getSharedWith());
	}
}
