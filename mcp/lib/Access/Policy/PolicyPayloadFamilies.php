<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Policy;

use OCA\Mcp\Access\Excluding\CollectionExclusionReceipt;
use OCA\Mcp\Access\Excluding\Cards\{CardProtectionCommands, CardRulePayload};
use OCA\Mcp\Access\Excluding\Events\EventRulePayload;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopePayload;

/** Closed action-to-validator routing, so each new policy family leaves the large legacy validator unchanged. */
final class PolicyPayloadFamilies {
	/** Complete exact actions only; stored strings cannot choose a validator class or register a prefix. */
	public const VALIDATORS = [
		CollectionExclusionReceipt::UPDATE => CollectionExclusionReceipt::class,
		CollectionExclusionReceipt::UNDO => CollectionExclusionReceipt::class,
		GroupScopePayload::UPDATE => GroupScopePayload::class,
		GroupScopePayload::UNDO => GroupScopePayload::class,
		EventRulePayload::PERSONAL_UPDATE => EventRulePayload::class,
		EventRulePayload::PERSONAL_UNDO => EventRulePayload::class,
		EventRulePayload::ADMIN_UPDATE => EventRulePayload::class,
		EventRulePayload::ADMIN_UNDO => EventRulePayload::class,
		EventRulePayload::REF_ISSUE => EventRulePayload::class,
		EventRulePayload::REF_REVOKE => EventRulePayload::class,
		EventRulePayload::REF_CONSUME => EventRulePayload::class,
		CardProtectionCommands::PERSONAL_UPDATE => CardRulePayload::class,
		CardProtectionCommands::PERSONAL_UNDO => CardRulePayload::class,
		CardProtectionCommands::ADMIN_UPDATE => CardRulePayload::class,
		CardProtectionCommands::ADMIN_UNDO => CardRulePayload::class,
	];

	/** Not instantiable: only code can extend the closed dispatch map. */
	private function __construct() {}

	/**
	 * Unknown actions fall through to PolicyEventPayload's unchanged strict legacy validator; they are never valid
	 * merely because no extension handled them. A recognized family must still validate the complete event kind.
	 * @param string $kind Event kind whose exact schema the selected family validates.
	 * @param array<array-key,mixed> $payload Complete untrusted stored/proposed event.
	 * @return array<string,mixed>|null Validated unchanged payload, or null to run the strict legacy path.
	 * @throws \UnexpectedValueException When a recognized family's event is invalid.
	 */
	public static function validate(string $kind, array $payload): ?array {
		$action = $payload['action'] ?? null;
		if (!is_string($action)) { return null; }
		$validator = self::VALIDATORS[$action] ?? null;
		return $validator === null ? null : $validator::validate($kind, $payload);
	}
}
