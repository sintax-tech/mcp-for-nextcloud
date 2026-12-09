<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;

/**
 * Resolves an allowed host once and admits it only when every address it names is globally reachable, whatever
 * Nextcloud's own local-address setting says. The download is then pinned to exactly these addresses
 * ({@see AttachmentDownload}), so a later answer of the name server (DNS rebinding) is never the one connected to.
 *
 * Refused: private, loopback, link-local, carrier-grade NAT, documentation, reserved and unspecified ranges (PHP's
 * global-range filter), multicast (224.0.0.0/4, ff00::/8, which that filter lets through), an IPv4 address mapped or translated into IPv6 (::ffff:0:0/96, 64:ff9b::/96,
 * 64:ff9b:1::/48, 6to4 2002::/16, Teredo 2001::/32) and a name that resolves to nothing. One non-global address refuses
 * the whole host. The resolution itself has no timeout of its own: it is the resolver of the PHP process.
 */
final class AttachmentAddresses {
	/** IPv6 prefixes that carry or translate an IPv4 address, refused whatever the embedded address is. */
	private const EMBEDDED_V4 = ['::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32'];
	/** Multicast ranges, which PHP's global-range filter does not refuse. */
	private const MULTICAST = ['224.0.0.0/4', 'ff00::/8'];

	/** @var Closure(string):list<string> */
	private Closure $resolver;

	/**
	 * @param Closure(string):list<string>|null $resolver the addresses of a host name; null uses the system resolver
	 */
	public function __construct(?Closure $resolver = null) {
		$this->resolver = $resolver ?? static fn (string $host): array => self::system($host);
	}

	/**
	 * @param string $host an exact host name already allowed by the administrator
	 * @return list<string> its addresses, every one globally reachable
	 * @throws ToolFailure the same refusal for a name that resolves to nothing and for one with a non-global address
	 */
	public function resolve(string $host): array {
		try {
			$addresses = array_values(array_unique(($this->resolver)($host)));
		} catch (\Throwable) {
			$addresses = [];
		}
		if ($addresses === []) {
			throw new ToolFailure(ImportMessages::unreachable());
		}
		foreach ($addresses as $address) {
			if (!self::global($address)) {
				throw new ToolFailure(ImportMessages::unreachable());
			}
		}
		return $addresses;
	}

	/**
	 * @param string $address an IPv4 or IPv6 address
	 * @return bool whether it is a globally reachable unicast address that embeds no IPv4 address
	 */
	public static function global(string $address): bool {
		if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
			return false;
		}
		$v6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		foreach ([...self::MULTICAST, ...($v6 ? self::EMBEDDED_V4 : [])] as $range) {
			if (self::inRange($address, $range)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $address an IPv4 or IPv6 address
	 * @param string $range a prefix in CIDR notation; one of the other family never matches
	 * @return bool whether the address lies in the prefix
	 */
	private static function inRange(string $address, string $range): bool {
		[$prefix, $bits] = explode('/', $range);
		$packed = (string)inet_pton($address);
		$network = (string)inet_pton($prefix);
		if (strlen($packed) !== strlen($network)) {
			return false;
		}
		$bytes = intdiv((int)$bits, 8);
		if (strncmp($packed, $network, $bytes) !== 0) {
			return false;
		}
		$rest = (int)$bits % 8;
		if ($rest === 0) {
			return true;
		}
		$mask = (0xFF << (8 - $rest)) & 0xFF;
		return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
	}

	/**
	 * @param string $host a host name
	 * @return list<string> its A and AAAA addresses from the system resolver
	 */
	private static function system(string $host): array {
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		$addresses = [];
		foreach (is_array($records) ? $records : [] as $record) {
			$address = $record['ip'] ?? $record['ipv6'] ?? null;
			if (is_string($address)) {
				$addresses[] = $address;
			}
		}
		return $addresses;
	}
}
