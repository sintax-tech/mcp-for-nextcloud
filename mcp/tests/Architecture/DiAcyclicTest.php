<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Architecture;

use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Platform\FileAccess\WriteVisibility;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Access\ResourceScope\NativeCalendars;
use OCA\Mcp\Modules\Calendar\Selftest\CalendarSelftestReader;
use OCA\Mcp\Tests\Architecture\Construction\{ConstructionGraph, Registrations, ServiceResolver};
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use LogicException;

/** Real internal construction, all factories and module roots, plus controls for every DI failure mode. */
final class DiAcyclicTest extends TestCase {
	/** Ports a composition resolves directly, before any tool consumes them: roots of the construction like the modules. */
	private const COMPOSITION_PORTS = [
		\OCA\Mcp\Access\Grants\NewsAvailability::class,
		\OCA\Mcp\Access\Grants\ActivityAvailability::class,
		\OCA\Mcp\Access\Grants\FormsAvailability::class,
		\OCA\Mcp\Access\Grants\TablesAvailability::class,
		\OCA\Mcp\Access\Grants\DeckMembershipAvailability::class,
		\OCA\Mcp\Access\Grants\MailToolsAvailability::class,
		\OCA\Mcp\Access\ResourceScope\MailObjectScope::class,
		\OCA\Mcp\Access\ResourceScope\NativeTalkConversations::class,
		\OCA\Mcp\Access\ResourceScope\TalkObjectScope::class,
		\OCA\Mcp\Modules\Talk\Locating\DirectRoomLookup::class,
		\OCA\Mcp\Modules\Talk\Reading\RoomCandidates::class,
		\OCA\Mcp\Modules\Talk\Initializing\FileRoomChecks::class,
		\OCA\Mcp\Access\ResourceScope\NativeMailAccounts::class,
		\OCA\Mcp\Access\Excluding\CollectionExclusions::class,
		\OCA\Mcp\Access\Excluding\CollectionResources::class,
		\OCA\Mcp\Access\Excluding\CalendarCollections::class,
		\OCA\Mcp\Access\Excluding\DeckCollections::class,
		\OCA\Mcp\Access\Excluding\CalendarObjectScope::class,

		\OCA\Mcp\Access\Excluding\Personal\PersonalMarks::class,
		\OCA\Mcp\Access\Excluding\ItemProtectionDirectory::class,
		\OCA\Mcp\Access\Excluding\Cards\CardProtections::class,
		\OCA\Mcp\Access\Excluding\Cards\CardProtectionCommands::class,
		\OCA\Mcp\Access\Excluding\Cards\CardProtectionUndo::class,
		\OCA\Mcp\Access\Excluding\Cards\CardNativeAdmission::class,
		\OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates::class,

		\OCA\Mcp\Platform\Meetings\MeetingCalendar::class,
		\OCA\Mcp\Platform\Meetings\MeetingTalk::class,
		\OCA\Mcp\Platform\Meetings\MeetingEventRead::class,
		\OCA\Mcp\Platform\MailCards\MailCardSource::class,
		\OCA\Mcp\Platform\MailCards\MailAttachmentSave::class,
		\OCA\Mcp\Platform\MailCards\DeckCardCreate::class,
		\OCA\Mcp\Platform\MyDay\MyDayCalendarRead::class,
		\OCA\Mcp\Platform\MyDay\MyDayTasksRead::class,
		\OCA\Mcp\Platform\MyDay\MyDayMailRead::class,
		\OCA\Mcp\Platform\MyDay\MyDayTalkRead::class,
	];

	/** @return void The read-only admin catalog resolves without an unbound execution interface or a write-engine alias. */
	public function testCollectionExclusionCatalogHasAutowirableReadDependencies(): void {
		$class = \OCA\Mcp\Access\Excluding\CollectionExclusionCatalog::class;
		self::assertInstanceOf($class, $this->resolver()->get($class));
	}

	private function resolver(?array $factories = null): ServiceResolver {
		return new ServiceResolver($factories ?? Registrations::capture($this), function (string $class): object {
			self::assertFalse(str_starts_with($class, 'OCA\\Mcp\\'), 'Internal services must never be doubled');
			self::assertContains($class, \OCA\Mcp\Tests\Architecture\Inventory\AppTree::json(__DIR__ . '/external-services.json'), 'Unreviewed external DI type');
			return $this->createMock($class);
		});
	}

