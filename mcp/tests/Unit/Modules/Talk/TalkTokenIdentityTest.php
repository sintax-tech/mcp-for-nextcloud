<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\ResourceScope\Identity\TalkTokenIdentity;
use PHPUnit\Framework\TestCase;

/** The full native route shape, not just today's narrower random generator alphabet. */
final class TalkTokenIdentityTest extends TestCase {
	public function testExactNativeTokensAndSipIdentitiesArePreserved(): void {
		$identity = \OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies::for('talk');
		$this->assertInstanceOf(TalkTokenIdentity::class, $identity);
		foreach (['room', '0011', '0123456789', str_repeat('z', 30)] as $id) $this->assertTrue($identity->accepts($id), $id);
		foreach (['', 'abc', str_repeat('a', 31), 'ROOM1', ' room1', "room1\n", 'room/1', 'røom1', 'room-1'] as $id) $this->assertFalse($identity->accepts($id));
		$this->assertSame(strcmp('0011', '1111'), $identity->compare('0011', '1111'));
	}
}
