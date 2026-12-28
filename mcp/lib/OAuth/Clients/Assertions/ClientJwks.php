<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

use OCA\Mcp\OAuth\Clients\ClientAdmission;
use OCA\Mcp\OAuth\Clients\ClientMetadataDownloader;
use OCA\Mcp\OAuth\Clients\ClientMetadataFetcher;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;

/** Fetches only an allowlisted same-host JWKS using the bounded CIMD HTTP transport. */
final class ClientJwks {
	private const TTL = 300;
	private const REFRESH_COOLDOWN = 30;
	private ICache $cache;
	private ClientMetadataDownloader $downloader;

	/**
	 * @param IClientService $http Nextcloud SSRF-protected client.
	 * @param ICacheFactory $caches Distributed cache factory.
	 * @param ClientMetadataFetcher $metadata Shared HTTPS host policy.
	 * @param RsaAssertionSignature $signature RS256 verifier.
	 */
	public function __construct(
		IClientService $http,
		ICacheFactory $caches,
		private ClientMetadataFetcher $metadata,
		private RsaAssertionSignature $signature,
	) {
		$this->cache = $caches->createDistributed('mcp_oauth_jwks');
		$this->downloader = new ClientMetadataDownloader($http, $this->cache);
	}

	/**
	 * @param ClientAssertion $assertion Parsed assertion.
	 * @param ClientSigningKeys $source Trusted key source.
	 * @return bool Whether its signature verifies, allowing a cache refresh for key rotation.
	 */
	public function verifies(ClientAssertion $assertion, ClientSigningKeys $source): bool {
		if ($source->inline !== null) {
			return $this->signature->verifies($assertion, $source->inline);
		}
		$uri = $source->uri;
		if ($uri === null || !$this->metadata->allowed($uri)
			|| ClientAdmission::host($uri) !== ClientAdmission::host($assertion->clientId)) {
			return false;
		}
		$key = hash('sha256', $uri);
		$cached = $this->cache->get($key);
		if (is_array($cached)) {
			if ($this->signature->verifies($assertion, $cached)) {
				return true;
			}
			if ($this->cache->get('recent-' . $key)) {
				$latest = $this->cache->get($key);
				return is_array($latest) && $latest !== $cached && $this->signature->verifies($assertion, $latest);
			}
		}
		$document = json_decode($this->downloader->download($uri), true, 16);
		$keys = $document['keys'] ?? null;
		if (!is_array($keys) || !array_is_list($keys) || $keys === [] || count($keys) > 32) {
			return false;
		}
		$this->cache->set($key, $keys, self::TTL);
		if (is_array($cached)) {
			$this->cache->set('recent-' . $key, true, self::REFRESH_COOLDOWN);
		}
		return $this->signature->verifies($assertion, $keys);
	}
}
