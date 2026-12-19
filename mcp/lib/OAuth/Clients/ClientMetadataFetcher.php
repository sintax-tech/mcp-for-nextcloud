<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients;

use OCA\Mcp\OAuth\Authorization\OAuthException;

use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;

/**
 * Resolves a URL-formatted client_id (OAuth Client ID Metadata Document) into ClientMetadata.
 * Only HTTPS client_ids whose host is in the app config allowlist `oauth_client_hosts` (comma separated, default
 * claude.ai,chatgpt.com) are fetched. IClientService refuses local/private addresses (SSRF); documents are size-limited,
 * downloaded within one total time budget, cached for up to an hour, and a failed download is refused at once for a
 * short time (ClientMetadataDownloader).
 */
class ClientMetadataFetcher {
	public const HOSTS_KEY = 'oauth_client_hosts';
	public const DEFAULT_HOSTS = 'claude.ai,chatgpt.com';
	private const CACHE_TTL = 3600;

	private ICache $cache;
	private ClientMetadataDownloader $downloader;

	public function __construct(
		private IClientService $clientService,
		private IConfig $config,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('mcp_oauth_cimd');
		$this->downloader = new ClientMetadataDownloader($clientService, $this->cache);
	}

	/**
	 * @param string $clientId client_id from the authorization request
	 * @return ClientMetadata the validated document
	 * @throws OAuthException invalid_client (never redirectable) when the id is not allowed or the document is invalid
	 */
	public function fetch(string $clientId): ClientMetadata {
		if (!$this->allowed($clientId)) {
			throw new OAuthException('invalid_client', 'Unknown or not allowed client');
		}
		$key = hash('sha256', $clientId);
		$cached = $this->cache->get($key);
		$document = is_string($cached) ? $cached : $this->downloader->download($clientId);
		$metadata = $this->parse($clientId, $document);
		if (!is_string($cached)) {
			$this->cache->set($key, $document, self::CACHE_TTL);
		}
		return $metadata;
	}

	/**
	 * Runs before the cache lookup, so removing a host from the allowlist blocks it even with a cached document.
	 *
	 * @param string $clientId client_id from the authorization request
	 * @return bool true for an https URL with a path, no credentials/fragment, and an allowlisted host
	 */
	private function allowed(string $clientId): bool {
		$parts = parse_url($clientId);
		if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
			|| isset($parts['fragment']) || trim($parts['path'] ?? '', '/') === '') {
			return false;
		}
		$hosts = array_filter(array_map('trim', explode(',', strtolower(
			$this->config->getAppValue('mcp', self::HOSTS_KEY, self::DEFAULT_HOSTS)))), static fn (string $host) => $host !== '');
		if ($hosts === []) {
			$hosts = explode(',', self::DEFAULT_HOSTS);
		}
		return in_array(strtolower($parts['host'] ?? ''), $hosts, true);
	}

	/**
	 * Checks that the client can authenticate as a public client (`none`). The plural list wins when present
	 * (a non-empty list of strings containing `none`); the singular is only consulted when the plural is missing.
	 *
	 * @param array<string,mixed> $data decoded metadata document
	 * @return bool true when the document is compatible with a public client
	 */
	private static function publicClientMethods(array $data): bool {
		if (array_key_exists('token_endpoint_auth_methods_supported', $data)) {
			$methods = $data['token_endpoint_auth_methods_supported'];
			return is_array($methods) && array_is_list($methods) && $methods !== [] && $methods === array_filter($methods, 'is_string')
				&& in_array('none', $methods, true);
		}
		return !isset($data['token_endpoint_auth_method']) || $data['token_endpoint_auth_method'] === 'none';
	}

	/**
	 * Validates the metadata document identity, redirect list, and public-client authentication method.
	 *
	 * @param string $clientId expected client identifier from the authorization request
	 * @param string $document downloaded JSON metadata document
	 * @return ClientMetadata validated client metadata
	 * @throws OAuthException when the document is malformed or does not describe this client
	 */
	private function parse(string $clientId, string $document): ClientMetadata {
		$data = json_decode($document, true);
		if (!is_array($data) || ($data['client_id'] ?? null) !== $clientId
			|| !is_array($data['redirect_uris'] ?? null) || $data['redirect_uris'] === []
			|| !self::publicClientMethods($data)) {
			throw new OAuthException('invalid_client', 'Invalid client metadata document');
		}
		$uris = array_values(array_filter($data['redirect_uris'], 'is_string'));
		$name = is_string($data['client_name'] ?? null) && trim($data['client_name']) !== ''
			? mb_substr(trim($data['client_name']), 0, 100) : (string)parse_url($clientId, PHP_URL_HOST);
		[$jwks, $jwksUri] = self::keySource($clientId, $data);
		return new ClientMetadata($clientId, $name, $uris, jwks: $jwks, jwksUri: $jwksUri);
	}

	/**
	 * Where the client's private_key_jwt keys come from. RFC 7591 §2 forbids publishing both `jwks` and `jwks_uri`;
	 * such a document, an inline set that is not a list, or a `jwks_uri` that is not plain HTTPS on the client_id host
	 * publishes no usable keys. The document itself stays valid: a public client never needs them.
	 *
	 * @param string $clientId client_id (the document URL)
	 * @param array<string,mixed> $data decoded metadata document
	 * @return array{0: list<array<string,mixed>>|null, 1: string|null} inline keys and key set URL, at most one set
	 */
	private static function keySource(string $clientId, array $data): array {
		$inline = $data['jwks']['keys'] ?? null;
		$uri = $data['jwks_uri'] ?? null;
		if (array_key_exists('jwks', $data) && array_key_exists('jwks_uri', $data)) {
			return [null, null];
		}
		if (is_array($inline) && array_is_list($inline)) {
			return [array_values(array_filter($inline, 'is_array')), null];
		}
		if (!is_string($uri)) {
			return [null, null];
		}
		$parts = parse_url($uri);
		$sameHost = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass'])
			&& !isset($parts['fragment']) && !isset($parts['port'])
			&& strtolower($parts['host'] ?? '') === strtolower((string)parse_url($clientId, PHP_URL_HOST));
		return [null, $sameHost ? $uri : null];
	}
}
