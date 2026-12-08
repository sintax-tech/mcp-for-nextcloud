<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding\Facade;

use OCA\Mcp\Access\Excluding\{ItemProtectionReadProvider, ItemProtectionSnapshotReader, ItemProtectionDirectoryFacade};
use OCA\Mcp\Access\Excluding\Cards\{CardNativeAdmission, CardProtectionCommands, CardProtectionUndo};
use OCA\Mcp\Access\Excluding\Events\{EventRuleNativeContext, EventRuleNativePreparation, EventRulePreparations, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Excluding\Facade\{FacadeSession, FacadeTargets, FacadeReceipts};
use OCA\Mcp\Access\Excluding\Personal\PersonalMarksFacade;
use OCA\Mcp\Access\Policy\Transactions\PolicyExecutionContract;
use OCA\Mcp\Tests\Unit\Access\Excluding\EventRuleFixture;
use OCP\{IGroupManager, IUser, IUserSession};
use PHPUnit\Framework\TestCase;

/** Shared doubles for native ports; Calendar mutations retain the real existing engine fixture. */
final class FacadeFixture {
	/** @var string Current native session UID. */
	public string $actor = 'alice';
	/** @var bool Current enabled state. */
	public bool $enabled = true;
	/** @var bool Native administrative membership. */
	public bool $admin = true;
	/** @var array<string,array> Bound family views, changed explicitly by routing tests. */
	public array $views = [];
	/** @var int Number of policy snapshot locks. */
	public int $reads = 0;
	/** @var EventRuleFixture Existing Calendar policy fixture. */
	public EventRuleFixture $events;
	/** @var CardProtectionCommands Native card command port double. */
	public CardProtectionCommands $cards;
	/** @var CardProtectionUndo Existing undo port double. */
	public CardProtectionUndo $cardUndo;
	/** @var CardNativeAdmission Native READ port double. */
	public CardNativeAdmission $native;
	/** @var FacadeSession Fresh session admission. */
	public FacadeSession $session;
	/** @var ItemProtectionSnapshotReader Shared reader under one existing lock port. */
	public ItemProtectionSnapshotReader $reader;
	/** @var EventRulePreparations Native Calendar preparation ports. */
	public EventRulePreparations $preparations;

	/** @param TestCase $test Owning PHPUnit test, without a second mutation engine. */
	public function __construct(TestCase $test) {
		$mock = static fn (string $class) => (new \ReflectionMethod($test, 'createMock'))->invoke($test, $class);
		$this->events = new EventRuleFixture($test);
		$this->cards = $mock(CardProtectionCommands::class);
		$this->cardUndo = $mock(CardProtectionUndo::class);
		$this->native = $mock(CardNativeAdmission::class);
		$user = $mock(IUser::class);
		$user->method('getUID')->willReturnCallback(fn () => $this->actor);
		$user->method('isEnabled')->willReturnCallback(fn () => $this->enabled);
		$session = $mock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $mock(IGroupManager::class);
		$groups->method('isAdmin')->willReturnCallback(fn () => $this->admin);
		$this->session = new FacadeSession($session, $groups);
		$execution = $mock(PolicyExecutionContract::class);
		$execution->method('underMutex')->willReturnCallback(function ($read) {
			$this->reads++;
			return $read();
		});
		$providers = [];
		foreach (['card', 'event', 'occurrence'] as $family) {
			$this->views[$family] = ['revision' => '0', 'entries' => [], 'marks' => [], 'status' => []];
			$provider = $mock(ItemProtectionReadProvider::class);
			$provider->method('family')->willReturn($family);
			$provider->method('snapshot')->willReturnCallback(fn () => $this->views[$family]);
			$providers[] = $provider;
		}
		$this->reader = new ItemProtectionSnapshotReader($execution, $providers);
		$preparations = [];
		foreach (['series', 'occurrence'] as $family) {
			$provider = $mock(EventRuleNativePreparation::class);
			$provider->method('family')->willReturn($family);
			$provider->method('prepare')->willReturnCallback(static fn ($actor, $selection) => new EventRuleNativeContext(
				$actor, 'shared-owner', $selection->baseSelection()->uid,
				$selection instanceof PersonalOccurrenceSelection ? $selection->rid : null, true,
			));
			$preparations[] = $provider;
		}
		$this->preparations = new EventRulePreparations($preparations);
	}

	/** @return PersonalMarksFacade Personal composition against the frozen ports. */
	public function personal(): PersonalMarksFacade {
		return new PersonalMarksFacade($this->session, $this->reader, new FacadeTargets($this->native, $this->preparations),
			$this->cards, $this->events->commands, $this->receipts());
	}

	/** @return ItemProtectionDirectoryFacade Administrative composition against the same reader and engine. */
	public function directory(): ItemProtectionDirectoryFacade {
		return new ItemProtectionDirectoryFacade($this->session, $this->reader, $this->cards,
			$this->events->commands, $this->events->references, $this->receipts());
	}

	/** @return FacadeReceipts Dispatch only; the family undo remains the final validator. */
	public function receipts(): FacadeReceipts {
		return new FacadeReceipts($this->events->policy->events, $this->cardUndo, $this->events->undo);
	}
}
