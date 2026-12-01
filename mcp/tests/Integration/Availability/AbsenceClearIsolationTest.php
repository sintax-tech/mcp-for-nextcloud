<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Availability;

use OCA\DAV\BackgroundJob\OutOfOfficeEventDispatcherJob;
use OCA\DAV\Db\AbsenceMapper;
use OCA\DAV\Service\AbsenceService;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\EventProbe;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\User\Events\OutOfOfficeClearedEvent;

/**
 * Documents the native clear blocker; run only in the disposable integration instance.
 * Red here means upstream fixed clearAbsence; revisit OO-2/OO-3.
 */
final class AbsenceClearIsolationTest extends IntegrationTestCase {
	/** @var list<IUser> accounts owned by this test */
	private array $actors = [];

	/** @return void remove only owned data, without calling the unsafe clear service again */
	protected function tearDown(): void {
		foreach ($this->actors as $actor) {
			$absence = Server::get(AbsenceService::class)->getAbsence($actor->getUID());
			if ($absence !== null) {
				foreach (['start', 'end'] as $event) {
					Server::get(IJobList::class)->remove(OutOfOfficeEventDispatcherJob::class, ['id' => $absence->getId(), 'event' => $event]);
				}
				Server::get(AbsenceMapper::class)->deleteByUserId($actor->getUID());
			}
			$actor->delete();
		}
		parent::tearDown();
	}

	/** @return void reproduce loss of B's jobs even though only A's absence is cleared */
	public function testNativeClearRemovesAnotherUsersJobsButKeepsTheirAbsence(): void {
		$a = $this->actor(); $b = $this->actor();
		$service = Server::get(AbsenceService::class);
		$year = (int)date('Y') + 1;
		$aAbsence = $service->createOrUpdateAbsence($a, "$year-02-01", "$year-02-03", 'Away', 'A', null, null);
		$bAbsence = $service->createOrUpdateAbsence($b, "$year-03-01", "$year-03-05", 'Away', 'B', null, null);
		$before = $service->getAbsence($b->getUID())?->jsonSerialize();
		$jobs = Server::get(IJobList::class);
		foreach ([$aAbsence, $bAbsence] as $absence) {
			foreach (['start', 'end'] as $event) {
				self::assertTrue($jobs->has(OutOfOfficeEventDispatcherJob::class, ['id' => $absence->getId(), 'event' => $event]));
			}
		}
		$probe = new EventProbe(Server::get(IEventDispatcher::class), Server::get(IDBConnection::class));
		$probe->record(OutOfOfficeClearedEvent::class);
		try {
			$service->clearAbsence($a);
		} finally { $probe->detach(); }
		self::assertNull($service->getAbsence($a->getUID()));
		self::assertSame($before, $service->getAbsence($b->getUID())?->jsonSerialize());
		foreach (['start', 'end'] as $event) {
			self::assertFalse($jobs->has(OutOfOfficeEventDispatcherJob::class, ['id' => $bAbsence->getId(), 'event' => $event]), 'Native blocker: clearing A also removed B\'s scheduled event');
		}
		self::assertSame([OutOfOfficeClearedEvent::class], $probe->classes());
		self::assertSame($a->getUID(), $probe->seen()[0]['event']->getData()->getUser()->getUID());
	}

	/** @return IUser disposable account retained for cleanup */
	private function actor(): IUser {
		$user = Server::get(IUserManager::class)->createUser('mcp-it-clear-' . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->actors[] = $user;
	}
}
