<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use DateTime;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\{DeckObjectScope, MailObjectScope, TalkObjectScope};
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailObjectAccounts};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Notifications\Integration\{NotificationsDismissal, NotificationsGateway, NotificationsSurface};
use OCA\Mcp\Tests\Unit\Tools\Mail\FakeMailApp;
use OCP\{IUser, IUserSession};
use OCP\Notification\{IManager, INotification};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;

/** Real inbox adapters and the Mail ownership port agree on list, preview and effect admission. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailNotificationInboxTest extends TestCase {
	/** @return iterable<string,array{string}> push and missing-row shapes from each supported pin */
	public static function pins(): iterable { yield 'NC34' => ['34']; yield 'NC35' => ['35']; }

	/** @param string $pin native signature pin @return void hidden accounts and opaque Mail objects do not reach the projection */
	#[DataProvider('pins')]
	public function testListOnlyIncludesOwnedSelectedQuotasAndUnrelatedApps(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('12'), 8 => $this->row('11'), 7 => $this->row('11', 'account_delegation'),
			6 => $this->row('13'), 5 => $this->row('11', 'future'), 4 => $this->row('11', 'notice', 'files_sharing')]);
		$result = $w->inbox->latest('alice', 20);
		self::assertSame([8, 4], array_column($result['items'], 'id'));
		self::assertFalse($result['truncated']);
		self::assertStringNotContainsString('secret', json_encode($result, JSON_THROW_ON_ERROR));
		self::assertSame(0, $w->handler->deletes);
		self::assertSame([], $w->push->calls);
	}

	/** @param string $pin native signature pin @return void a hidden row cannot expose its existence through the shared truncation signal */
	#[DataProvider('pins')]
	public function testHiddenOnlyPageMatchesAnEmptyInboxAtLimitOne(string $pin): void {
		$empty = $this->open($pin, [])->inbox->latest('alice', 1);
		self::assertSame(['items' => [], 'truncated' => false], $empty);
		foreach (['mail', 'deck'] as $app) {
			$hidden = $this->open($pin, [9 => $this->row('12', 'quota_depleted', $app)]);
			self::assertSame($empty, $hidden->inbox->latest('alice', 1), $app);
		}
		$visible = $this->open($pin, [9 => $this->row('11')])->inbox->latest('alice', 1);
		self::assertSame([9], array_column($visible['items'], 'id'));
		self::assertFalse($visible['truncated'], 'one visible item fits without reaching the native ceiling');
	}

	/** @param string $pin native signature pin @return void filtering precedes the public cut and preserves a conservative signal at the native ceiling */
	#[DataProvider('pins')]
	public function testOlderVisibleRowsSurviveHiddenRowsBeforeTheRequestedCut(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('12'), 8 => $this->row('11'), 7 => $this->row('12'),
			6 => $this->row('11'), 5 => $this->row('11'), 4 => $this->row('11')]);
		$page = $w->inbox->latest('alice', 3);
		self::assertSame([8, 6, 5], array_column($page['items'], 'id'));
		self::assertTrue($page['truncated'], 'an older admitted item remains after the cut');
		$fits = $this->open($pin, [9 => $this->row('11'), 8 => $this->row('11'), 7 => $this->row('11')])->inbox->latest('alice', 3);
		self::assertSame([9, 8, 7], array_column($fits['items'], 'id'));
		self::assertFalse($fits['truncated']);
		$rows = [];
		foreach (range(201, 2) as $id) { $rows[$id] = $this->row('12'); }
		$rows[1] = $this->row('11');
		$capped = $this->open($pin, $rows)->inbox->latest('alice', 1);
		self::assertSame([1], array_column($capped['items'], 'id'), 'the expanded native prefix reaches the admitted row after 200 hidden ones');
		self::assertFalse($capped['truncated'], 'the expanded prefix ends after the admitted row');
	}

	/** @param string $pin native signature pin @return void stale Mail quotas cannot take down unrelated apps or allow a Mail deletion */
	#[DataProvider('pins')]
	public function testDisabledMailLeavesTalkDeckAndFilesNotificationsAvailable(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('11'), 8 => $this->row('11', 'notice', 'spreed'),
			7 => $this->row('11', 'notice', 'deck'), 6 => $this->row('11', 'notice', 'files_sharing')]);
		$w->accounts->enabled = false;
		$w->state->deckAllowed = true;
		$page = $w->inbox->latest('alice', 3);
		self::assertSame([8, 7, 6], array_column($page['items'], 'id'));
		self::assertFalse($page['truncated']);
		self::assertFalse($w->dismiss->describe('alice', 9)['found']);
		self::assertSame('absent', $w->dismiss->apply('alice', 9)['outcome']);
		self::assertArrayHasKey(9, $w->handler->rows);
		self::assertSame(0, $w->handler->deletes);
		self::assertSame([], $w->push->calls);
	}

	/** @param string $pin native signature pin @return void all absence cases have the same plan/receipt and skip delete and push */
	#[DataProvider('pins')]
	public function testHiddenMissingAndForeignIdsAreIndistinguishable(string $pin): void {
		$worlds = [$this->open($pin, []), $this->open($pin, [9 => $this->row('12')]),
			$this->open($pin, [9 => $this->row('11', 'quota_depleted', 'mail', 'bob')]),
			$this->open($pin, [9 => $this->row('13')]), $this->open($pin, [9 => $this->row('11', 'account_delegation')])];
		$plan = $worlds[0]->dismiss->describe('alice', 9);
		$receipt = $worlds[0]->dismiss->apply('alice', 9);
		self::assertFalse($plan['found']);
		self::assertSame('absent', $receipt['outcome']);
		foreach ($worlds as $w) {
			self::assertSame($plan, $w->dismiss->describe('alice', 9));
			self::assertSame($receipt, $w->dismiss->apply('alice', 9));
			self::assertSame(0, $w->handler->deletes);
			self::assertSame([], $w->push->calls);
		}
	}

	/** @param string $pin native signature pin @return void revocation after preview removes admission before any effect */
	#[DataProvider('pins')]
	public function testRevocationBetweenPreviewAndEffectLeavesTheNativeRow(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('11')]);
		self::assertTrue($w->dismiss->describe('alice', 9)['found']);
		$w->state->items = [];
		self::assertSame('absent', $w->dismiss->apply('alice', 9)['outcome']);
		self::assertArrayHasKey(9, $w->handler->rows);
		self::assertSame(0, $w->handler->deletes);
		self::assertSame([], $w->push->calls);
		$w->state->items = ['account:11'];
		self::assertSame('dismissed', $w->dismiss->apply('alice', 9)['outcome']);
		self::assertSame(1, $w->handler->deletes);
		self::assertSame([['alice', [9], 'mail']], $w->push->calls);
		self::assertSame('absent', $w->dismiss->apply('alice', 9)['outcome']);
		self::assertSame(1, $w->handler->deletes);
	}

	/** @param string $pin native signature pin @return void neither adapter converts an unreadable Mail policy into legacy admission */
	#[DataProvider('pins')]
	public function testUnavailableMailPolicyStopsListPreviewAndEffect(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('11')]);
		$w->state->available = false;
		foreach ([fn () => $w->inbox->latest('alice', 20), fn () => $w->dismiss->describe('alice', 9), fn () => $w->dismiss->apply('alice', 9)] as $call) {
			try { $call(); self::fail('Unreadable policy was admitted'); }
			catch (PolicyUnavailable) { self::assertSame(0, $w->handler->deletes); self::assertSame([], $w->push->calls); }
		}
	}

	/** @param string $pin native signature pin @return void unrestricted legacy Mail objects remain listable and dismissible without account lookups */
	#[DataProvider('pins')]
	public function testUnrestrictedMailPreservesDelegationBehavior(string $pin): void {
		$w = $this->open($pin, [9 => $this->row('foreign', 'account_delegation')]);
		$w->state->items = null;
		self::assertSame([9], array_column($w->inbox->latest('alice', 20)['items'], 'id'));
		self::assertTrue($w->dismiss->describe('alice', 9)['found']);
		self::assertSame('dismissed', $w->dismiss->apply('alice', 9)['outcome']);
		self::assertSame([], $w->accounts->journal->getArrayCopy());
	}

	/** @param string $pin native signature pin @param array<int,INotification> $rows inbox rows @return stdClass mutable policy and native counters */
	private function open(string $pin, array $rows): stdClass {
		foreach (['Exceptions/NotificationNotFoundException', 'Push'] as $source) { require_once __DIR__ . '/../../../fixtures/notifications-native/' . $pin . '/' . $source . '.php'; }
		$w = new stdClass();
		$w->state = (object)['items' => ['account:11'], 'available' => true, 'deckAllowed' => false];
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('assertReadable')->willReturnCallback(static function () use ($w): void { if (!$w->state->available) throw new PolicyUnavailable(); });
		$policy->method('scopeItems')->willReturnCallback(static fn (): ?array => $w->state->items);
		$policy->method('inScope')->willReturnCallback(static fn (string $uid, string $module, string $id): bool => $w->state->items === null || in_array($id, $w->state->items, true));
		$policy->method('grantedAny')->willReturn(true);
		$w->accounts = (new FakeMailApp())->withAccount(11, 'alice', 'Selected', 'alice@example.com')->withAccount(12, 'alice', 'Hidden', 'hidden@example.com')->withAccount(13, 'bob', 'Foreign', 'bob@example.com');
		$objects = new MailObjectAccounts(new MailResourceScope($policy), $policy, new MailGateway($w->accounts));
		$w->handler = new class($rows) {
			/** @var int actual native delete calls */
			public int $deletes = 0;
			/** @param array<int,INotification> $rows native owned inbox */
			public function __construct(public array $rows) {}
			/** @param INotification $filter actor filter @param int $limit native page size @return array<int,INotification> latest owned rows */
			public function get(INotification $filter, int $limit = 25): array { return array_slice(array_filter($this->rows, static fn (INotification $n): bool => $n->getUser() === $filter->getUser()), 0, $limit, true); }
			/** @param int $id row id @param string $user owner @return INotification owned row or native not-found exception */
			public function getById(int $id, string $user): INotification {
				if (!isset($this->rows[$id]) || $this->rows[$id]->getUser() !== $user) { $class = NotificationsSurface::NOT_FOUND; throw new $class(); }
				return $this->rows[$id];
			}
			/** @param int $id row id @param string $user owner @param INotification|null $n loaded row @return bool deletion receipt */
			public function deleteById(int $id, string $user, ?INotification $n = null): bool { $this->deletes++; unset($this->rows[$id]); return true; }
		};
		$w->push = new class {
			/** @var list<array> pushed actor/id/app tuples */
			public array $calls = [];
			/** @param string $user owner @param array|null $ids deleted ids @param string $app origin @return void record the device effect */
			public function pushDeleteToDevice(string $user, ?array $ids, string $app = ''): void { $this->calls[] = [$user, $ids, $app]; }
		};
		$c = $this->createStub(ContainerInterface::class);
		$deck = $this->createStub(DeckObjectScope::class); $deck->method('allows')->willReturnCallback(static fn (): bool => $w->state->deckAllowed);
		// This Mail fixture leaves Talk unrestricted; its admission port is now mandatory for spreed rows.
		$talk = $this->createStub(TalkObjectScope::class); $talk->method('allows')->willReturn(true);
		$c->method('get')->willReturnCallback(static fn (string $id): object => match ($id) { \OCA\Mcp\Access\Excluding\CollectionExclusions::class => new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions(), MailObjectScope::class => $objects, TalkObjectScope::class => $talk, DeckObjectScope::class => $deck, NotificationsSurface::HANDLER => $w->handler, NotificationsSurface::PUSH => $w->push, default => throw new \LogicException($id) });
		$c = new \OCA\Mcp\Tests\Unit\Modules\Deck\CardProtectionContainer($c, new \OCA\Mcp\Tests\Unit\Modules\Deck\NoCardProtections($this));
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->row('', '', '', 'alice', 0));
		$session = $this->createStub(IUserSession::class); $session->method('getImpersonatingUserID')->willReturn(null);
		$user = $this->createStub(IUser::class); $user->method('getUID')->willReturn('alice'); $session->method('getUser')->willReturn($user);
		$surface = new NotificationsSurface($w->handler::class);
		self::assertTrue($surface->supported()); self::assertTrue($surface->dismissSupported());
		$w->inbox = new NotificationsGateway($c, $manager, $surface);
		$w->dismiss = new NotificationsDismissal($c, $surface, $session, $policy);
		return $w;
	}

	/** @param string $account native quota id @param string $subject native subject @param string $app origin @param string $user owner @param int $time epoch for the empty filter @return INotification opaque row whose parameters must never be rendered */
	private function row(string $account, string $subject = 'quota_depleted', string $app = 'mail', string $user = 'alice', int $time = 1800000000): INotification {
		$n = $this->createMock(INotification::class);
		foreach (['getUser' => $user, 'getApp' => $app, 'getObjectType' => $app === '' ? '' : 'quota', 'getObjectId' => $account,
			'getSubject' => $subject, 'getMessage' => '', 'getDateTime' => new DateTime('@' . $time)] as $method => $value) { $n->method($method)->willReturn($value); }
		foreach (['getSubjectParameters', 'getMessageParameters', 'getParsedSubject', 'getParsedMessage'] as $method) { $n->expects(self::never())->method($method); }
		return $n;
	}
}
