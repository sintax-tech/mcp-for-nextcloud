<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use PHPUnit\Framework\Assert;

/** Local HTTP continuation of an OAuth-issued checkout capability, with its credential excluded from transport errors. */
final class CheckoutCapabilityHttp {
	/** Static capability client. */
	private function __construct() {
	}

	/** @param array<string,mixed> $receipt Successful OAuth issuance. @param string $field URL field. @return string Route on the local cell, never followed to an external host. */
	public static function url(array $receipt, string $field): string {
		$value = $receipt[$field] ?? null;
		Assert::assertTrue(is_string($value) && $value !== '', 'Capability URL must be present');
		$path = parse_url($value, PHP_URL_PATH);
		Assert::assertTrue(is_string($path) && str_starts_with($path, '/'), 'Capability route must be absolute');
		return Http::BASE . $path;
	}

	/** @param string $method GET, PUT or POST. @param string $url In-memory capability. @param string|null $bytes Raw body. @return array{status:int,headers:string,body:string} Response without exposing the route in transport exceptions. */
	public static function request(string $method, string $url, ?string $bytes = null): array {
		try {
			return Http::request($method, $url, $bytes === null ? [] : ['Content-Type: application/octet-stream'], $bytes);
		} catch (\Throwable $error) {
			// Http includes its URL in transport failures. Do not chain that exception: the route IS the credential.
			throw new \RuntimeException('Checkout capability transport failed: ' . $error::class . ' (code ' . (int)$error->getCode() . ')');
		}
	}
}
