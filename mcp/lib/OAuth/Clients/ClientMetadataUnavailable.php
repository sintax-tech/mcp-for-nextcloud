<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients;

use OCA\Mcp\OAuth\Authorization\OAuthException;

/** Client metadata is temporarily unavailable for validation. */
final class ClientMetadataUnavailable extends OAuthException {
	/**
	 * @param string $description Safe message for the authorization page.
	 * @param int $retryAfter Seconds before the token endpoint should be retried.
	 */
	public function __construct(string $description, public readonly int $retryAfter = ClientMetadataDownloader::FAILURE_TTL) {
		parent::__construct('invalid_client', $description);
	}
}
