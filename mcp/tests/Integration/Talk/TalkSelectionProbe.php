<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use OCP\{Files\IRootFolder, Server};

/** Failure-only native diagnostics: never called before the first refused scope selection and never retries it. */
final class TalkSelectionProbe {
	/** @param string $uid Owned synthetic actor. @param int $file Owned file id. @param string $token Owned room. @return array<string,mixed> Native reachability, without credentials or content. */
	public static function read(string $uid, int $file, string $token): array {
		$out = [];
		foreach ([
			'rooms' => static fn () => array_map(static fn ($room) => ['id' => $room->getId(), 'token' => $room->getToken(), 'type' => $room->getObjectType(), 'object' => $room->getObjectId()], Server::get(\OCA\Talk\Manager::class)->getRoomsForUser($uid)),
			'participant' => static fn () => Server::get(\OCA\Talk\Service\ParticipantService::class)->getParticipant(Server::get(\OCA\Talk\Manager::class)->getRoomByToken($token), $uid, false) !== null,
			'nodes' => static fn () => array_map(static fn ($node) => ['id' => $node->getId(), 'path' => $node->getPath(), 'permissions' => $node->getPermissions(), 'readable' => $node->isReadable()], Server::get(IRootFolder::class)->getUserFolder($uid)->getById($file)),
			'fileUtil' => static fn () => Server::get(\OCA\Talk\Files\Util::class)->getAnyNodeOfFileAccessibleByUser((string)$file, $uid)?->isReadable(),
			'candidates' => static fn () => Server::get(\OCA\Mcp\Modules\Talk\Integration\TalkScopeResources::class)->candidates($uid, 'talk', null),
		] as $name => $read) {
			try { $out[$name] = $read(); } catch (\Throwable $error) { $out[$name] = ['error' => $error::class, 'code' => $error->getCode()]; }
		}
		return $out;
	}
}
