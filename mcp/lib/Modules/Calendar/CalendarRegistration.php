<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar;

use OCA\Mcp\Access\Excluding\{CalendarCollections, CalendarObjectScope, CollectionExclusions};
use OCA\Mcp\Access\Excluding\Events\{EventRuleActivation, EventRuleConfig, EventRuleDocument, EventRulePreparations, EventRuleRegistry, EventRuleTransaction, PersonalEventSource};
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventCandidates;
use OCA\Mcp\Modules\Calendar\Integration\CalendarSeriesNativePreparation;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventSource;
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Excluding\Personal\OccurrenceAdmissionReferences;
use OCA\Mcp\Access\Excluding\Events\{OccurrenceNativeAdmission, PersonalOccurrenceReferences};
use OCA\Mcp\Modules\Calendar\Integration\CalendarOccurrenceAdmission;
use OCA\Mcp\Modules\Calendar\Integration\{NativePersonalOccurrenceCandidates, NativePersonalOccurrenceDescriptions};
use OCA\Mcp\Modules\Calendar\Locating\{EventExpander, OccurrenceRecurrenceIdReader};
use OCA\Mcp\Modules\Calendar\Integration\{CalendarCollectionMetadata, CalendarNotificationCollections};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\References\ReadableCalendarEvent;
use OCA\Mcp\Access\ResourceScope\NativeCalendars;
use OCA\Mcp\Access\ResourceScope\ScopedCalendarLookup;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Calendar\Integration\CalendarAvailability;
use OCA\Mcp\Modules\Calendar\Integration\NativeAvailability;
use OCA\Mcp\Modules\Calendar\Integration\DavCalendarSelftestReader;
use OCA\Mcp\Modules\Calendar\Integration\DavCalendarStore;
use OCA\Mcp\Modules\Calendar\Integration\DavIndexedRange;
use OCA\Mcp\Modules\Calendar\Integration\DavInvitationForecast;
use OCA\Mcp\Modules\Calendar\Integration\DavRecurrenceCapacity;
use OCA\Mcp\Modules\Calendar\Integration\DavSubscriptionStore;
use OCA\Mcp\Modules\Calendar\Integration\EmbeddedCalDavServerFactory;
use OCA\Mcp\Modules\Calendar\Integration\MeetingEventSupplement;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\PolicySplitExclusionGate;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Modules\Calendar\Locating\SplitExclusionGate;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionAccess;
use OCA\Mcp\Modules\Calendar\Locating\SubscriptionStore;
use OCA\Mcp\Modules\Calendar\Reading\ListEventsHandler;
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationForecast;
use OCA\Mcp\Modules\Calendar\Selftest\CalendarSelftestReader;
use OCA\Mcp\Modules\Calendar\Writing\CalendarDav;
use OCA\Mcp\Modules\Calendar\Writing\EmbeddedDavDispatcher;
use OCA\Mcp\Modules\Calendar\Writing\IndexedRange;
use OCA\Mcp\Modules\Calendar\Writing\RecurrenceCapacity;
use OCA\Mcp\Platform\Dav\CalDavObjects;
use OCA\Mcp\Platform\Dav\CalDavWrite;
use OCA\Mcp\Platform\Dav\Session;
use OCA\Mcp\Platform\Meetings\MeetingCalendar;
use OCA\Mcp\Platform\Meetings\MeetingEventRead;
use OCA\Mcp\Platform\MyDay\MyDayCalendarRead;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IConfig;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Server;

/**
 * The DI of the Calendar module. Its tools and work classes are built by the container from their constructors; what
 * needs a binding is the calendar enumeration Access declares, the two ports the module writes and reads CalDAV
 * through, the dispatcher that builds one embedded CalDAV server per operation, and the reader of the optional
 * selftest, and the event step of a meeting. The module has no capability probe.
 */
