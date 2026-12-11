<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Calendar\CalendarModule;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Integration\{EmbeddedCalDavServerFactory, SchedulingAddresses};
use OCA\Mcp\Modules\Calendar\Locating\{Classification, EventExpander, EventRepository};
use OCA\Mcp\Modules\Calendar\Presentation\{AgendaView, EventMapper};
use OCA\Mcp\Modules\Calendar\Reading\ListEventsHandler;
use OCA\Mcp\Modules\Calendar\Tools\ListEvents;
use OCA\Mcp\Platform\Dav\Session;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{CalendarTestCase, ScopeStub};
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IConfig, IUserSession};
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Sabre\DAV\Auth\Plugin as AuthPlugin;
use Sabre\DAV\{PropFind, Server, SimpleCollection};
use Sabre\DAV\Xml\Property\Href;

/** The Agenda and fallback text share the same Calendar read and occurrence admission. */
final class AgendaChatContractTest extends CalendarTestCase {
	/** @return void Only the list's admitted occurrences are present, with the corresponding public fields. */
	public function testTextAndViewHaveTheSameAdmittedTargets(): void {
		$period = new DateTimeImmutable('first Sunday of November 2026 14:00:00 UTC');
		$this->putEvent(3, 'participant', $period, "ATTENDEE;PARTSTAT=ACCEPTED:mailto:alice+home@example.invalid\nATTENDEE:mailto:bob-secret@example.invalid");
		$this->putEvent(3, 'informative', $period->modify('+1 hour'));
		$this->putEvent(3, 'redacted', $period->modify('+2 hours'), "CLASS:CONFIDENTIAL\nATTENDEE;PARTSTAT=ACCEPTED:mailto:alice+home@example.invalid\nLOCATION:Hidden room");
		$this->putEvent(3, 'private', $period->modify('+3 hours'), 'CLASS:PRIVATE');
		$this->putEvent(3, 'excluded', $period->modify('+4 hours'), 'CATEGORIES:Hidden');
		$this->putEvent(2, 'outsideScope', $period);
		$this->scope->restrict('calendar', ['3']);
		$this->store->calendars[self::ALICE][2]['color'] = '#336699';
		$rule = new EventExclusionRule(str_repeat('1', 32), EventExclusionIdentity::administrative('common', 'excluded', 'bob'), 1);
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([$rule], []);

		$registry = $this->agendaRegistry();
		$args = ['from' => $period->modify('-1 day')->format(DATE_ATOM), 'to' => $period->modify('+1 day')->format(DATE_ATOM)];
		$text = $registry->call('calendar_list_events', $args, 'alice');
		$app = $registry->call('calendar_list_events', $args, 'alice', true);
		self::assertSame($text['content'], $app['content']);
		self::assertArrayNotHasKey('structuredContent', $text);
		$items = self::json($text);
		self::assertSame(['participant', 'informative', 'redacted'], array_column($items, 'uid'));
		$view = $app['structuredContent']['agenda'];
		self::assertSame('America/New_York', $view['timeZone']);
		self::assertSame('-04:00', substr($view['navigation']['day']['current']['from'], -6));
		self::assertSame('-05:00', substr($view['navigation']['day']['next']['to'], -6));
		$rows = $view['events'];
		$public = array_flip(['calendar', 'start', 'end', 'allDay', 'summary', 'availability']);
		self::assertSame(array_map(static fn ($row) => array_intersect_key($row, $public), $items),
			array_map(static fn ($row) => array_intersect_key($row, $public), $rows));
		self::assertSame(['participant', 'informative'], array_column($rows, 'uid'));
		self::assertTrue($rows[0]['participates']);
		self::assertTrue($rows[1]['informative']);
		self::assertTrue($rows[2]['redacted']);
		self::assertArrayNotHasKey('participates', $rows[2]);
		self::assertArrayNotHasKey('uid', $rows[2]);
		self::assertSame('#336699', $rows[0]['color']);
		$serialized = json_encode($view, JSON_THROW_ON_ERROR);
		foreach (['bob-secret', 'alice+home', 'Hidden room', 'Title redacted', 'Title private', 'Title excluded', 'outsideScope'] as $private) {
			self::assertStringNotContainsString($private, $serialized);
		}
		$published = array_column($registry->list('alice', true), null, 'name')['calendar_list_events'];
		self::assertSame(['resourceUri' => ChatAppResources::AGENDA_URI, 'visibility' => ['model', 'app']], $published['_meta']['ui']);
	}

	/** @param int $calendar Store fixture calendar. @param string $uid Occurrence identity.
	 * @param DateTimeImmutable $start Time in UTC. @param string $properties Optional native flags. */
	private function putEvent(int $calendar, string $uid, DateTimeImmutable $start, string $properties = ''): void {
		$this->store->addObject($calendar, $uid . '.ics', self::ics("UID:$uid\nSUMMARY:Title $uid\nDTSTART:"
			. $start->format('Ymd\THis\Z') . "\nDTEND:" . $start->modify('+30 minutes')->format('Ymd\THis\Z') . "\n" . $properties));
	}

	/** @return ToolRegistry Production tool, listing and visibility paths over a controlled native boundary. */
	private function agendaRegistry(): ToolRegistry {
		$users = $this->users();
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($users->get('alice'));
		$dav = new Server([new SimpleCollection('principals', [new SimpleCollection('users', [new SimpleCollection('alice')])])]);
		$dav->addPlugin(new class extends AuthPlugin {
			/** @param string|null $principal Authenticated actor in the test peer. */
			public function setCurrentPrincipal(?string $principal): void { $this->currentPrincipal = $principal; }
		});
		$dav->on('propFind', static fn (PropFind $find) => $find->handle('{urn:ietf:params:xml:ns:caldav}calendar-user-address-set',
			new Href(['mailto:alice+home@example.invalid'])));
		AgendaChatTestServer::$server = $dav;
		$native = $this->createStub(ContainerInterface::class);
		$native->method('get')->willReturn(new Session($session));
		$addresses = new SchedulingAddresses($native, new EmbeddedCalDavServerFactory($native, AgendaChatTestServer::class));
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturn('America/New_York');
		$view = new AgendaView(new UserTimezone($config), $users, $addresses);
		$classification = new Classification();
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));
		$events = new EventRepository($this->store, $classification, EventRuleDoubles::fromRaw($this, fn () => $this->eventPolicyRaw));
		$handler = new ListEventsHandler(ScopeStub::access($this->store, $this->scope), $this->store, $events, $classification,
			new EventExpander(), new EventMapper(), new DateInput(), $clock, new NullLogger(), agenda: $view);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn(new ListEvents($handler));
		$policy = $this->createStub(GrantPolicy::class);
		$policy->method('grantedAny')->willReturnCallback(static fn ($uid, $module, $operations) => in_array('read', $operations, true));
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		return new ToolRegistry([new CalendarModule($container)], $policy, $apps, $users, new NullLogger());
	}
}

/** Serves the actor's aliases through a native-shaped Sabre test peer. */
final class AgendaChatTestServer {
	public static Server $server;

	/** @return Server In-memory server bound by the production factory. */
	public function getServer(): Server { return self::$server; }
}
