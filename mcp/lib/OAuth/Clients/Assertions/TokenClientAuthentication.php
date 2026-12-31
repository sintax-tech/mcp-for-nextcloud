<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\ClientAssertionMapper;
use OCA\Mcp\Db\OAuthClientsMapper;
use OCA\Mcp\OAuth\Authorization\OAuthException;
use OCA\Mcp\OAuth\Clients\ClientAdmission;
use OCA\Mcp\OAuth\Clients\ClientMetadataFetcher;
use OCA\Mcp\OAuth\Clients\ClientMetadataUnavailable;
use OCA\Mcp\OAuth\Tokens\ResourceUrl;
use OCP\AppFramework\Utility\ITimeFactory;

/** Authenticates CIMD clients before credential storage can consume an OAuth grant. */
final class TokenClientAuthentication {
	/**
	 * @param ClientMetadataFetcher $metadata CIMD resolver.
	 * @param ClientJwks $keys Client-owned signing key lookup.
	 * @param OAuthClientsMapper $clients Authoritative host admission.
	 * @param ClientAssertionMapper $replay Assertion history.
	 * @param PolicyWriter $writer Serializes assertion claims.
	 * @param ITimeFactory $time Server clock.
	 * @param AssertionGrantLookup $grants Read-only grant preflight before network access.
	 */
	public function __construct(
		private ClientMetadataFetcher $metadata,
		private ClientJwks $keys,
		private OAuthClientsMapper $clients,
		private ClientAssertionMapper $replay,
		private PolicyWriter $writer,
		private ITimeFactory $time,
		private AssertionGrantLookup $grants,
	) {}

	/**
	 * @param array<string,mixed> $params Token form.
	 * @param ResourceUrl $urls Exact issuer and token endpoint.
	 * @return array{clientId:string,generation:string} Authenticated identity and admission generation.
	 * @throws OAuthException Invalid assertion or unmatched grant.
	 */
	public function authenticate(array $params, ResourceUrl $urls): array {
		if (($params['client_assertion_type'] ?? null) !== ClientAssertion::TYPE) {
			throw ClientAssertion::invalid();
		}
		$assertion = ClientAssertion::parse($params['client_assertion'] ?? null,
			[$urls->issuer(), $urls->endpoint('oauth/token')], $this->time->getTime());
		$client = $assertion->clientId;
		if (array_key_exists('client_id', $params) && $params['client_id'] !== $client) {
			throw ClientAssertion::invalid();
		}
		$this->grants->requireMatch($params, $client);
		$generation = ClientAdmission::generation($this->clients, $client);
		if ($generation === null) {
			throw ClientAssertion::invalid();
		}
		try {
			$source = $this->metadata->fetch($client)->signingKeys;
			$verified = $source !== null && $this->keys->verifies($assertion, $source);
		} catch (ClientMetadataUnavailable $e) {
			throw $e;
		} catch (OAuthException) {
			throw ClientAssertion::invalid();
		}
		if (!$verified) {
			throw ClientAssertion::invalid();
		}
		$digest = hash('sha256', hash('sha256', $client) . $assertion->id);
		$accepted = $this->writer->underMutex(fn (): bool => ClientAdmission::admits($this->clients, $client, $generation)
			&& $this->replay->claim($digest, $assertion->expires, $this->time->getTime()));
		if (!$accepted) {
			throw ClientAssertion::invalid();
		}
		return ['clientId' => $client, 'generation' => $generation];
	}
}
