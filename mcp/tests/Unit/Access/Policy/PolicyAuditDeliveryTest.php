<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Policy;

use OCA\Mcp\Access\Excluding\CollectionExclusionReceipt;
use OCA\Mcp\Access\Policy\{PolicyEventPayload, PolicyEventProcessor};
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopePayload;
use OCA\Mcp\Db\PolicyEventsMapper;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The real delivery path keeps legacy logs exact and refuses unknown actions before projecting them. */
final class PolicyAuditDeliveryTest extends TestCase {
	/** @return void User, group and app-wide events still produce the exact pre-extraction log context. */
	public function testLegacyDeliveryIsUnchanged(): void {
		$fx = new ScopeFixture($this);
		$undo = str_repeat('b', 32);
		$payloads = [
			PolicyEventPayload::audit('root', 'grants.undo', '1', '2', null, $undo,
				[['uid' => 'alice', 'key' => 'grant_notes_edit', 'before' => null, 'after' => '1']]),
			GroupScopePayload::audit('root', '1', '2', null, $undo, [['gid' => 'staff', 'module' => 'files', 'before' => null, 'after' => ['7']]]),
			CollectionExclusionReceipt::audit('root', '1', '2', null, $undo,
				[['key' => 'excluded_collections', 'before' => '{"v":1,"rules":[]}', 'after' => null]]),
		];
		foreach ($payloads as $index => $payload) {
			$id = str_repeat((string)($index + 1), 32);
			$fx->db->beginTransaction();
			$fx->events->append($id, PolicyEventsMapper::KIND_AUDIT, $payload);
			$fx->db->commit();
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects(self::once())->method('info')->with('MCP policy changed', ['app' => 'mcp', 'eventId' => $id,
				'actor' => 'root', 'scope' => $payload['action'], 'target' => [[$index === 0 ? 'alice' : 'staff', null][$index === 2 ? 1 : 0]],
				'fromRevision' => '1', 'revision' => '2', 'receiptId' => null, 'undoOf' => $undo, 'result' => 'committed']);
			$time = $this->createMock(ITimeFactory::class);
			$time->method('getTime')->willReturn($fx->now);
			self::assertTrue((new PolicyEventProcessor($fx->events, $fx->oauth, $logger, $time))->afterCommit([
				['id' => $id, 'kind' => PolicyEventsMapper::KIND_AUDIT, 'payload' => $payload],
			]));
		}
	}

	/** @return void Unknown private-looking actions fail validation; no success audit or raw identity is emitted. */
	public function testUnknownActionCannotSilentlyBecomeAPrivateSuccess(): void {
		$fx = new ScopeFixture($this);
		$id = str_repeat('a', 32);
		$payload = ['v' => 1, 'actor' => 'SECRET-OWNER', 'action' => 'event_exclusions.personal.unknown',
			'fromRevision' => '1', 'revision' => '2', 'receiptId' => null, 'undoOf' => null, 'changes' => []];
		$fx->db->beginTransaction();
		$fx->events->append($id, PolicyEventsMapper::KIND_AUDIT, $payload);
		$fx->db->commit();
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('info')->willReturnCallback(function (string $message, array $context): void {
			self::assertNotSame('MCP policy changed', $message);
			self::assertStringNotContainsString('SECRET', json_encode($context, JSON_THROW_ON_ERROR));
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn($fx->now);
		self::assertFalse((new PolicyEventProcessor($fx->events, $fx->oauth, $logger, $time))->afterCommit([
			['id' => $id, 'kind' => PolicyEventsMapper::KIND_AUDIT, 'payload' => $payload],
		]));
	}
}
