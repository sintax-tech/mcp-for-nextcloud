<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Access\ResourceScope\NativeMailAccounts;
use OCA\Mcp\Modules\Mail\Presentation\MailRows;

/** Native account labels for scope management, bypassing MCP scope without contacting IMAP or synchronizing. */
final class MailScopeAccounts implements NativeMailAccounts {
	/** Raw owned-account reader reserved for administrative enumeration, never used by a tool. */
	private MailGateway $native;

	/** @param MailServices $services optional native services, resolved only when an enumeration is requested */
	public function __construct(MailServices $services) {
		$this->native = new MailGateway($services);
	}

	/** {@inheritDoc} */
	public function accounts(string $uid): array {
		return array_map(static fn (array $row): array => [
			'id' => (string)$row['id'], 'name' => MailRows::text($row['name']), 'email' => MailRows::text($row['email']),
		], $this->native->accounts($uid));
	}
}
