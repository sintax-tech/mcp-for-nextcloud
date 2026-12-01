<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Integration;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\Identity\TalkTokenIdentity;
use OCA\Mcp\Access\ResourceScope\TalkObjectScope;
use OCA\Mcp\Modules\Talk\Checking\ConversationScope;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Failures\TalkUnavailableException;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;

/** Raw producer identities from the two pinned Talk releases; no formatter or historical-name read. */
final class TalkObjects implements TalkObjectScope {
	/** Producers whose raw object id is the public room token, proven in 24.0.6 and 25.0.6. */
	private const TYPES = ['room', 'chat', 'call', 'reminder', 'recording', 'recording_information'];
	/**
	 * @param ConversationScope $scope operation policy
	 * @param ConversationResolver $rooms effective scoped native read boundary, including file-room ACL
	 * @param GrantPolicy $grants independent source grant
	 * @param GuestRestrictions $guests per-user optional app boundary
	 * @param TalkServices $services per-user native enablement
	 */
	public function __construct(private ConversationScope $scope, private ConversationResolver $rooms, private GrantPolicy $grants, private GuestRestrictions $guests, private TalkServices $services) {}
	/** {@inheritDoc} */
	public function allows(string $actor, string $type, string $id): bool {
		if (!$this->scope->restricted($actor)) return true;
		if (!in_array($type, self::TYPES, true) || !(new TalkTokenIdentity())->accepts($id) || !$this->scope->allows($actor, $id)) return false;
		if (!$this->grants->granted($actor, 'talk', 'read') || !$this->guests->allowsApp($actor, 'spreed') || !$this->services->isEnabledFor($actor)) return false;
		try { return $this->rooms->resolveForReading($actor, $id)->token() === $id; }
		catch (ConversationAccessException) { return false; }
		catch (TalkUnavailableException $error) { throw new PolicyUnavailable('Resource scope unavailable', previous: $error); }
	}
}
