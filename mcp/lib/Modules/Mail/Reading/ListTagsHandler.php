<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Reading;

use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailTagGateway};
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};

/** The native user catalogue offered in an admitted account, as in the Mail UI. */
final class ListTagsHandler {
	/** @param MailGateway $accounts Scoped account admission. @param MailTagGateway $tags User catalogue. */
	public function __construct(private MailGateway $accounts, private MailTagGateway $tags) {}
	/** @param array<string,mixed> $arguments Account id. @param string $userId Actor. @return array<string,mixed> Native catalogue. @throws ToolFailure When the account is outside scope or absent. */
	public function handle(array $arguments, string $userId): array {
		$id = (int)$arguments['account_id'];
		if ($this->accounts->ownedAccount($userId, $id) === null) { throw new ToolFailure(MailMessages::accountNotFound()); }
		return ToolResult::json(['accountId' => $id, 'tags' => $this->tags->catalog($userId), 'untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE]);
	}
}