final class CalendarRegistration implements ModuleRegistration {
	/**
	 * {@inheritDoc}
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(AvailabilitySource::class, static fn (ContainerInterface $c): AvailabilitySource => $c->get(NativeAvailability::class));
		$context->registerService(CalendarAvailability::class, static fn (ContainerInterface $c): CalendarAvailability => new CalendarAvailability($c));
		$context->registerService(CalendarObjectScope::class, static fn (ContainerInterface $c): CalendarObjectScope => $c->get(CalendarNotificationCollections::class));
		$context->registerService(CalendarCollections::class, static fn (ContainerInterface $c): CalendarCollections => $c->get(CalendarCollectionMetadata::class));
		$context->registerService(NativeCalendars::class, static fn (ContainerInterface $c): NativeCalendars => $c->get(NativeCalendarsAdapter::class));
		$context->registerService(CalendarSelftestReader::class, static fn (ContainerInterface $c): CalendarSelftestReader => new DavCalendarSelftestReader($c));
		$context->registerService(EventRulePreparations::class, static fn (ContainerInterface $c): EventRulePreparations => new EventRulePreparations([
			$c->get(CalendarSeriesNativePreparation::class),
			$c->get(CalendarOccurrenceAdmission::class),
		]));
		$context->registerService(EventRuleTransaction::class, static fn (ContainerInterface $c): EventRuleTransaction => new EventRuleTransaction(
			$c->get(PolicyWriter::class), $c->get(EventRuleConfig::class), $c->get(EventRuleActivation::class), $c->get(\OCP\AppFramework\Utility\ITimeFactory::class),
		));
		$context->registerService(PersonalEventCandidates::class, static fn (ContainerInterface $c): PersonalEventCandidates => $c->get(NativePersonalEventCandidates::class));
		$context->registerService(EventRuleDocument::class, static fn (ContainerInterface $c): EventRuleDocument => new EventRuleDocument(EventRuleRegistry::calendar()));
		$context->registerService(PersonalEventSource::class, static fn (ContainerInterface $c): PersonalEventSource => new NativePersonalEventSource(
			static fn (): Server => (new EmbeddedCalDavServerFactory($c))->create(), $c->get(IUserSession::class),
		));
		$context->registerService(OccurrenceNativeAdmission::class, static fn (ContainerInterface $c): OccurrenceNativeAdmission => $c->get(CalendarOccurrenceAdmission::class));
		$context->registerService(OccurrenceAdmissionReferences::class, static fn (ContainerInterface $c): OccurrenceAdmissionReferences => $c->get(PersonalOccurrenceReferences::class));
		$context->registerService(PersonalOccurrenceCandidates::class, static function (ContainerInterface $c): PersonalOccurrenceCandidates {
			$source = $c->get(PersonalEventSource::class);
			$expander = new EventExpander();
			$ids = new OccurrenceRecurrenceIdReader();
			return new NativePersonalOccurrenceCandidates($source, $expander, $ids,
				new NativePersonalOccurrenceDescriptions($source, $c->get(IUserSession::class), $expander, $ids));
		});
		$context->registerService(CalendarDav::class, static fn (ContainerInterface $c): CalendarDav => $c->get(EmbeddedDavDispatcher::class));
		$context->registerService(SubscriptionStore::class, static fn (ContainerInterface $c): SubscriptionStore => new DavSubscriptionStore($c));
		$context->registerService(ScopedCalendarAccess::class, static fn (ContainerInterface $c): ScopedCalendarAccess => new ScopedCalendarAccess(
			$c->get(CalendarAccess::class), $c->get(GrantPolicy::class), $c->get(SubscriptionAccess::class), $c->get(CollectionExclusions::class),
		));
		// DavCalendarStore resolves CalDavBackend lazily (the app container falls back to the server one) on first use.
		$context->registerService(CalendarStore::class, static fn (ContainerInterface $c): CalendarStore => new DavCalendarStore($c));
		$context->registerService(RecurrenceCapacity::class, static fn (ContainerInterface $c): RecurrenceCapacity => new DavRecurrenceCapacity($c));
		// A series is split only when neither it nor any of its occurrences is protected for the actor.
		$context->registerService(SplitExclusionGate::class, static fn (ContainerInterface $c): SplitExclusionGate => new PolicySplitExclusionGate());
		$context->registerService(InvitationForecast::class, static fn (ContainerInterface $c): InvitationForecast => new DavInvitationForecast($c));
		$context->registerService(IndexedRange::class, static fn (ContainerInterface $c): IndexedRange => new DavIndexedRange($c));
		// The dispatcher builds one embedded CalDAV server per operation, so building the module never
		// loads the DAV app; a DAV app that fails to load only breaks the calendar writes.
		$context->registerService(EmbeddedDavDispatcher::class, static fn (ContainerInterface $c): EmbeddedDavDispatcher => new EmbeddedDavDispatcher(
			// The non-public embedded server, the one that takes a principal from CustomPrincipalPlugin instead of
			// answering with principals/system/public; the factory knows the Nextcloud 31 class as well.
			static fn (): Server => (new EmbeddedCalDavServerFactory($c))->create(),
			new Session($c->get(IUserSession::class)),
			$c->get(IConfig::class),
			$c->get(LoggerInterface::class),
		));
		$context->registerService(CalDavObjects::class, static fn (ContainerInterface $c): CalDavObjects => $c->get(CalendarStore::class));
		$context->registerService(CalDavWrite::class, static fn (ContainerInterface $c): CalDavWrite => $c->get(CalendarDav::class));
		$context->registerService(ScopedCalendarLookup::class, static fn (ContainerInterface $c): ScopedCalendarLookup => $c->get(ScopedCalendarAccess::class));
		$context->registerService(ReadableCalendarEvent::class, static fn (ContainerInterface $c): ReadableCalendarEvent => $c->get(CalendarEventReference::class));
		$context->registerService(MeetingCalendar::class, static fn (ContainerInterface $c): MeetingCalendar => $c->get(CalendarMeetingSteps::class));
		$context->registerService(MeetingEventRead::class, static fn (ContainerInterface $c): MeetingEventRead => new CalendarMeetingEvents(
			$c->get(ToolAccess::class),
			$c->get(ListEventsHandler::class),
			$c->get(MeetingEventSupplement::class),
		));
		$context->registerService(MyDayCalendarRead::class, static fn (ContainerInterface $c): MyDayCalendarRead => $c->get(CalendarMyDay::class));
	}

	/**
	 * @return list<class-string<CapabilityProbe>> none: every Calendar tool exists wherever the app does
	 */
	public function probes(): array {
		return [];
	}
}
