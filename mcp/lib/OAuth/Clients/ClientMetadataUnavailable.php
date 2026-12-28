<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients;

use OCA\Mcp\OAuth\Authorization\OAuthException;

/** A transport failure, distinguished from invalid metadata by the token endpoint. */
final class ClientMetadataUnavailable extends OAuthException {
	/** @param string $description Safe authorization-page message for the download failure. */
	public function __construct(string $description) {
		parent::__construct('invalid_client', $description);
	}
}
