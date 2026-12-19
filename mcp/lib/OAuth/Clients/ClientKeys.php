<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients;

use OCA\Mcp\OAuth\Authorization\OAuthException;

use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * The public keys a client metadata document publishes for private_key_jwt: its inline `jwks`, or the JWK Set at its
 * `jwks_uri`. ClientMetadataFetcher only accepts a `jwks_uri` on the client_id host. The set is downloaded like the
 * document itself (ClientMetadataDownloader: no redirects, size and time limits, local addresses refused, a failure
 * remembered briefly) and cached for CACHE_TTL seconds, so a rotated key is picked up within that time.
 */
class ClientKeys {
	/** Seconds a downloaded JWK Set is reused. */
	public const CACHE_TTL = 300;

	/** At most this many keys of one set are considered. */
	public const MAX_KEYS = 20;

	private ICache $cache;
	private ClientMetadataDownloader $downloader;

	/**
	 * @param IClientService $clientService Nextcloud HTTP client (refuses local and private addresses)
	 * @param ICacheFactory $cacheFactory source of the key set cache
	 */
	public function __construct(IClientService $clientService, ICacheFactory $cacheFactory) {
		$this->cache = $cacheFactory->createDistributed('mcp_oauth_jwks');
		$this->downloader = new ClientMetadataDownloader($clientService, $this->cache);
	}

	/**
	 * @param ClientMetadata $client a validated client metadata document
	 * @return list<array<string,mixed>> its JWKs, unvalidated (RsaSignatureKey decides which can verify), empty when the
	 *     document publishes none
	 * @throws OAuthException invalid_client when the key set cannot be downloaded or is not a JWK Set
	 */
	public function keys(ClientMetadata $client): array {
		if ($client->jwks !== null) {
			return array_slice($client->jwks, 0, self::MAX_KEYS);
		}
		if ($client->jwksUri === null) {
			return [];
		}
		$key = hash('sha256', $client->jwksUri);
		$cached = $this->cache->get($key);
		$document = is_string($cached) ? $cached : $this->downloader->download($client->jwksUri);
		$data = json_decode($document, true);
		if (!is_array($data) || !is_array($data['keys'] ?? null) || !array_is_list($data['keys'])) {
			throw new OAuthException('invalid_client', 'Invalid client key set');
		}
		if (!is_string($cached)) {
			$this->cache->set($key, $document, self::CACHE_TTL);
		}
		return array_slice(array_values(array_filter($data['keys'], 'is_array')), 0, self::MAX_KEYS);
	}
}
