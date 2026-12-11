<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Integration;

use Psr\Container\ContainerInterface;
use Sabre\DAV\Server;

/** The native calendar-user addresses the scheduling plugin reads for the principals of one write, as the actor sees them. */
final class SchedulingAddresses {
	/** Native property read by the scheduling plugin for each calendar principal. */
	private const ADDRESSES = '{urn:ietf:params:xml:ns:caldav}calendar-user-address-set';

	/** @param ContainerInterface $container Lazy native readers. @param EmbeddedCalDavServerFactory|null $servers Optional server factory for isolated native-context tests. */
	public function __construct(private ContainerInterface $container, private ?EmbeddedCalDavServerFactory $servers = null) {}

	/**
	 * @param string $actor Explicit authenticated MCP actor UID; never inferred from the principals.
	 * @param list<string> $principals Calendar owner and actor principal URIs; order does not identify the actor.
	 * @return list<string> Distinct native calendar-user-address-set hrefs of every principal.
	 * @throws \RuntimeException When the actor is not among the principals, a principal is invalid or an address set is unavailable.
	 * @throws \Throwable On any native read failure, which the calling admission maps safely.
	 */
	public function resolve(string $actor, array $principals): array {
		$principals = array_values(array_unique($principals));
		if ($principals === [] || !in_array('principals/users/' . $actor, $principals, true)) {
			throw new \RuntimeException('Native scheduling principals unavailable');
		}
		foreach ($principals as $principal) {
			if (!is_string($principal) || !str_starts_with($principal, 'principals/users/') || $principal === 'principals/users/') {
				throw new \RuntimeException('Native scheduling principal invalid');
			}
		}
		$server = ($this->servers ?? new EmbeddedCalDavServerFactory($this->container))->forActor($actor);
		$addresses = [];
		foreach ($principals as $principal) {
			array_push($addresses, ...$this->hrefs($server, $principal));
		}
		if ($addresses === []) { throw new \RuntimeException('Native scheduling addresses unavailable'); }
		return self::native($addresses);
	}

	/**
	 * @param string $actor Authenticated actor UID.
	 * @return list<string> The actor's native hrefs, preserving literal plus signs and URI encoding.
	 * @throws \RuntimeException When the actor's calendar address set is unavailable.
	 */
	public function forActor(string $actor): array {
		$server = ($this->servers ?? new EmbeddedCalDavServerFactory($this->container))->forActor($actor);
		$hrefs = $this->hrefs($server, 'principals/users/' . $actor);
		if ($hrefs === []) throw new \RuntimeException('Native scheduling addresses unavailable');
		return $hrefs;
	}

	/** @param Server $server Pinned server. @param string $principal Native user principal. @return list<string> Original hrefs. */
	private function hrefs(Server $server, string $principal): array {
		$properties = $server->getProperties($principal, [self::ADDRESSES]);
		if (!isset($properties[self::ADDRESSES])) { throw new \RuntimeException('Native scheduling addresses unavailable'); }
		return $properties[self::ADDRESSES]->getHrefs();
	}

	/**
	 * @param list<string> $hrefs Address hrefs as the principal property holds them.
	 * @return list<string> Distinct addresses as the scheduling plugin hands them to the broker: each url-decoded
	 *                      (OCA\DAV\CalDAV\Schedule\Plugin::getAddressesForPrincipal in both pins).
	 */
	public static function native(array $hrefs): array {
		return array_values(array_unique(array_map('urldecode', $hrefs)));
	}
}
