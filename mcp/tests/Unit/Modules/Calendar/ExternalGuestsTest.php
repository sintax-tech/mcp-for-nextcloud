<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Composing\AttendeeResolver;
use OCA\Mcp\Modules\Calendar\Composing\ExternalGuestAdmission;
use OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/** Opt-in guest parsing without revealing undiscoverable local accounts. */
final class ExternalGuestsTest extends TestCase {
	/** @return void The original attendees resolver still refuses plain email addresses. */
	public function testAttendeesRetainsLegacyRefusal(): void {
		$this->expectException(CalendarArgumentException::class);
		(new AttendeeResolver($this->users()))->resolve(['outside@example.net'], 'alice');
	}

	/** @return void A visible email is internal, while hidden and nonexistent emails follow identical external paths. */
	public function testVisibleAccountWinsAndHiddenAccountIsExternal(): void {
		$users = $this->users();
		$users->expects(self::never())->method('getByEmail');
		$search = $this->createMock(ISearch::class);
		$search->method('search')->willReturnCallback(static fn ($value) => [
			['exact' => ['users' => $value === 'bob@example.net' ? [['value' => ['shareWith' => 'bob']]] : []]], false,
		]);
		$resolver = $this->resolver($users, $search, true);
		$resolved = $resolver->resolve(['hidden@example.net', 'missing@example.net'], 'alice');
		self::assertSame(['external', 'external'], array_column($resolved, 'kind'));
		$hidden = $resolved[0];
		$missing = $resolved[1];
		unset($hidden['uid'], $hidden['email'], $hidden['displayName'], $missing['uid'], $missing['email'], $missing['displayName']);
		self::assertSame($hidden, $missing);
		$this->expectException(CalendarArgumentException::class);
		$this->expectExceptionMessage('Use attendees');
		$resolver->resolve(['bob@example.net'], 'alice');
	}

	/** @return void The native invitation switch is needed only when sending is requested. */
	public function testDisabledImipRefusesOnlyRequestedInvitations(): void {
		$resolver = $this->resolver($this->users(), $this->emptySearch(), false);
		self::assertSame('external', $resolver->resolve(['outside@example.net'], 'alice', false)[0]['kind']);
		$this->expectException(CalendarArgumentException::class);
		$resolver->resolve(['outside@example.net'], 'alice', true);
	}

	/** @return void Address duplicates, organizer addresses and malformed email are refused. */
	public function testInvalidExternalLists(): void {
		$resolver = $this->resolver($this->users(), $this->emptySearch(), true);
		foreach ([
			['outside@example.net', 'mailto:OUTSIDE@example.net'],
			['alice@example.net'],
			["outside@example.net\r\nBcc: victim@example.net"],
			['Name <outside@example.net>'],
			['mailto:not-an-address'],
			array_fill(0, 51, 'outside@example.net'),
		] as $list) {
			try {
				$resolver->resolve($list, 'alice');
				self::fail('Invalid guest list accepted');
			} catch (CalendarArgumentException $e) {
				self::assertNotSame('', $e->getMessage());
			}
		}
		self::assertSame('outside@example.net', $resolver->resolve(['mailto:OUTSIDE@example.net'], 'alice')[0]['email']);
	}

	/** @param IUserManager $users Account directory. @param ISearch $search Sharing search. @param bool $imip Native sending switch. @return object Opted-in email admission. */
	private function resolver(IUserManager $users, ISearch $search, bool $imip): object {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(static fn ($actor, $module, $operation) => $actor === 'alice' && $module === 'calendar' && $operation === 'external_guests');
		return new class(new AttendeeResolver($users), new ExternalGuestAdmission($policy, new InvitableGuestAccounts($search, $users), $this->config($imip))) {
			public function __construct(private AttendeeResolver $legacy, private ExternalGuestAdmission $admission) {}
			public function resolve(array $inputs, string $actor, bool $notify = false): array { return $this->admission->resolve($inputs, $actor, $notify, $this->legacy); }
		};
	}

	/** @return ISearch Sharing search that reveals no other account. */
	private function emptySearch(): ISearch {
		$search = $this->createMock(ISearch::class);
		$search->method('search')->willReturn([['exact' => ['users' => []]], false]);
		return $search;
	}

	/** @param bool $enabled Native email sending state. @return IAppConfig Native configuration. */
	private function config(bool $enabled): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn($enabled ? 'yes' : 'no');
		return $config;
	}

	/** @return IUserManager Organizer and visible invitee. */
	private function users(): IUserManager {
		$users = $this->createMock(IUserManager::class);
		$accounts = [];
		foreach (['alice', 'bob', 'hidden'] as $uid) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('getEMailAddress')->willReturn($uid . '@example.net');
			$user->method('getDisplayName')->willReturn(ucfirst($uid));
			$user->method('isEnabled')->willReturn(true);
			$accounts[$uid] = $user;
		}
		$users->method('get')->willReturnCallback(static fn ($uid) => $accounts[$uid] ?? null);
		return $users;
	}
	/** @return void Repeated native classification is performed once per case-insensitive address in a request. */
	public function testVisibleLookupIsMemoizedIncludingAbsentResults(): void {
		$search = $this->createMock(ISearch::class);
		$search->expects(self::once())->method('search')->willReturn([[], false]);
		$accounts = new InvitableGuestAccounts($search, $this->users());
		self::assertNull($accounts->find('outside@example.net'));
		self::assertNull($accounts->find('OUTSIDE@example.net'));
	}

	/** @return void Subsequent reports without external_guests cannot expose local delivery for hidden accounts. */
	public function testSchedulingAlwaysMasksUndiscoverableAddresses(): void {
		$accounts = new InvitableGuestAccounts($this->emptySearch(), $this->users());
		$disclosure = new \OCA\Mcp\Modules\Calendar\Presentation\GuestDisclosure($this->createMock(GrantPolicy::class), $accounts);
		$scheduling = new \OCA\Mcp\Modules\Calendar\Scheduling\Scheduling($this->createMock(IAppConfig::class), $disclosure);
		foreach (['1.2;Delivered locally','1.1;Sent externally'] as $nativeStatus) {
			$calendar = new \Sabre\VObject\Component\VCalendar();
			$event = $calendar->add('VEVENT', ['UID'=>'privacy']);
			$event->add('ATTENDEE', 'mailto:hidden@example.net', ['SCHEDULE-STATUS'=>$nativeStatus]);
			$report = $scheduling->report(true, $calendar);
			self::assertNull($report['participants'][0]['scheduleStatus']);
			self::assertStringNotContainsString('locally', $report['participants'][0]['meaning']);
		}
	}

}
