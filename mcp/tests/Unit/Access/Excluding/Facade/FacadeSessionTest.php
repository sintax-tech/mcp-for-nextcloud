<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Facade\FacadeSession;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\{IGroupManager, IUser, IUserSession};
use PHPUnit\Framework\TestCase;

/** Session admission precedes any policy/native work and is repeated by effect callbacks. */
final class FacadeSessionTest extends TestCase {
	/** @var string Current session identity. */
	private string $uid = 'alice';
	/** @var bool Live enabled state. */
	private bool $enabled = true;
	/** @var bool Native administrative admission. */
	private bool $admin = false;

	/** @return FacadeSession Native session and administrative predicates, without a user lookup. */
	private function guard(): FacadeSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturnCallback(fn (): string => $this->uid);
		$user->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(fn (): bool => $this->admin);
		return new FacadeSession($session, $groups);
	}

	/** @return void Byte-distinct actors and disabled sessions never reach the supplied operation. */
	public function testForeignAndDisabledSessionsAreRefusedBeforeWork(): void {
		$guard = $this->guard(); $calls = 0;
		foreach (['foreign', 'disabled'] as $case) {
			$this->enabled = $case !== 'disabled';
			try {
				$guard->personal($case === 'foreign' ? 'Alice' : 'alice', function () use (&$calls): array { $calls++; return []; });
				self::fail('Unadmitted operation executed');
			} catch (InvalidArgumentException $e) {
				self::assertSame('Item protection unavailable', $e->getMessage());
			}
		}
		self::assertSame(0, $calls);
	}

	/** @return void Entries derive their actor from the session; a client never selects another administrator. */
	public function testAdministrativeOperationsUseTheEnabledNativeAdmin(): void {
		$guard = $this->guard();
		try { $guard->administrative(null, static fn (): array => []); self::fail('Non-admin admitted'); }
		catch (InvalidArgumentException) { self::assertFalse($this->admin); }
		$this->admin = true;
		self::assertSame(['actor' => 'alice'], $guard->administrative(null, static fn (string $actor): array => ['actor' => $actor]));
		$this->expectException(InvalidArgumentException::class);
		$guard->administrative('root', static fn (): array => []);
	}

	/** @return void A live session change invalidates a later prepare callback without caching its old admission. */
	public function testPrepareAdmissionReadsTheSessionAgain(): void {
		$guard = $this->guard();
		$guard->assertPersonal('alice');
		$this->uid = 'bob';
		$this->expectException(InvalidArgumentException::class);
		$guard->assertPersonal('alice');
	}

	/** @return void Indeterminate policy is propagated intact, including its uncertainty bit. */
	public function testPolicyUnavailableDoesNotBecomeAFalseOrGenericDenial(): void {
		$error = new PolicyUnavailable('Policy unavailable', true);
		try { $this->guard()->personal('alice', static function () use ($error): array { throw $error; }); self::fail('Failure hidden'); }
		catch (PolicyUnavailable $caught) { self::assertSame($error, $caught); }
	}
}