	public function testEveryRegisteredFactoryAndEveryModuleRootIsConstructed(): void {
		$resolver = $this->resolver();
		$tools = [];
		foreach (Application::MODULES as $module) {
			self::assertTrue(is_subclass_of($module, \OCA\Mcp\Mcp\Tools\CatalogModule::class), $module);
			$tools = [...$tools, ...$module::catalog()];
		}
		// A catalog resolves its tools lazily: building them here proves every work class is autowired or registered.
		$resolver->resolveAll([...Application::MODULES, ...$tools, ...self::COMPOSITION_PORTS, \OCA\Mcp\Platform\Meetings\PreparationSources::class, \OCA\Mcp\Platform\MyDay\MyDaySources::class]);
		$sources = $resolver->get(\OCA\Mcp\Platform\Meetings\PreparationSources::class);
		self::assertSame(['calendar', 'mail', 'deck', 'files'], $sources->available());
		$myDay = $resolver->get(\OCA\Mcp\Platform\MyDay\MyDaySources::class);
		self::assertSame(['calendar', 'tasks', 'mail', 'talk'], $myDay->available());
		self::assertNotEmpty($tools);
		self::assertCount(20, Application::MODULES);
		$captured = array_keys($resolver->factories); $invoked = array_keys($resolver->invoked); sort($captured); sort($invoked);
		self::assertSame($captured, $invoked);
		self::assertNotEmpty($resolver->edges);
		ConstructionGraph::assertAcyclic(ConstructionGraph::constructors(array_keys($resolver->edges)));
		if ($proof = getenv('MCP_ARCH_DI_PROOF')) { file_put_contents($proof, json_encode(['external' => array_keys($resolver->externalTypes), 'factories' => $captured, 'constructed' => array_keys($resolver->edges)], JSON_PRETTY_PRINT)); }
	}

	/** @return void new move capabilities are real injected collaborators, never optional null defaults */
	public function testCrossStorageCollaboratorsAreInjectedIntoTheRealGraph(): void {
		$resolver = $this->resolver();
		$inspection = $resolver->get(\OCA\Mcp\Modules\Files\Reorganization\MoveInspection::class);
		$access = (new \ReflectionProperty($inspection, 'crossStorage'))->getValue($inspection);
		self::assertInstanceOf(\OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess::class, $access);
		self::assertSame($resolver->get(\OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess::class), $access);
		$context = $resolver->get(\OCA\Mcp\Modules\Files\Reorganization\CopyMoveContext::class);
		self::assertInstanceOf(\OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan::class, $context->crossStoragePlan);
		self::assertSame($resolver->get(\OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan::class), $context->crossStoragePlan);
	}

	public function testVisibilityCannotBecomeNullableOrDefaulted(): void {
		$parameters = (new ReflectionClass(LockAwareWrite::class))->getConstructor()->getParameters();
		$visibility = array_values(array_filter($parameters, static fn ($p) => $p->getName() === 'visibility'));
		self::assertCount(1, $visibility);
		self::assertSame(WriteVisibility::class, $visibility[0]->getType()->getName());
		self::assertFalse($visibility[0]->allowsNull());
		self::assertFalse($visibility[0]->isDefaultValueAvailable());
	}

	/** @return void Neither a Calendar nor a Deck consumer may construct without the global exclusion port. */
	public function testUnboundCollectionPolicyCannotBecomeAnUnrestrictedFallback(): void {
		$factories = Registrations::capture($this);
		unset($factories[\OCA\Mcp\Access\Excluding\CollectionExclusions::class]);
		$this->expectException(LogicException::class);
		$this->resolver($factories)->get(\OCA\Mcp\Modules\Deck\Checking\BoardScope::class);
	}

	/** @return void The real Calendar factory injects the same required policy reader as the Deck guard. */
	public function testCollectionConsumersShareTheRealPolicyReader(): void {
		$resolver = $this->resolver();
		$policy = $resolver->get(\OCA\Mcp\Access\Excluding\CollectionExclusions::class);
		self::assertInstanceOf(\OCA\Mcp\Access\Excluding\CollectionExclusionStore::class, $policy);
		foreach ([\OCA\Mcp\Modules\Deck\Checking\BoardScope::class, \OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess::class] as $consumer) {
			self::assertSame($policy, (new \ReflectionProperty($resolver->get($consumer), 'exclusions'))->getValue($resolver->get($consumer)));
		}
	}

