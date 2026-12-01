<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Guests\ExternalStorageReading;
use OCA\Mcp\Access\Guests\NativeGuests;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Access\ResourceScope\FilesScope;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCP\App\IAppManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The protection the Files DAV property reports: a refusal proven by any step is excluded, a step that could not be
 * read without a refusal is unknown, and reachable needs every step read and allowed. The tools' fail-closed gates are
 * not used here, so a failure never becomes a proven exclusion or a reachable node.
 */
final class EffectiveProtectionTest extends TestCase {
	/** @var list<string>|null|false scope items; false makes items() throw PolicyUnavailable */
	private array|null|false $items = null;
	/** @var list<string>|false candidate ids of the node; false makes candidates() throw */
	private array|false $candidates = ['42', '7'];
	/** @var bool|null Guests answer for alice */
	private ?bool $guestsHide = false;
	/** @var string|false mount type of the node; false makes getMountType() throw */
	private string|false $mountType = 'local';
	private bool $configurationValid = true;
	private bool $visible = true;
	/** @var string|false reason of explain(); false makes explain() throw */
	private string|false $reason = VisibilityGuard::EXPLAINED_TAG_DIRECT;
	private int $itemReads = 0;
	private string $revision = '0';
	private int $explains = 0;

	public function testEveryStepReadAndAllowedIsReachable(): void {
		$this->assertSame(EffectiveProtection::REACHABLE, $this->protection()->of('alice', $this->node()));
		$this->items = ['7'];
		$this->assertSame(EffectiveProtection::REACHABLE, $this->protection()->of('alice', $this->node()));
		$this->mountType = 'external';
		$this->assertSame(EffectiveProtection::REACHABLE, $this->protection()->of('alice', $this->node()), 'external storage allowed by Guests');
		$this->mountType = 'local';
		$this->guestsHide = true;
		$this->assertSame(EffectiveProtection::REACHABLE, $this->protection()->of('alice', $this->node()), 'internal storage');
		$this->assertSame(0, $this->explains, 'no explanation for a visible node');
	}

	/** @return iterable<string, array{\Closure(self): void}> one proven refusal per step */
	public static function provenRefusals(): iterable {
		yield 'empty scope' => [static function (self $t): void { $t->items = []; }];
		yield 'outside the scope' => [static function (self $t): void { $t->items = ['99']; }];
		yield 'guest on external storage' => [static function (self $t): void { $t->guestsHide = true; $t->mountType = 'external'; }];
		yield 'tag on the node' => [static function (self $t): void { $t->visible = false; }];
		yield 'tag on a folder' => [static function (self $t): void { $t->visible = false; $t->reason = VisibilityGuard::EXPLAINED_TAG_FOLDER; }];
		yield 'tag above a share' => [static function (self $t): void { $t->visible = false; $t->reason = VisibilityGuard::EXPLAINED_TAG_SHARE_ORIGIN; }];
		yield 'backup of an excluded node' => [static function (self $t): void { $t->visible = false; $t->reason = VisibilityGuard::EXPLAINED_BACKUP; }];
	}

	/** @param \Closure(self): void $arrange */
	#[DataProvider('provenRefusals')]
	public function testAProvenRefusalIsExcluded(\Closure $arrange): void {
		$arrange($this);
		$this->assertSame(EffectiveProtection::EXCLUDED, $this->protection()->of('alice', $this->node()));
	}

	/** @return iterable<string, array{\Closure(self): void}> one unreadable step per case */
	public static function unreadableSteps(): iterable {
		yield 'scope unavailable' => [static function (self $t): void { $t->items = false; }];
		yield 'chain unresolved' => [static function (self $t): void { $t->items = ['7']; $t->candidates = false; }];
		yield 'Guests unreadable, internal storage' => [static function (self $t): void { $t->guestsHide = null; }];
		yield 'Guests unreadable, external storage' => [static function (self $t): void { $t->guestsHide = null; $t->mountType = 'external'; }];
		yield 'mount type unreadable' => [static function (self $t): void { $t->guestsHide = true; $t->mountType = false; }];
		yield 'invalid exclusion configuration' => [static function (self $t): void { $t->configurationValid = false; }];
		yield 'exclusion not evaluated' => [static function (self $t): void { $t->visible = false; $t->reason = VisibilityGuard::EXPLAINED_NOT_EVALUATED; }];
		yield 'explanation of an invalid configuration' => [static function (self $t): void { $t->visible = false; $t->reason = VisibilityGuard::EXPLAINED_INVALID_CONFIGURATION; }];
		yield 'explanation failed' => [static function (self $t): void { $t->visible = false; $t->reason = false; }];
	}

