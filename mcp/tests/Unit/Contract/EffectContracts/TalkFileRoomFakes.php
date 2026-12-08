<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * The Talk pieces the conversation of a file needs in the effect contract, next to TalkFakes.php: Files\Util over the
 * fake tree, Config without forced passwords, the miss of getRoomByObject and of getParticipant. {@see TalkChat::install()}
 * aliases them.
 */

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCP\Files\FileInfo;
use OCP\Files\Node;

/** `OCA\Talk\Files\Util`: alice's file shared with pedro, without public link. */
final class TalkFakeFilesUtil {
	/** @param FakeTree $tree alice's tree */
	public function __construct(private FakeTree $tree) {
	}

	/**
	 * @param string $fileId file id
	 * @param string $userId account
	 * @return Node|null a regular file of the account's tree with that id
	 */
	public function getAnyNodeOfFileAccessibleByUser(string $fileId, string $userId): ?Node {
		$files = array_filter($this->tree->rootFolder()->getById((int)$fileId), static fn (Node $node): bool => $node->getType() === FileInfo::TYPE_FILE);
		return array_values($files)[0] ?? null;
	}

	/**
	 * @param string $fileId file id
	 * @param string $userId account
	 * @return list<string> the accounts with access
	 */
	public function getUsersWithAccessFile(string $fileId, string $userId): array {
		return ['alice', 'pedro'];
	}

	/**
	 * @param string $fileId file id
	 * @return bool whether a public link reaches it
	 */
	public function canGuestsAccessFile(string $fileId): bool {
		return false;
	}
}

/** `OCA\Talk\Config`: public rooms need no password. */
final class TalkFakeConfig {
	/** @return bool whether public rooms need a password */
	public function isPasswordEnforced(): bool {
		return false;
	}
}

/** `OCA\Talk\Exceptions\RoomNotFoundException`. */
final class TalkFakeRoomNotFound extends \Exception {
}

/** `OCA\Talk\Exceptions\ParticipantNotFoundException`. */
final class TalkFakeParticipantNotFound extends \OutOfBoundsException {
}