	/** @return void No missing card reader can resolve into an empty policy or a permissive BoardScope. */
	public function testUnboundCardPolicyCannotBecomeAnUnrestrictedFallback(): void {
		$factories = Registrations::capture($this);
		unset($factories[\OCA\Mcp\Access\Excluding\Cards\CardProtections::class]);
		$this->expectException(LogicException::class);
		$this->resolver($factories)->get(\OCA\Mcp\Modules\Deck\Checking\BoardScope::class);
	}

	/** @return void Cross-family reads use the existing writer and the three real local providers, without another execution alias. */
	public function testItemProtectionReaderUsesTheSharedWriterAndAllFamilies(): void {
		$resolver = $this->resolver();
		$reader = $resolver->get(\OCA\Mcp\Access\Excluding\ItemProtectionSnapshotReader::class);
		self::assertSame($resolver->get(\OCA\Mcp\Access\Policy\PolicyWriter::class), (new \ReflectionProperty($reader, 'execution'))->getValue($reader));
		$providers = (new \ReflectionProperty($reader, 'providers'))->getValue($reader);
		self::assertSame(['card', 'event', 'occurrence'], array_keys($providers));
		self::assertInstanceOf(\OCA\Mcp\Access\Excluding\Cards\CardProtectionReadProvider::class, $providers['card']);
		self::assertInstanceOf(\OCA\Mcp\Access\Excluding\Events\CalendarEventProtectionProvider::class, $providers['event']);
		self::assertInstanceOf(\OCA\Mcp\Access\Excluding\Events\CalendarOccurrenceProtectionProvider::class, $providers['occurrence']);
	}

	public function testWrongBindingWithUnchangedKeyFails(): void {
		$factories = Registrations::capture($this);
		$factories[CalendarSelftestReader::class] = static fn () => new \stdClass();
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Wrong service type');
		$this->resolver($factories)->resolveAll(Application::MODULES);
	}

	public function testNewInvalidRegistrationCannotFallOutsideTheCoverageSet(): void {
		$factories = Registrations::capture($this);
		$factories[\OCA\Mcp\Platform\Numbers\DecimalCounter::class] = [self::class, 'wrongFactory'];
		$this->expectException(LogicException::class);
		$this->resolver($factories)->resolveAll(Application::MODULES);
	}

	public static function wrongFactory(): object { return new \stdClass(); }

	/**
	 * Mail, Deck and files may be unbound: the container still starts and the dossier lists only calendar.
	 *
	 * @return void
	 */
	public function testUnboundOptionalPreparationSourcesDoNotFailInitialize(): void {
		$factories = Registrations::capture($this);
		unset(
			$factories[\OCA\Mcp\Platform\Meetings\MeetingMailRead::class],
			$factories[\OCA\Mcp\Platform\Meetings\MeetingDeckRead::class],
			$factories[\OCA\Mcp\Platform\Meetings\MeetingFileRead::class],
		);
		$resolver = $this->resolver($factories);
		$tools = [];
		foreach (Application::MODULES as $module) {
			$tools = [...$tools, ...$module::catalog()];
		}
		$resolver->resolveAll([...Application::MODULES, ...$tools, ...self::COMPOSITION_PORTS, \OCA\Mcp\Platform\Meetings\PreparationSources::class]);
		$sources = $resolver->get(\OCA\Mcp\Platform\Meetings\PreparationSources::class);
		self::assertSame(['calendar'], $sources->available());
		self::assertInstanceOf(\OCA\Mcp\Platform\Meetings\MeetingEventRead::class, $sources->events());
		self::assertNull($sources->mail());
		self::assertNull($sources->deck());
		self::assertNull($sources->files());
	}

	public function testMissingPortsFailWithoutGenericInternalDoubles(): void {
		foreach ([\OCA\Mcp\Mcp\Confirmation\PrivateCreationBoundary::class, \OCA\Mcp\Mcp\Apps\InstanceBranding::class, \OCA\Mcp\Platform\FileAccess\AttachmentFiles::class, \OCA\Mcp\Platform\FileAccess\FileHold::class, \OCA\Mcp\Modules\Mail\MailAttachmentCopies::class, \OCA\Mcp\Platform\FileAccess\NewFileDestination::class, \OCA\Mcp\Platform\FileAccess\FileReplacement::class, \OCA\Mcp\Mcp\Resources\FileTextResource::class, WriteVisibility::class, NativeCalendars::class, \OCA\Mcp\Access\ResourceScope\NativeNotes::class, \OCA\Mcp\Access\ResourceScope\NotesObjectScope::class, \OCA\Mcp\Access\Guests\NativeGuests::class, \OCA\Mcp\Mcp\Resources\NoteResource::class, \OCA\Mcp\Platform\Dav\CalDavObjects::class, \OCA\Mcp\Platform\Dav\CalDavWrite::class, \OCA\Mcp\Platform\Dav\MetadataServer::class, \OCA\Mcp\Access\ResourceScope\ScopedCalendarLookup::class, \OCA\Mcp\Access\References\ReadableDeckCard::class, \OCA\Mcp\Access\References\ReadableCalendarEvent::class, ...self::COMPOSITION_PORTS] as $port) {
			$factories = Registrations::capture($this); unset($factories[$port]);
			try { $this->resolver($factories)->get($port); self::fail('Missing port resolved'); }
			catch (LogicException $error) { self::assertStringContainsString('Missing internal binding', $error->getMessage()); }
		}
	}

