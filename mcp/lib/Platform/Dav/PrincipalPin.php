<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Dav;

use RuntimeException;
use Sabre\DAV\Auth\Plugin;
use Sabre\DAV\Server;

/** Binds an embedded DAV server only to the actor of the current authenticated Nextcloud session. */
final class PrincipalPin {
	/** @param Session $session Native identity read by DAV nodes and scheduling plugins. */
	public function __construct(private Session $session) {}

	/** @param string $actor Explicit MCP actor UID, never inferred from a principal list. @return void Current session belongs to this actor. @throws RuntimeException When absent or different. */
	public function assertActor(string $actor): void {
		if ($actor === '' || $this->session->uid() !== $actor) { throw new RuntimeException('DAV session mismatch'); }
	}

	/** @param Server $server Fresh embedded native server. @param string $actor Explicit authenticated UID. @return void Principal assigned and independently read back. @throws RuntimeException When the session disagrees or the plugin cannot retain the principal. */
	public function pin(Server $server, string $actor): void {
		$this->assertActor($actor);
		$auth = $server->getPlugin('auth');
		if (!$auth instanceof Plugin || !method_exists($auth, 'setCurrentPrincipal')) {
			throw new RuntimeException('DAV principal cannot be pinned');
		}
		$principal = 'principals/users/' . $actor;
		$auth->setCurrentPrincipal($principal);
		if ($auth->getCurrentPrincipal() !== $principal) { throw new RuntimeException('DAV principal mismatch'); }
	}
}
