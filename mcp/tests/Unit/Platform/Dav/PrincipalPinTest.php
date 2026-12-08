<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Platform\Dav;

use OCA\Mcp\Platform\Dav\{PrincipalPin, Session};
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Auth\Plugin;
use Sabre\DAV\Server;

/** Shared DAV principal assignment is inseparable from the active authenticated session. */
final class PrincipalPinTest extends TestCase {
	/** @return iterable<string, array{string, ?string}> Actor/session mismatches refused before any assignment. */
	public static function mismatches(): iterable {
		yield 'foreign session' => ['alice', 'bob'];
		yield 'no session' => ['alice', null];
		yield 'empty actor' => ['', 'alice'];
		yield 'URI instead of actor UID' => ['principals/users/alice', 'alice'];
	}

	/** @param string $actor Explicit MCP actor UID. @param string|null $sessionUid Active native session. @return void A forged or absent actor never reaches the auth setter. */
	#[DataProvider('mismatches')]
	public function testSessionIsCheckedBeforePinning(string $actor, ?string $sessionUid): void {
		[$pin, $server, $auth] = $this->scene($sessionUid);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('DAV session mismatch');
		try { $pin->pin($server, $actor); } finally { self::assertNull($auth->getCurrentPrincipal()); }
	}

	/** @return void Correct session pins once; every caller may check the session again after its native operation. */
	public function testPinAndSubsequentSessionCheck(): void {
		[$pin, $server, $auth, $session] = $this->scene('alice');
		$pin->pin($server, 'alice');
		self::assertSame('principals/users/alice', $auth->getCurrentPrincipal());
		$session->user = null;
		$this->expectExceptionMessage('DAV session mismatch');
		$pin->assertActor('alice');
	}

	/** @return void Setter presence is insufficient: a public auth plugin that ignores the assignment fails closed. */
	public function testPrincipalMustBeReadBackExactly(): void {
		[$pin, $server] = $this->scene('alice', false);
		$this->expectExceptionMessage('DAV principal mismatch');
		$pin->pin($server, 'alice');
	}

	/** @return void A public server without the native setter cannot be used for an actor-bound operation. */
	public function testAuthWithoutSetterFailsClosed(): void {
		[$pin] = $this->scene('alice');
		$server = new Server(); $server->addPlugin(new Plugin());
		$this->expectExceptionMessage('DAV principal cannot be pinned');
		$pin->pin($server, 'alice');
	}

	/** @param string|null $uid Active session. @param bool $retains Whether the native-shaped setter retains the principal. @return array{PrincipalPin, Server, Plugin, object} Test-owned context. */
	private function scene(?string $uid, bool $retains = true): array {
		$user = $uid === null ? null : $this->createMock(IUser::class);
		if ($user !== null) { $user->method('getUID')->willReturn($uid); }
		$state = (object)['user' => $user];
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturnCallback(static fn () => $state->user);
		$auth = new class($retains) extends Plugin {
			/** @param bool $retains Whether the native setter retains the value. */
			public function __construct(private bool $retains) { parent::__construct(); }
			/** @param string $principal Claimed actor. @return void Native-shaped setter. */
			public function setCurrentPrincipal(string $principal): void { if ($this->retains) { $this->currentPrincipal = $principal; } }
		};
		$server = new Server(); $server->addPlugin($auth);
		return [new PrincipalPin(new Session($session)), $server, $auth, $state];
	}
}
