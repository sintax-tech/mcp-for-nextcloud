<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Policy;

use OCA\Mcp\Access\Policy\PolicyAuditContext;
use PHPUnit\Framework\TestCase;

/** Only explicitly registered personal actions suppress identity; all legacy projections remain unchanged. */
final class PolicyAuditContextTest extends TestCase {
	/** @return void Existing actor, target order/deduplication, revisions and receipt keys are byte-identical. */
	public function testLegacyAuditContextIsByteIdentical(): void {
		$payload = $this->payload('grants.undo');
		$payload['changes'] = [['uid' => 'alice'], ['gid' => 'staff'], ['uid' => 'alice'], ['key' => 'global']];
		$expected = ['app' => 'mcp', 'eventId' => str_repeat('a', 32), 'actor' => 'SECRET-ACTOR', 'scope' => 'grants.undo',
			'target' => ['alice', 'staff', null], 'fromRevision' => '1', 'revision' => '2',
			'receiptId' => null, 'undoOf' => str_repeat('b', 32), 'result' => 'committed'];
		self::assertSame(json_encode($expected), json_encode(PolicyAuditContext::forEvent(str_repeat('a', 32), $payload)));
	}

	/** @return void Personal actions expose neither actor nor target identity, raw rule snapshots or extra context. */
	public function testEveryExplicitPersonalActionHasOnlyOpaqueAuditMetadata(): void {
		foreach (PolicyAuditContext::PERSONAL_ACTIONS as $action) {
			$payload = $this->payload($action);
			$payload['changes'] = [['uid' => 'SECRET-OWNER', 'gid' => 'SECRET-GROUP', 'after' => 'SECRET-RID']];
			$payload['owner'] = 'SECRET-OWNER';
			$context = PolicyAuditContext::forEvent(str_repeat('a', 32), $payload);
			self::assertNull($context['actor']);
			self::assertSame([null], $context['target']);
			self::assertStringNotContainsString('SECRET', json_encode($context, JSON_THROW_ON_ERROR));
			self::assertSame(['app', 'eventId', 'actor', 'scope', 'target', 'fromRevision', 'revision', 'receiptId', 'undoOf', 'result'], array_keys($context));
		}
	}

	/** @return void No prefix or a forged private-looking action can silently gain redaction or lose auditing. */
	public function testUnknownPersonalLookingActionStaysOnTheAdministrativePath(): void {
		foreach (['event_exclusions.personal.unknown', 'unregistered.personal.update', 'personal', 'unknown'] as $action) {
			$context = PolicyAuditContext::forEvent(str_repeat('a', 32), $this->payload($action));
			self::assertSame('SECRET-ACTOR', $context['actor']);
			self::assertSame(['alice'], $context['target']);
		}
	}

	/** @return void Administrative item actions and unrelated legacy event actions retain their original actor. */
	public function testAdministrativeActionsNeverInheritPersonalPrivacyBySubstring(): void {
		foreach (['event_exclusions.admin.update', 'event_exclusions.admin.undo', 'collections.update', 'group_scope.undo'] as $action) {
			self::assertSame('SECRET-ACTOR', PolicyAuditContext::forEvent(str_repeat('a', 32), $this->payload($action))['actor']);
		}
	}

	/** @param string $action Exact candidate action. @return array Synthetic internal event; not native user data. */
	private function payload(string $action): array {
		return ['actor' => 'SECRET-ACTOR', 'action' => $action, 'changes' => [['uid' => 'alice']],
			'fromRevision' => '1', 'revision' => '2', 'receiptId' => null, 'undoOf' => str_repeat('b', 32)];
	}
}
