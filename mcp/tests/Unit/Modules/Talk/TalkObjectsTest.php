<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Talk\Integration\TalkObjects;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use PHPUnit\Framework\TestCase;

/** Unknown producers, hidden rooms and malformed identities do not become opaque inbox metadata. */
final class TalkObjectsTest extends TestCase {
	public function testUnknownAndUnselectedProducersAreOmittedWithoutNativeResolution(): void {
		$rooms = $this->createMock(ConversationResolver::class);
		$rooms->expects($this->never())->method('resolveForReading');
		$gate = $this->gate(['room1'], $rooms);
		foreach ([['unknown', 'room1'], ['chat', 'room2'], ['chat', 'room1/123'], ['room', 'ROOM1']] as [$type, $id]) $this->assertFalse($gate->allows('alice', $type, $id));
	}
	public function testEveryProvenProducerNeedsCurrentNativeReadAccess(): void {
		$rooms = $this->createMock(ConversationResolver::class);
		$rooms->expects($this->exactly(6))->method('resolveForReading')->with('alice', 'room1')->willReturn(ConversationScopeScene::room());
		$gate = $this->gate(['room1'], $rooms);
		foreach (['room', 'chat', 'call', 'reminder', 'recording', 'recording_information'] as $type) $this->assertTrue($gate->allows('alice', $type, 'room1'));
	}
	public function testUnrestrictedKeepsOpaqueMetadataWithoutAnOriginLookup(): void {
		$rooms = $this->createMock(ConversationResolver::class);
		$rooms->expects($this->never())->method('resolveForReading');
		$this->assertTrue($this->gate(null, $rooms)->allows('alice', 'unknown', 'opaque'));
	}
	public function testUnreadableScopeDoesNotBecomeAnOmittedNotification(): void {
		$gate = $this->gate(new PolicyUnavailable('unavailable'), $this->createMock(ConversationResolver::class));
		$this->expectException(PolicyUnavailable::class);
		$gate->allows('alice', 'unknown', 'opaque');
	}
	/** @param array|null|\Throwable $items scope @param ConversationResolver $rooms native ACL @return TalkObjects effective port */
	private function gate(array|null|\Throwable $items, ConversationResolver $rooms): TalkObjects {
		$policy = $this->createMock(GrantPolicy::class); $policy->method('granted')->with('alice', 'talk', 'read')->willReturn(true);
		$guests = $this->createMock(GuestRestrictions::class); $guests->method('allowsApp')->with('alice', 'spreed')->willReturn(true);
		$services = $this->createMock(TalkServices::class); $services->method('isEnabledFor')->with('alice')->willReturn(true);
		return new TalkObjects(ConversationScopeScene::scope($this, $items), $rooms, $policy, $guests, $services);
	}
}
