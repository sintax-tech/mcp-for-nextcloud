<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

/** The key source explicitly advertised for RS256 client authentication in a CIMD document. */
final readonly class ClientSigningKeys {
	/**
	 * @param list<mixed>|null $inline Inline keys.
	 * @param string|null $uri Remote key set URL.
	 */
	private function __construct(public ?array $inline, public ?string $uri) {}

	/**
	 * @param array<string,mixed> $metadata Validated CIMD document.
	 * @return self|null Supported key source.
	 */
	public static function fromMetadata(array $metadata): ?self {
		$methods = $metadata['token_endpoint_auth_methods_supported'] ?? [$metadata['token_endpoint_auth_method'] ?? 'none'];
		if (!is_array($methods) || !in_array('private_key_jwt', $methods, true)
			|| ($metadata['token_endpoint_auth_signing_alg'] ?? 'RS256') !== 'RS256') {
			return null;
		}
		if (array_key_exists('jwks', $metadata)) {
			$keys = $metadata['jwks']['keys'] ?? null;
			return !array_key_exists('jwks_uri', $metadata) && is_array($keys) && array_is_list($keys)
				? new self($keys, null) : null;
		}
		$uri = $metadata['jwks_uri'] ?? null;
		return is_string($uri) ? new self(null, $uri) : null;
	}
}
