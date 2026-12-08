<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use OCA\Mcp\Access\ResourceScope\Groups\GroupScopePayload;
use OCA\Mcp\Access\Policy\PolicyEventPayload;
use OCA\Mcp\Db\PolicyEventsMapper;
use PHPUnit\Framework\TestCase;

/** Group receipts retain their typed subject, rather than reusing a user's scope change. */
final class GroupScopePayloadTest extends TestCase {
	/** @return void Valid group payloads round-trip, and forged UID, action, identity and revision fields fail. */
	public function testOnlyTheExactGroupReceiptShapeIsAccepted(): void {
		$valid = GroupScopePayload::receipt('root', '1', '2', ['gid' => 'alice', 'module' => 'files', 'before' => null, 'after' => ['1']]);
		self::assertSame($valid, GroupScopePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $valid));
		self::assertSame($valid, PolicyEventPayload::validate(PolicyEventsMapper::KIND_RECEIPT, $valid));
		$mutants = [];
		$mutants[] = array_replace($valid, ['action' => 'scope.update']);
		$mutants[] = array_replace($valid, ['revision' => '3']);
		$mutants[] = array_replace($valid, ['actor' => '']);
		$mutants[] = array_replace($valid, ['changes' => [['uid' => 'alice', 'module' => 'files', 'before' => null, 'after' => []]]]);
		$mutants[] = array_replace($valid, ['changes' => [['gid' => 'alice', 'module' => 'files', 'before' => null, 'after' => ['01']]]]);
		$mutants[] = array_replace($valid, ['changes' => [['gid' => 'alice', 'module' => 'files', 'before' => null, 'after' => null]]]);
		$mutants[] = array_replace($valid, ['changes' => [...$valid['changes'], ...$valid['changes']]]);
		foreach ($mutants as $payload) {
			try { GroupScopePayload::validate(PolicyEventsMapper::KIND_RECEIPT, $payload); self::fail('Invalid receipt accepted'); }
			catch (\UnexpectedValueException) {}
		}
	}
}
