<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Integration\AttachmentAddresses;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A host is admitted only when every address it resolves to is globally reachable and embeds no IPv4 address, whatever
 * Nextcloud's own local-address setting is; one local address refuses the whole host, as does a name without address.
 */
final class AttachmentAddressesTest extends TestCase {
	/** @return iterable<string, array{string, bool}> addresses and whether they are admitted */
	public static function addresses(): iterable {
		yield 'public v4' => ['93.184.216.34', true];
		yield 'public v6' => ['2606:2800:220:1:248:1893:25c8:1946', true];
		yield 'IPv4-compatible loopback' => ['::7f00:1', false];
		yield 'IPv4-compatible private address' => ['::a00:1', false];
		yield 'deprecated site-local address' => ['fec0::1', false];
		yield 'loopback' => ['127.0.0.1', false];
		yield 'private 10' => ['10.1.2.3', false];
		yield 'private 172' => ['172.16.0.9', false];
		yield 'private 192' => ['192.168.1.1', false];
		yield 'link-local' => ['169.254.169.254', false];
		yield 'carrier nat' => ['100.64.0.1', false];
		yield 'unspecified' => ['0.0.0.0', false];
		yield 'documentation' => ['192.0.2.10', false];
		yield 'deprecated 6to4 relay' => ['192.88.99.1', false];
		yield 'IPv6 documentation' => ['3fff::1', false];
		yield 'SRv6 SIDs' => ['5f00::1', false];
		yield 'multicast' => ['224.0.0.1', false];
		yield 'broadcast' => ['255.255.255.255', false];
		yield 'v6 loopback' => ['::1', false];
		yield 'v6 unique local' => ['fd00::1', false];
		yield 'v6 link-local' => ['fe80::1', false];
		yield 'v6 multicast' => ['ff0e::1', false];
		yield 'v4-mapped private' => ['::ffff:10.0.0.1', false];
		yield 'v4-mapped public' => ['::ffff:93.184.216.34', false];
		yield 'nat64' => ['64:ff9b::a00:1', false];
		yield '6to4' => ['2002:a00:1::1', false];
		yield 'teredo' => ['2001:0:a00:1::1', false];
		yield 'not an address' => ['files.oaiusercontent.com', false];
	}

	/**
	 * @param string $address one resolved address
	 * @param bool $admitted whether the host is admitted
	 * @return void the classification and the resolution agree
	 */
	#[DataProvider('addresses')]
	public function testClassification(string $address, bool $admitted): void {
		self::assertSame($admitted, AttachmentAddresses::global($address));
		$resolver = new AttachmentAddresses(static fn (string $host): array => [$address]);
		try {
			self::assertSame([$address], $resolver->resolve('files.oaiusercontent.com'));
			self::assertTrue($admitted);
		} catch (ToolFailure $e) {
			self::assertFalse($admitted);
			self::assertSame(ImportMessages::unreachable(), $e->getMessage());
		}
	}

	/** @return void one local address among public ones refuses the host (no partial pinning) */
	public function testOneLocalAddressRefusesTheHost(): void {
		$this->expectException(ToolFailure::class);
		(new AttachmentAddresses(static fn (string $host): array => ['93.184.216.34', '10.0.0.5']))->resolve('files.oaiusercontent.com');
	}

	/** @return void a name without address, or a resolver that fails, is the same refusal */
	public function testUnresolvedAndFailingResolverAreRefused(): void {
		foreach ([static fn (string $host): array => [], static function (string $host): array { throw new \RuntimeException('dns'); }] as $resolver) {
			try {
				(new AttachmentAddresses($resolver))->resolve('files.oaiusercontent.com');
				self::fail('Admitted without an address');
			} catch (ToolFailure $e) {
				self::assertSame(ImportMessages::unreachable(), $e->getMessage());
			}
		}
	}
}
