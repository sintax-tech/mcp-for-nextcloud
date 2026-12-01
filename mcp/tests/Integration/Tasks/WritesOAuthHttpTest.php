<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Tasks;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\VObject\Reader;

/** Four published task writes over HTTP consent/PKCE, observed in native DAV storage and the native trash. */
final class WritesOAuthHttpTest extends OAuthAccountTestCase {
	/** @var list<int> Calendars created only by this scene. */
	private array $calendars = [];
	/** @var IUser|null Separate native calendar owner, with no OAuth connection. */
	private ?IUser $other = null;

	/** @return void Remove only the fixture calendars through DAV, then the disposable accounts. */
	protected function tearDown(): void {
		try {
			foreach ($this->calendars as $id) {
				Server::get(CalDavBackend::class)->deleteCalendar($id, true);
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Create/edit/complete/trash have separate grant checks, pure previews and independent native effects. */
	public function testOAuthTaskLifecycleKeepsTheForeignCalendarAndRefusesStaleEtag(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-task-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			[$own, $path] = $this->calendar($this->uid);
			[$foreign, $foreignPath] = $this->calendar($this->other->getUID());
			$backend = Server::get(CalDavBackend::class);
			$backend->createCalendarObject($foreign, 'foreign.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Q3 fixture//EN\r\nBEGIN:VTODO\r\nUID:q3-foreign-" . $this->uid . "\r\nDTSTAMP:20261201T120000Z\r\nSUMMARY:Foreign fixture task\r\nEND:VTODO\r\nEND:VCALENDAR\r\n");
			$otherBefore = $this->native($foreign);
			$snapshot = fn (): array => [$this->native($own), $this->native($foreign)];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('tasks_create_task', ['calendar' => $path, 'summary' => 'Q3 task', 'description' => 'Preserved description'], 'tasks', 'create', $snapshot);
			$rows = $this->native($own);
			self::assertCount(1, $rows);
			$uri = array_key_first($rows);
			$task = Reader::read($rows[$uri]['calendardata'])->VTODO;
			$uid = (string)$task->UID;
			self::assertSame($uid, $created->json()['uid']);
			self::assertSame('Q3 task', (string)$task->SUMMARY);
			$identity = ['calendar' => $path, 'uid' => $uid];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'tasks', 'edit', true);
			$before = $snapshot();
			$stale = $client->tool('tasks_edit_task', $identity + ['etag' => '"q3-stale"', 'summary' => 'Refused', 'confirm' => true]);
			self::assertFalse($stale->ok());
			self::assertSame($before, $snapshot());
			$flow->confirm('tasks_edit_task', $identity + ['etag' => $rows[$uri]['etag'], 'summary' => 'Q3 revised'], 'tasks', 'edit', $snapshot);
			$rows = $this->native($own);
			$task = Reader::read($rows[$uri]['calendardata'])->VTODO;
			self::assertSame('Q3 revised', (string)$task->SUMMARY);
			self::assertSame('Preserved description', (string)$task->DESCRIPTION);
			$flow->confirm('tasks_complete_task', $identity + ['etag' => $rows[$uri]['etag']], 'tasks', 'edit', $snapshot);
			$rows = $this->native($own);
			$task = Reader::read($rows[$uri]['calendardata'])->VTODO;
			self::assertSame('COMPLETED', (string)$task->STATUS);
			self::assertSame('100', (string)$task->{'PERCENT-COMPLETE'});
			self::assertNotSame('', (string)$task->COMPLETED);
			self::assertNotSame('0', Server::get(IConfig::class)->getAppValue('dav', 'calendarRetentionObligation'), 'Task deletion requires native retention');
			$flow->confirm('tasks_delete_task', $identity + ['etag' => $rows[$uri]['etag']], 'tasks', 'delete', $snapshot);
			self::assertSame([], $this->native($own));
			$query = Server::get(IDBConnection::class)->getQueryBuilder();
			$query->select('id', 'uri', 'etag', 'deleted_at')->from('calendarobjects')->where($query->expr()->eq('calendarid', $query->createNamedParameter($own)));
			$result = $query->executeQuery();
			try {
				$trash = $result->fetchAllAssociative();
			} finally {
				$result->closeCursor();
			}
			self::assertCount(1, $trash, 'Native trash retained the task instead of permanently deleting it');
			self::assertSame((int)$rows[$uri]['id'], (int)$trash[0]['id']);
			self::assertGreaterThan(0, (int)$trash[0]['deleted_at']);
			self::assertSame(trim($rows[$uri]['etag'], '"'), trim($trash[0]['etag'], '"'));
			$policy->setGrant($this->uid, 'tasks', 'create', true);
			$refused = $client->tool('tasks_create_task', ['calendar' => $foreignPath, 'summary' => 'Refused', 'confirm' => true]);
			self::assertFalse($refused->ok());
			self::assertStringNotContainsString('Foreign fixture task', $refused->fingerprint());
			self::assertSame([], $this->native($own));
			self::assertSame($otherBefore, $this->native($foreign));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Native owner. @return array{int,string} Owned fixture id and its published DAV path. */
	private function calendar(string $uid): array {
		$uri = 'q3-tasks-' . bin2hex(random_bytes(5));
		$id = (int)Server::get(CalDavBackend::class)->createCalendar('principals/users/' . $uid, $uri, [
			'{DAV:}displayname' => $uri,
			'{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VTODO']),
		]);
		$this->calendars[] = $id;
		return [$id, '/remote.php/dav/calendars/' . rawurlencode($uid) . '/' . $uri . '/'];
	}

	/** @param int $id Native fixture calendar. @return array<string,array> Live native objects with their exact bytes and ETags. */
	private function native(int $id): array {
		$backend = Server::get(CalDavBackend::class);
		$rows = [];
		foreach ($backend->getCalendarObjects($id) as $row) {
			$rows[$row['uri']] = $backend->getCalendarObject($id, $row['uri']);
		}
		ksort($rows);
		return $rows;
	}
}
