<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\Acl;
use OCA\Deck\Db\BoardMapper;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCP\ISession;
use Psr\Container\ContainerInterface;

/** The owner and current sharing entries of a board admitted by the scoped Deck gateway. */
final class DeckCommentAudience {
	private DeckServiceContext $services;

	/** @param ContainerInterface $container Resolves the native mapper lazily.
	 * @param ISession $session Session bound by the card's own native admission. */
	public function __construct(ContainerInterface $container, ISession $session) {
		$this->services = new DeckServiceContext($container, $session);
	}

	/** @param string $actor Authenticated account.
	 * @param int $boardId Board returned by the scoped card admission.
	 * @return array{id:int,title:string,owner:string,members:list<array{type:string,id:string}>} Readable board and audience.
	 */
	public function read(string $actor, int $boardId): array {
		$this->services->assertUser($actor);
		/** @var BoardMapper $mapper */
		$mapper = $this->services->get(BoardMapper::class);
		$board = $mapper->find($boardId, false, true);
		$owner = (string)$board->getOwner();
		$acls = $board->getAcl() ?? [];
		$members = ['user:' . $owner => ['type' => 'user', 'id' => $owner]];
		foreach ($acls as $acl) {
			if (!$acl->getPermission(Acl::PERMISSION_READ)) {
				continue;
			}
			$type = match ($acl->getType()) {
				Acl::PERMISSION_TYPE_USER => 'user',
				Acl::PERMISSION_TYPE_GROUP => 'group',
				Acl::PERMISSION_TYPE_CIRCLE => 'team',
				Acl::PERMISSION_TYPE_REMOTE => 'federated_user',
				default => throw new DeckRefusalException(DeckRefusalMessages::errorNotAllowed()),
			};
			$id = $acl->getParticipant();
			$members[$type . ':' . $id] = ['type' => $type, 'id' => $id];
		}
		ksort($members, SORT_STRING);
		return ['id' => $boardId, 'title' => (string)$board->getTitle(), 'owner' => $owner, 'members' => array_values($members)];
	}
}
