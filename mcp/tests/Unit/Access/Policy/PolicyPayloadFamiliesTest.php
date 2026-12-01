<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Policy;

use OCA\Mcp\Access\Excluding\CollectionExclusionReceipt;
use OCA\Mcp\Access\Policy\{PolicyEventPayload, PolicyPayloadFamilies};
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopePayload;
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/** Focused dispatch extraction preserves every existing family validator and never authorizes unknown actions. */
final class PolicyPayloadFamiliesTest extends TestCase {
	/** @return void Existing group/collection envelopes pass through their exact original validator unchanged. */
	public function testExistingFamiliesDelegateWithoutChangingTheirPayload(): void {
		$payloads = [
			GroupScopePayload::receipt('root', '1', '2', ['gid' => 'staff', 'module' => 'files', 'before' => null, 'after' => ['7']]),
			CollectionExclusionReceipt::receipt('root', '1', '2', null, '{"v":1,"rules":[]}'),
		];
		foreach ($payloads as $payload) {
			self::assertSame($payload, PolicyPayloadFamilies::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
			self::assertSame($payload, PolicyEventPayload::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
		}
	}

	/** @return void Dispatch cannot use stored class strings or a personal-looking prefix as registration. */
	public function testUnknownActionsAreNotHandledByTheFamilyDispatch(): void {
		foreach (['unknown', 'group_scope.update.extra', 'event_exclusions.personal.unknown', 'OCA\\Fake\\Validator', [], 1, null] as $action) {
			self::assertNull(PolicyPayloadFamilies::validate(PolicyEventsMapper::KIND_AUDIT, ['action' => $action]));
		}
	}

	/** @return void Falling through the new dispatch still reaches the strict legacy rejection. */
	public function testThePublicValidatorStillRefusesUnknownActions(): void {
		$this->expectException(UnexpectedValueException::class);
		PolicyEventPayload::validate(PolicyEventsMapper::KIND_AUDIT, ['action' => 'unknown']);
	}

	/** @return void A recognized family does not bypass its own kind and full-shape validation. */
	public function testRecognizedFamilyStillRejectsTheWrongEventKind(): void {
		$payload = CollectionExclusionReceipt::receipt('root', '1', '2', null, '{"v":1,"rules":[]}');
		$this->expectException(UnexpectedValueException::class);
		PolicyPayloadFamilies::validate(PolicyEventsMapper::KIND_CLEANUP, $payload);
	}
}
