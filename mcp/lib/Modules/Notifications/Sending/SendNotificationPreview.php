<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use InvalidArgumentException;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSender;

/** Inert plan of notifications_send. It never calls notify. */
final class SendNotificationPreview {
	/** @param SendNotificationInput $input strict payload @param NotificationsSender $native admission and plan */
	public function __construct(private SendNotificationInput $input, private NotificationsSender $native) {
	}

	/**
	 * @param string $actor authenticated account
	 * @param array<string,mixed> $arguments submitted arguments
	 * @return array<string,mixed> plan, or a tool error when the payload is not usable
	 */
	public function describe(string $actor, array $arguments): array {
		try {
			$payload = $this->input->parse($arguments);
		} catch (InvalidArgumentException) {
			return ToolResult::error(Translator::t('Provide a subject of 1 to 255 characters, an optional message of at most 1000 characters and an optional http(s) link of at most 2048 characters.'));
		}
		return $this->native->plan($actor, $payload);
	}
}
