<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\ResourceScope;

use OCA\Mcp\Access\Policy\{GroupSourceClassifier, PolicyUnavailable};
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeSource;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/** Restriction admission is deliberately separate from the predicate that can grant. */
final class GroupScopeSourceTest extends TestCase {
	/** @return void LDAP can restrict while still being unable to grant or make anyone eligible. */
	public function testLdapRestrictionAdmissionDoesNotChangeTheGrantClassifier(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn () => ['team' => []], 'LDAP')]);
		(new GroupScopeSource($groups))->assertWritable('team');
		self::assertFalse((new GroupSourceClassifier($groups))->trusted('team'));
	}

	/** @return void Two sources for the same GID cannot silently collapse into a trusted identity. */
	public function testAmbiguousSourceIsUnavailable(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn () => ['team' => []]), new ArrayGroupBackend(fn () => ['team' => []], 'LDAP')]);
		$this->expectException(PolicyUnavailable::class);
		(new GroupScopeSource($groups))->assertWritable('team');
	}

	/** @return void A backend exception stays unavailable even when explicitly removing a stale restriction. */
	public function testDirectoryFailureNeverBecomesAnAbsentGroup(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willThrowException(new \RuntimeException('directory unavailable'));
		$this->expectException(PolicyUnavailable::class);
		(new GroupScopeSource($groups))->assertWritable('team', true);
	}
}
