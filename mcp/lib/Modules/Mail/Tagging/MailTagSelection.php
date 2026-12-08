<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tagging;

use OCA\Mcp\Modules\Mail\Integration\MailTagGateway;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\MailTagMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Re-admits the selected message and existing tags for preview and confirmation alike. */
final class MailTagSelection {
	/** @param MailMessageLocator $messages Scoped selected-message boundary. @param MailTagGateway $tags Native tags. */
	public function __construct(private MailMessageLocator $messages, private MailTagGateway $tags) {}

	/** @param array<string,mixed> $arguments Schema-validated request. @param string $userId Actor. @return array<string,mixed> Selected objects, current catalogue and final state. @throws ToolFailure For an absent message anchor or unknown tag. */
	public function load(array $arguments, string $userId): array {
		$request = MailTagRequest::from($arguments);
		$found = $this->messages->locate($userId, (int)$arguments['message_id']);
		if (trim((string)$found['message']->getMessageId()) === '') { throw new ToolFailure(MailTagMessages::missingId()); }
		$catalog = $this->tags->catalog($userId);
		$ids = array_column($catalog, 'id');
		if (array_diff([...$request->add, ...$request->remove], $ids) !== []) { throw new ToolFailure(MailTagMessages::notFound()); }
		$before = $this->tags->read($userId, $found['message']);
		$wanted = $request->after(array_column($before, 'id'));
		$after = array_values(array_filter($catalog, static fn (array $tag): bool => in_array($tag['id'], $wanted, true)));
		return compact('request', 'found', 'catalog', 'before', 'after');
	}
}