	public function testFactoryOnlyCycleAndInterfaceBindingCycleFail(): void {
		foreach ([
			['A' => static fn ($c) => $c->get('B'), 'B' => static fn ($c) => $c->get('A')],
			['I' => static fn ($c) => $c->get('Implementation'), 'Implementation' => static fn ($c) => $c->get('I')],
		] as $factories) {
			try { $this->resolver($factories)->get(array_key_first($factories)); self::fail('Cycle accepted'); }
			catch (LogicException $error) { self::assertStringContainsString('Construction cycle:', $error->getMessage()); }
		}
	}

	public function testReflectionConstructorCycleAndInterfaceBindingCycleFail(): void {
		try { ConstructionGraph::assertAcyclic(ConstructionGraph::constructors([ConstructorCycleA::class, ConstructorCycleB::class])); self::fail('Reflected constructor cycle accepted'); }
		catch (LogicException $error) { self::assertStringContainsString(ConstructorCycleA::class, $error->getMessage()); }
		$factories = [ConstructorPort::class => static fn ($c) => $c->get(ConstructorPortImplementation::class)];
		$this->expectException(LogicException::class);
		$this->resolver($factories)->get(ConstructorPort::class);
	}

	public function testGraphControlsAndDeferredClosureDoNotInventCycles(): void {
		ConstructionGraph::assertAcyclic(['A' => ['B'], 'B' => ['C']]);
		$lazy = new ServiceResolver([\stdClass::class => static fn ($c) => (object)['later' => static fn () => $c->get(\stdClass::class)]], static fn () => new \stdClass());
		self::assertInstanceOf(\stdClass::class, $lazy->get(\stdClass::class));
		$this->expectException(LogicException::class);
		ConstructionGraph::assertAcyclic(['A' => ['B'], 'B' => ['A']]);
	}
	/** @return void Every Notes tool pipeline and resource uses the same decorator, never the raw repository. */
	public function testAllNotesEntriesReceiveTheScopedRepository(): void {
		$resolver = $this->resolver();
		$repository = $resolver->get(\OCA\Mcp\Modules\Notes\Locating\NotesRepository::class);
		self::assertInstanceOf(\OCA\Mcp\Modules\Notes\Locating\ScopedNotesRepository::class, $repository);
		foreach ([...\OCA\Mcp\Modules\Notes\NotesToolCatalog::TOOLS, \OCA\Mcp\Mcp\Resources\NoteResource::class] as $entry) {
			$pending = [$resolver->get($entry)];
			$seen = [];
			$found = false;
			while ($pending !== []) {
				$object = array_pop($pending);
				if (isset($seen[spl_object_id($object)])) { continue; }
				$seen[spl_object_id($object)] = true;
				if ($object instanceof \OCA\Mcp\Modules\Notes\Locating\NotesRepository) {
					self::assertSame($repository, $object, $entry);
					$found = true;
					continue;
				}
				foreach ((new ReflectionClass($object))->getProperties() as $property) {
					if ($property->isStatic() || !$property->isInitialized($object)) { continue; }
					$value = $property->getValue($object);
					if (is_object($value) && str_starts_with($value::class, 'OCA\\Mcp\\Modules\\Notes\\')) { $pending[] = $value; }
				}
			}
			self::assertTrue($found, 'No scoped Notes repository in ' . $entry);
		}
	}

}

final class ConstructorCycleA { public function __construct(public ConstructorCycleB $b) {} }
final class ConstructorCycleB { public function __construct(public ConstructorCycleA $a) {} }
interface ConstructorPort {}
final class ConstructorPortImplementation implements ConstructorPort { public function __construct(public ConstructorPort $port) {} }