	/** @param \Closure(self): void $arrange */
	#[DataProvider('unreadableSteps')]
	public function testAnUnreadableStepWithoutRefusalIsUnknown(\Closure $arrange): void {
		$arrange($this);
		$this->assertSame(EffectiveProtection::UNKNOWN, $this->protection()->of('alice', $this->node()));
	}

	/** A proven refusal wins over another step that could not be read. */
	public function testAProvenRefusalBeatsAnUnknownStep(): void {
		$this->items = false;
		$this->visible = false;
		$this->assertSame(EffectiveProtection::EXCLUDED, $this->protection()->of('alice', $this->node()));
		$this->items = ['99'];
		$this->guestsHide = null;
		$this->assertSame(EffectiveProtection::EXCLUDED, $this->protection()->of('alice', $this->node()));
	}

	/** A listing reads the scope once per user even when that scope is unavailable. */
	public function testTheScopeIsReadOncePerUser(): void {
		$protection = $this->protection();
		$protection->of('alice', $this->node());
		$protection->of('alice', $this->node());
		self::assertSame(1, $this->itemReads);
		$this->items = false;
		$protection = $this->protection();
		$protection->of('bob', $this->node());
		$protection->of('bob', $this->node());
		self::assertSame(2, $this->itemReads);
	}

	/** A group save has no UID invalidation; a later snapshot must replace a cached protection answer. */
	public function testTheScopeIsReadFromTheCurrentSnapshot(): void {
		$protection = $this->protection();
		self::assertSame(EffectiveProtection::REACHABLE, $protection->of('alice', $this->node()));
		$this->items = [];
		$this->revision = '1';
		self::assertSame(EffectiveProtection::EXCLUDED, $protection->of('alice', $this->node()));
		self::assertSame(2, $this->itemReads);
		$this->items = false;
		$this->revision = '2';
		self::assertSame(EffectiveProtection::UNKNOWN, $protection->of('alice', $this->node()));
		self::assertSame(3, $this->itemReads);
	}

	/** The answer is one of three words: nothing about the step, the tag or the folder that decided it. */
	public function testTheAnswerCarriesNoReason(): void {
		$this->visible = false;
		$this->reason = VisibilityGuard::EXPLAINED_TAG_FOLDER;
		$answer = $this->protection()->of('alice', $this->node());
		$this->assertContains($answer, [EffectiveProtection::EXCLUDED, EffectiveProtection::REACHABLE, EffectiveProtection::UNKNOWN]);
		$this->assertStringNotContainsString('tag', $answer);
	}

	/** @return EffectiveProtection the protection over doubles driven by the fields of this test */
	private function protection(): EffectiveProtection {
		$guard = $this->createMock(VisibilityGuard::class);
		$guard->method('isConfigurationValid')->willReturnCallback(fn (): bool => $this->configurationValid);
		$guard->method('isVisible')->willReturnCallback(fn (): bool => $this->visible);
		$guard->method('explain')->willReturnCallback(function (): array {
			$this->explains++;
			if ($this->reason === false) {
				throw new RuntimeException('explanation failed');
			}
			return ['reason' => $this->reason, 'folder' => null];
		});
		$scope = $this->createMock(FilesScope::class);
		$scope->method('snapshot')->willReturnCallback(function (): \OCA\Mcp\Access\ResourceScope\ScopeGuard {
			$this->itemReads++;
			return \OCA\Mcp\Tests\Unit\Access\ResourceScope\FilesScopes::snapshot($this, $this->items);
		});
		$scope->method('candidates')->willReturnCallback(function (): array {
			if ($this->candidates === false) {
				throw new RuntimeException('chain unresolved');
			}
			return $this->candidates;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturnCallback(function (string $app): bool {
			if ($this->guestsHide === null) {
				throw new RuntimeException('Guests unreadable');
			}
			return $app === 'guests';
		});
		$nativeGuests = $this->createMock(NativeGuests::class);
		$nativeGuests->method('isGuest')->willReturn(true);
		$nativeGuests->method('allowExternalStorage')->willReturnCallback(fn (): bool => !$this->guestsHide);
		$guests = new ExternalStorageReading($apps, $nativeGuests);
		$state = $this->createMock(\OCA\Mcp\Db\PolicyStateMapper::class);
		$state->method('state')->willReturnCallback(fn (): array => ['revision' => $this->revision, 'lock_seq' => '0', 'auth_epoch' => '0']);
		return new EffectiveProtection($guard, $scope, $guests, new \OCA\Mcp\Access\ResourceScope\ProtectionScopeSnapshots($scope, $state));
	}

	/** @return Node a node whose mount type comes from {@see self::$mountType} */
	private function node(): Node {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getMountType')->willReturnCallback(function (): string {
			if ($this->mountType === false) {
				throw new RuntimeException('mount unreadable');
			}
			return $this->mountType;
		});
		$node = $this->createMock(Node::class);
		$node->method('getMountPoint')->willReturn($mount);
		return $node;
	}
}
