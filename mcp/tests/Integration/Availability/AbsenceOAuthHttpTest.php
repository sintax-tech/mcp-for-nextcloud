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
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/** HTTP consent/PKCE creates and updates only its own absence and jobs; clearAbsence is never called. */
final class AbsenceOAuthHttpTest extends OAuthAccountTestCase {
	/** @var IUser|null Independent disposable absence owner and replacement contact. */
	private ?IUser $other = null;

	/** @return void Retire only each fixture absence's exact jobs and row through native APIs, then the accounts. */
	protected function tearDown(): void {
		try {
			foreach ([$this->user, $this->other] as $user) {
				if ($user === null) {
					continue;
				}
				$absence = Server::get(AbsenceService::class)->getAbsence($user->getUID());
				if ($absence !== null) {
					foreach (['start', 'end'] as $event) {
						Server::get(IJobList::class)->remove(OutOfOfficeEventDispatcherJob::class, ['id' => $absence->getId(), 'event' => $event]);
					}
					Server::get(AbsenceMapper::class)->deleteByUserId($user->getUID());
				}
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Each create/update has pure previews, a revoked grant refusal, native dates/status and untouched foreign jobs. */
	public function testOAuthCreateAndUpdateKeepTheOtherActorsAbsenceAndJobs(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-away-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			$year = (int)date('Y') + 1;
			$service = Server::get(AbsenceService::class);
			$service->createOrUpdateAbsence($this->other, "$year-03-01", "$year-03-05", 'Private absence', 'Other actor only', null, null);
			$otherBefore = $this->snapshot($this->other->getUID());
			$args = ['first_day' => "$year-02-01", 'last_day' => "$year-02-03", 'status' => 'Q3 away',
				'message' => 'Q3 own absence', 'replacement_user_id' => $this->other->getUID()];
			foreach (['create' => $args, 'update' => array_diff_key(['last_day' => "$year-02-04", 'status' => 'Q3 revised'] + $args, ['replacement_user_id' => true])] as $mode => $arguments) {
				$done = (new OAuthWriteLifecycle($this->uid, $client))->confirm('availability_set_absence', $arguments,
					'availability', 'absence', fn (): array => [$this->snapshot($this->uid), $this->snapshot($this->other->getUID())]);
				self::assertTrue($done->json()['saved'], $mode);
				$stored = $service->getAbsence($this->uid);
				self::assertNotNull($stored);
				self::assertSame($this->uid, $stored->getUserId());
				self::assertSame($arguments['first_day'], $stored->getFirstDay());
				self::assertSame($arguments['last_day'], $stored->getLastDay());
				self::assertSame($arguments['status'], $stored->getStatus());
				self::assertSame($arguments['message'], $stored->getMessage());
				self::assertSame($this->other->getUID(), $stored->getReplacementUserId(), 'Omission on update preserves the replacement');
				self::assertSame($otherBefore, $this->snapshot($this->other->getUID()), $mode . ': foreign row and exact job rows unchanged');
				$scheduled = array_map(static fn (array $row): array => json_decode($row['argument'], true, flags: JSON_THROW_ON_ERROR), $this->snapshot($this->uid)['jobs']);
				self::assertSame([['id' => $stored->getId(), 'event' => 'start'], ['id' => $stored->getId(), 'event' => 'end']], $scheduled);
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Fixture owner. @return array{absence:?array,jobs:list<array<string,mixed>>} Native absence and its exact scheduled jobs. */
	private function snapshot(string $uid): array {
		$absence = Server::get(AbsenceService::class)->getAbsence($uid);
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from('jobs')->where($query->expr()->eq('class', $query->createNamedParameter(OutOfOfficeEventDispatcherJob::class)))->orderBy('id');
		$result = $query->executeQuery();
		try {
			$jobs = array_values(array_filter($result->fetchAllAssociative(), static fn (array $row): bool => $absence !== null
				&& (json_decode($row['argument'], true, flags: JSON_THROW_ON_ERROR)['id'] ?? null) === $absence->getId()));
		} finally {
			$result->closeCursor();
		}
		return ['absence' => $absence?->jsonSerialize(), 'jobs' => $jobs];
	}
}
