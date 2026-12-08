<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Integration;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Access\ResourceScope\Identity\TalkTokenIdentity;
use OCA\Mcp\Access\ResourceScope\NativeTalkConversations;
use OCA\Mcp\Modules\Talk\Reading\RoomCandidates;
use OCA\Talk\Exceptions\ParticipantNotFoundException;
use OCP\Files\Node;

/** Pure native selectable collections. Registration must supply NativeRoomCandidates, never the scoped tool source. */
final class TalkScopeResources implements NativeTalkConversations {
	/**
	 * @param RoomCandidates $native raw unscoped native candidates for the target user
	 * @param TalkServices $services target-user native participant and file access
	 * @param UnreadRoomView $names stored names without native name maintenance
	 */
	public function __construct(private RoomCandidates $native, private TalkServices $services, private UnreadRoomView $names) {}
	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		if ($parent !== null) throw new InvalidArgumentException('Invalid request');
		return ['items' => array_values($this->byId($uid, $module)), 'parent' => null];
	}
	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$visible = $this->byId($uid, $module);
		return array_values(array_filter($ids, static fn (string $id): bool => !isset($visible[$id])));
	}
	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array { return array_intersect_key($this->byId($uid, $module), array_flip($ids)); }
	/** @param string $uid target user @param string $module talk only @return array<string,array{id:string,name:string,path:null,excluded:false}> native names, never content */
	private function byId(string $uid, string $module): array {
		if ($module !== 'talk') throw new InvalidArgumentException('Invalid scope module');
		$rooms = $this->native->forUser($uid);
		$participants = $this->services->participantService($uid);
		$changelog = $this->services->conversationConstants($uid)['changelogType'];
		$items = [];
		foreach ($rooms as $room) {
			$token = (string)$room->getToken();
			if (!(new TalkTokenIdentity())->accepts($token)) throw new \UnexpectedValueException('Invalid native conversation identity');
			try { $participants->getParticipant($room, $uid, false); }
			catch (ParticipantNotFoundException) { continue; }
			if (!$this->fileAccessible($uid, $room)) continue;
			$items[$token] = ['id' => $token, 'name' => $this->names->displayName($room, $uid, $changelog, $participants), 'path' => null, 'excluded' => false];
		}
		return $items;
	}
	/** @param string $uid target account @param object $room native room @return bool native file access only, independent of all MCP policy */
	private function fileAccessible(string $uid, object $room): bool {
		if ((string)$room->getObjectType() !== 'file') return true;
		$id = (string)$room->getObjectId();
		if (!(new DecimalIdentity())->accepts($id)) return false;
		$node = $this->services->filesUtil($uid)->getAnyNodeOfFileAccessibleByUser($id, $uid);
		return $node instanceof Node && $node->isReadable();
	}
}
