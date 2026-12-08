<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Policy;

use OCA\Mcp\Access\Policy\PolicyEventPayload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SC-0: the raw scope values of receipts follow the typed identity of their family. For the families saved since 1.1
 * the canonical value is byte for byte the one earlier releases wrote, so their receipts still undo; any other shape,
 * or a family that is not registered, is never a receipt value.
 */
final class ScopeReceiptFamiliesTest extends TestCase {
	public function testTheCanonicalValueOfEachLegacyFamilyIsUnchanged(): void {
		foreach (['files', 'calendar', 'tasks', 'deck', 'tables', 'notes'] as $module) {
			$this->assertSame('["2","10","9223372036854775807"]', PolicyEventPayload::scopeValue(['10', '9223372036854775807', '2'], $module), $module);
			$this->assertSame('[]', PolicyEventPayload::scopeValue([], $module), $module);
			$this->assertNull(PolicyEventPayload::scopeValue(null, $module), $module);
			$this->assertSame(['2', '10'], PolicyEventPayload::scopeItems('["2","10"]', $module), $module);
			$this->assertNull(PolicyEventPayload::scopeItems(null, $module), $module);
		}
	}

	/** @return void Mail receipts keep canonical typed account and exact mailbox identities */
	public function testMailReceiptsUseCanonicalTypedAccounts(): void {
		$this->assertSame('["account:2","account:10"]', PolicyEventPayload::scopeValue(['account:10', 'account:2'], 'mail'));
		$this->assertSame(['account:2', 'account:10'], PolicyEventPayload::scopeItems('["account:2","account:10"]', 'mail'));
		$this->assertFalse(PolicyEventPayload::scopeItems('["2"]', 'mail'));
		$this->assertSame(['mailbox:2:3'], PolicyEventPayload::scopeItems('["mailbox:2:3"]', 'mail'));
		$this->assertFalse(PolicyEventPayload::scopeItems('["mailbox:2:03"]', 'mail'));
	}

	/** A receipt written by 1.4 for each family, raw as stored in mcp_policy_events, still validates. */
	public function testReceiptsWrittenBeforeStillValidate(): void {
		foreach ([
			['uid' => 'alice', 'key' => 'scope_files', 'before' => null, 'after' => '["9","45","120"]'],
			['uid' => 'alice', 'key' => 'scope_calendar', 'before' => '["11"]', 'after' => '[]'],
			['uid' => 'bob', 'key' => 'scope_tasks', 'before' => '[]', 'after' => null],
		] as $change) {
			// A scope receipt holds exactly one scope cell.
			$receipt = PolicyEventPayload::receipt('root', PolicyEventPayload::ACTION_SCOPE, '6', '7', [$change]);
			$this->assertSame([$change], $receipt['changes'], $change['key']);
		}
	}

	/** @return array<string, array{string, string}> */
	public static function foreignValues(): array {
		return [
			'calendar subscription key' => ['calendar', '["subscription:5"]'],
			'talk token in files' => ['files', '["abc123de"]'],
			'composite in tasks' => ['tasks', '["1:2"]'],
			'unregistered family' => ['contacts', '["5"]'],
			'unregistered empty family' => ['unknown-family', '[]'],
		];
	}

	#[DataProvider('foreignValues')]
	public function testAnotherShapeOrFamilyIsNeverAReceiptValue(string $module, string $value): void {
		$this->assertFalse(PolicyEventPayload::scopeItems($value, $module));
	}

	public function testAReceiptWithAForeignShapeIsRefused(): void {
		$this->expectException(\UnexpectedValueException::class);
		PolicyEventPayload::receipt('root', PolicyEventPayload::ACTION_SCOPE, '1', '2', [
			['uid' => 'alice', 'key' => 'scope_calendar', 'before' => null, 'after' => '["subscription:5"]'],
		]);
	}
}
