<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk\Checking;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Talk\Failures\ConversationAccessException;
use OCA\Mcp\Modules\Talk\Presentation\Messages;

/** Exact room tokens from the operation snapshot; selection never grants native participation. */
final class ConversationScope {
	/** @param GrantPolicy $policy current operation's policy, including unavailable scope */
	public function __construct(private GrantPolicy $policy) {}
	/** @param string $actor authenticated user @return list<string>|null selected tokens, null when unrestricted */
	public function items(string $actor): ?array { return $this->policy->scopeItems($actor, 'talk'); }
	/** @param string $actor authenticated user @return bool whether creation would invent an unselected token */
	public function restricted(string $actor): bool { return $this->items($actor) !== null; }
	/** @param string $actor authenticated user @param string $token exact public identity @return bool scope alone admits the token */
	public function allows(string $actor, string $token): bool {
		$items = $this->items($actor);
		return $items === null || in_array($token, $items, true);
	}
	/** @param string $actor authenticated user @param string $token exact public identity @return void @throws ConversationAccessException generic absence */
	public function require(string $actor, string $token): void {
		if (!$this->allows($actor, $token)) throw new ConversationAccessException(Messages::conversationNotFound());
	}
	/** @param string $actor authenticated user @return void @throws ConversationAccessException no automatic enrollment */
	public function assertMayCreate(string $actor): void {
		if ($this->restricted($actor)) throw new ConversationAccessException(Messages::conversationNotFound());
	}
}
