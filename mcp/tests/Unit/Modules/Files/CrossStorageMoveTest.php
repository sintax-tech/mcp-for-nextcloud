<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess;
use OCA\Mcp\Modules\Files\Reorganization\MoveDestination;
use OCA\Mcp\Modules\Files\Reorganization\MoveInspection;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use PHPUnit\Framework\TestCase;

/** Destination-dependent grants are checked in every fresh inspection before native effects. */
final class CrossStorageMoveTest extends TestCase {
	/** @var FakeTree isolated actor tree */
	private FakeTree $tree;
	/** @var GrantPolicy per-request grant policy */
	private GrantPolicy $policy;
	/** @var bool explicit administrator decision */
	private bool $allowed = false;

	/** @return void seed two independent storages */
	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$this->tree->addFile('/alice/files/source.txt', 'original');
		$this->tree->addFolder('/alice/files/Team', ['storageId' => 'team', 'scope' => 'team']);
		$this->policy = $this->createMock(GrantPolicy::class);
	}

	/** @return void existing moves must not read the new grant */
	public function testSameStorageDoesNotReadTheAdditionalPolicy(): void {
		$this->policy->expects(self::never())->method('granted');
		$check = $this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/renamed.txt', userId: 'alice');
		self::assertFalse($check->crossStorage);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void missing administrator approval denies before touching either path */
	public function testCrossStorageRequiresItsOwnGrant(): void {
		$this->policy->expects(self::once())->method('granted')->with('alice', 'files', 'move_across')->willReturn(false);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('administrator');
		try {
			$this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		} finally {
			self::assertSame([], $this->tree->ops);
		}
	}

	/** @return void the supplemental grant permits inspection, never performs a move */
	public function testAllowedCrossStoragePlanIsReadOnly(): void {
		$this->policy->expects(self::once())->method('granted')->with('alice', 'files', 'move_across')->willReturn(true);
		$check = $this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		self::assertTrue($check->crossStorage);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void a later confirmation cannot reuse the plan's permission */
	public function testRevocationBetweenInspectionsDeniesConfirmation(): void {
		$this->policy->method('granted')->willReturnCallback(fn (): bool => $this->allowed);
		$this->allowed = true;
		$inspection = $this->inspection();
		$inspection->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		$this->allowed = false;
		$this->expectException(ToolFailure::class);
		try {
			$inspection->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		} finally {
			self::assertSame([], $this->tree->ops);
		}
	}

	/** @return void an unreadable policy never becomes an allow */
	public function testUnreadablePolicyPropagatesUnavailable(): void {
		$this->policy->method('granted')->willThrowException(new PolicyUnavailable('Policy unavailable'));
		$this->expectException(PolicyUnavailable::class);
		$this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
	}

	/** @return void there is no grant bypass when the actor or collaborator is absent */
	public function testMissingActorDeniesWithoutReadingAnotherUsersGrant(): void {
		$this->policy->expects(self::never())->method('granted');
		$this->expectException(ToolFailure::class);
		$this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt');
	}

	/** @return void native deletion permission is required because cross-storage fallback removes the source */
	public function testSourceMustBeNativelyDeletable(): void {
		$this->policy->method('granted')->willReturn(true);
		$this->tree->nodes['/alice/files/source.txt']['deletable'] = false;
		$this->expectException(ToolFailure::class);
		try {
			$this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		} finally {
			self::assertSame([], $this->tree->ops);
		}
	}

	/** @return void older Team folders sharing one storage keep the existing path without reading the new policy */
	public function testOlderTeamFoldersOnOneStorageDoNotReadTheAdditionalGrant(): void {
		$this->tree->nodes['/alice/files/source.txt']['scope'] = 'team';
		$this->tree->nodes['/alice/files/Team']['storageId'] = 'home';
		$this->policy->expects(self::never())->method('granted');
		$check = $this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		self::assertFalse($check->crossStorage);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void two distinct native group mounts remain an admitted pair */
	public function testTwoTeamFoldersAreSupportedWithTheAdditionalGrant(): void {
		$this->tree->nodes['/alice/files/source.txt']['scope'] = 'team';
		$this->tree->nodes['/alice/files/source.txt']['storageId'] = 'another-team';
		$this->policy->method('granted')->willReturn(true);
		$check = $this->inspection()->inspect($this->tree->rootFolder(), '/source.txt', '/Team/moved.txt', userId: 'alice');
		self::assertTrue($check->crossStorage);
		self::assertSame([], $this->tree->ops);
	}

	/** @return MoveInspection production inspector over native node doubles */
	private function inspection(): MoveInspection {
		return new MoveInspection(new MoveDestination(), crossStorage: new CrossStorageAccess($this->policy));
	}
}
