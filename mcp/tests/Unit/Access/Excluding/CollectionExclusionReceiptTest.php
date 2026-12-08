<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use OCA\Mcp\Access\Excluding\CollectionExclusionReceipt;
use OCA\Mcp\Access\Policy\PolicyEventPayload;
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/** Global collection receipts never masquerade as user cells or restore unrelated app configuration. */
final class CollectionExclusionReceiptTest extends TestCase {
	private const RULES = '{"v":1,"rules":[{"ruleId":"rule-a","kind":"deck.board","resourceId":"7","createdAt":1796120000}]}';

	/** @return void Exact raw absence survives the typed receipt and the shared event validator. */
	public function testReceiptPreservesMissingSettingWithoutSentinelUser(): void {
		$payload = CollectionExclusionReceipt::receipt('root', '1', '2', null, self::RULES);
		self::assertSame('collections.update', $payload['action']);
		self::assertSame([['key' => 'excluded_collections', 'before' => null, 'after' => self::RULES]], $payload['changes']);
		self::assertSame($payload, PolicyEventPayload::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
		self::assertSame($payload, CollectionExclusionReceipt::validate(PolicyEventsMapper::KIND_RECEIPT, $payload));
	}

	/** @return void A forged app key, UID, revision, action or raw snapshot cannot reach the undo writer. */
	public function testOnlyTheStrictExclusionShapeIsAccepted(): void {
		$payload = CollectionExclusionReceipt::receipt('root', '1', '2', null, self::RULES);
		$mutants = [array_replace($payload, ['action' => 'grants.update']), array_replace($payload, ['revision' => '3']),
			array_replace($payload, ['actor' => '']), array_replace($payload, ['extra' => true])];
		foreach ([['key' => 'service_enabled'], ['key' => 'logs_groups'], ['uid' => null], ['uid' => 'root'],
			['after' => '{"v":2,"rules":[]}'], ['before' => ''], ['before' => self::RULES]] as $change) {
			$mutants[] = array_replace($payload, ['changes' => [array_replace($payload['changes'][0], $change)]]);
		}
		$mutants[] = array_replace($payload, ['changes' => []]);
		$mutants[] = array_replace($payload, ['changes' => [...$payload['changes'], ...$payload['changes']]]);
		foreach ($mutants as $mutant) {
			try {
				CollectionExclusionReceipt::validate(PolicyEventsMapper::KIND_RECEIPT, $mutant);
				self::fail('Forged collection receipt accepted');
			} catch (UnexpectedValueException) {
				self::assertTrue(true);
			}
		}
	}

	/** @return void Delegation for exclusions must not widen the existing global undo whitelist. */
	public function testExistingReceiptActionsStillRejectAppCells(): void {
		foreach (['service_enabled', 'logs_groups', 'excluded_collections'] as $key) {
			try {
				PolicyEventPayload::receipt('root', 'grants.update', '1', '2', [['uid' => null, 'key' => $key, 'before' => null, 'after' => '1']]);
				self::fail('App configuration smuggled into grant receipt');
			} catch (UnexpectedValueException) {
				self::assertTrue(true);
			}
		}
	}
	/** @return void Save audits link their receipt; undo audits preserve deletion and cannot invent another receipt. */
	public function testAuditLinksAndUndoAbsenceAreStrict(): void {
		$id = str_repeat('a', 32);
		$save = CollectionExclusionReceipt::audit('root', '1', '2', $id, null);
		self::assertSame([], $save['changes']);
		self::assertSame($id, $save['receiptId']);
		self::assertSame($save, PolicyEventPayload::validate(PolicyEventsMapper::KIND_AUDIT, $save));
		$change = ['key' => 'excluded_collections', 'before' => self::RULES, 'after' => null];
		$undo = CollectionExclusionReceipt::audit('root', '2', '3', null, $id, [$change]);
		self::assertSame('collections.undo', $undo['action']);
		self::assertSame([$change], $undo['changes']);
		self::assertSame($undo, PolicyEventPayload::validate(PolicyEventsMapper::KIND_AUDIT, $undo));
		foreach ([array_replace($undo, ['receiptId' => $id]), array_replace($undo, ['undoOf' => null]),
			array_replace($undo, ['changes' => []]), array_replace($save, ['receiptId' => 'bad']),
			array_replace($save, ['changes' => [$change]])] as $mutant) {
			try {
				CollectionExclusionReceipt::validate(PolicyEventsMapper::KIND_AUDIT, $mutant);
				self::fail('Invalid audit links accepted');
			} catch (UnexpectedValueException) {
				self::assertTrue(true);
			}
		}
	}

}
