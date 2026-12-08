<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Integration\DavRecurrenceCapacity;
use OCA\Mcp\Modules\Calendar\Integration\EmbeddedCalDavServerFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\Xml\Property\Href;

/** Native-shaped principal properties are unavailable until the embedded auth plugin is pinned, as in the dispatcher. */
final class RecurrencePrincipalTest extends TestCase {
	/** @return iterable<string, array{list<string>}> Owner and explicit actor, with order deliberately varied. */
	public static function principals(): iterable {
		yield 'own calendar' => [['principals/users/alice']];
		yield 'shared calendar' => [['principals/users/bob', 'principals/users/alice']];
		yield 'actor does not depend on list order' => [['principals/users/alice', 'principals/users/bob']];
	}

	/** @param list<string> $principals Native scheduling principals. @return void Preview binds the authenticated actor before it reads addresses; no DAV write or delivery takes place. */
	#[DataProvider('principals')]
	public function testAdmissionPinsTheActorBeforeReadingAddresses(array $principals): void {
		[$adapter, $auth, $service] = $this->scene(true);
		$adapter->assertWritable('alice', $this->invitation(), null, $principals, true);
		self::assertSame('principals/users/alice', $auth->getCurrentPrincipal());
		self::assertSame(1, $service->reads);
	}

	/** @return void An embedded public server without a principal setter cannot silently supply someone else's scheduling addresses. */
	public function testServerWithoutPrincipalSetterFailsClosed(): void {
		[$adapter, , $service] = $this->scene(false);
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(RecurrenceCapacityTest::UNAVAILABLE);
		try { $adapter->assertWritable('alice', $this->invitation(), null, ['principals/users/alice'], true); }
		finally { self::assertSame(0, $service->reads); }
	}

	/** @return iterable<string, array{?string, list<string>}> Neither list order nor a supplied principal is proof of authentication. */
	public static function refusedContexts(): iterable {
		yield 'different session' => ['bob', ['principals/users/alice']];
		yield 'missing session' => [null, ['principals/users/alice']];
		yield 'empty principals' => ['alice', []];
		yield 'non-user principal' => ['alice', ['principals/groups/team', 'principals/users/alice']];
		yield 'empty user principal' => ['alice', ['principals/users/']];
	}

	/** @param string|null $sessionUid Active authenticated session. @param list<string> $principals Claimed scheduling identities. @return void Refusal precedes principal assignment and pure invitation reads. */
	#[DataProvider('refusedContexts')]
	public function testUntrustedPrincipalContextFailsClosed(?string $sessionUid, array $principals): void {
		[$adapter, $auth, $service] = $this->scene(true, $sessionUid);
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(RecurrenceCapacityTest::UNAVAILABLE);
		try { $adapter->assertWritable('alice', $this->invitation(), null, $principals, true); }
		finally { self::assertNull($auth->getCurrentPrincipal()); self::assertSame(0, $service->reads); }
	}

	/** @return void A suppressed request does not construct or authenticate a scheduling server. */
	public function testSuppressionDoesNotReadAddresses(): void {
		[$adapter, $auth, $service] = $this->scene(true);
		$adapter->assertWritable('alice', $this->invitation(), null, ['principals/users/alice'], false);
		self::assertNull($auth->getCurrentPrincipal());
		self::assertSame(0, $service->reads);
	}

	/** @param bool $canPin Whether the fresh embedded auth plugin exposes the native principal setter. @param string|null $sessionUid Active session UID, never inferred from principals. @return array{DavRecurrenceCapacity, AuthPlugin, object} Real adapter and Sabre server, with read-only native service doubles. */
	private function scene(bool $canPin, ?string $sessionUid = 'alice'): array {
		Translator::reset();
		if (!class_exists(\OCA\DAV\CalDAV\CalDavBackend::class, false)) { require_once __DIR__ . '/../../../stubs/OCA/DAV/CalDAV/CalDavBackend.php'; }
		$backend = new \OCA\DAV\CalDAV\CalDavBackend();
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueType')->willReturn(IAppConfig::VALUE_BOOL);
		$config->method('getValueBool')->willReturn(true);
		$service = new class {
			/** Number of pure last-occurrence reads, never send operations. */
			public int $reads = 0;
			/** @param mixed $calendar Native message. @return int A bounded native last-occurrence result. */
			public function getLastOccurrence($calendar): int { ++$this->reads; return 2000000000; }
		};
		$session = $this->createMock(\OCP\IUserSession::class);
		$user = $sessionUid === null ? null : $this->createMock(\OCP\IUser::class);
		if ($user !== null) { $user->method('getUID')->willReturn($sessionUid); }
		$session->method('getUser')->willReturn($user);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
			\OCA\DAV\CalDAV\CalDavBackend::class => $backend,
			IAppConfig::class => $config,
			LoggerInterface::class => new NullLogger(),
			\OCA\Mcp\Platform\Dav\Session::class => new \OCA\Mcp\Platform\Dav\Session($session),
			'OCA\\DAV\\CalDAV\\TipBroker' => PinnedTipBrokers::create('35'),
			'OCA\\DAV\\CalDAV\\Schedule\\IMipService' => $service,
			default => throw new \RuntimeException('Unexpected native service'),
		});
		$auth = $canPin ? new RecurrencePrincipalAuth() : new AuthPlugin();
		$server = new Server([new SimpleCollection('principals', [new SimpleCollection('users', [new SimpleCollection('alice'), new SimpleCollection('bob')])])]);
		$server->addPlugin($auth);
		$server->on('propFind', static function (PropFind $properties) use ($auth): void {
			if ($auth->getCurrentPrincipal() === 'principals/users/alice') {
				$properties->handle('{urn:ietf:params:xml:ns:caldav}calendar-user-address-set', new Href(['mailto:' . basename($properties->getPath()) . '@example.invalid']));
			}
		});
		RecurrencePrincipalServer::$server = $server;
		$factory = new EmbeddedCalDavServerFactory($container, RecurrencePrincipalServer::class);
		return [new DavRecurrenceCapacity($container, $factory), $auth, $service];
	}

	/** @return string Existing organizer/guest data, with no external resource or write. */
	private function invitation(): string {
		return str_replace('DTSTAMP:', "ORGANIZER:mailto:alice@example.invalid\r\nATTENDEE:mailto:carla@example.invalid\r\nDTSTAMP:", RecurrenceCapacityCases::calendar('RRULE:FREQ=DAILY;COUNT=2'));
	}
}

/** The same setter exposed by the supported native embedded auth plugins. */
final class RecurrencePrincipalAuth extends AuthPlugin {
	/** @param string|null $principal Authenticated principal. @return void Assigns the Sabre auth context. */
	public function setCurrentPrincipal(?string $principal): void { $this->currentPrincipal = $principal; }
}

/** Supplies only the isolated Sabre server to the real embedded-server factory. */
final class RecurrencePrincipalServer {
	/** Server supplied by the current test, never shared across requests. */
	public static Server $server;
	/** @param bool $public Native embedded constructor flag. */
	public function __construct(bool $public) {}
	/** @return Server Fresh test-owned server. */
	public function getServer(): Server { return self::$server; }
}
