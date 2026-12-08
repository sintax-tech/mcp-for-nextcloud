<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CalDAV\Calendar;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeCalendarObjects;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthResourceScopes;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet;
use Sabre\VObject\Reader;

/** Personal Calendar and Tasks scopes are distinct even on the same native collection and through OAuth. */
#[Group('calendar')]
final class ScopeOAuthHttpTest extends OAuthAccountTestCase {
	/** @var list<int> Newly created native collections, never preexisting user resources. */
	private array $calendars = [];
	/** Other native owner of a writable shared transfer target. */
	private ?IUser $other = null;

	/** @return void Remove only fixture calendars and actors after scope restoration and OAuth cleanup. */
	protected function tearDown(): void {
		try { foreach ($this->calendars as $id) { Server::get(CalDavBackend::class)->deleteCalendar($id, true); } }
		finally { try { $this->other?->delete(); } finally { parent::tearDown(); } }
	}

	/** @return void Scope omissions and five Calendar/four Tasks write names preserve all native resources; family scopes never widen one another. */
	public function testOAuthCollectionScopesAreIndependentAndRecheckedAtConfirmation(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-scope-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			[$source, $sourcePath] = $this->calendar($this->uid, ['VEVENT']);
			[$outside, $outsidePath] = $this->calendar($this->uid, ['VEVENT', 'VTODO']);
			[$mixed, $mixedPath] = $this->calendar($this->uid, ['VEVENT', 'VTODO']);
			[$shared] = $this->calendar($this->other->getUID(), ['VEVENT']);
			$sharedPath = $this->share($shared);
			$this->seed($source, 'VEVENT', 'q3-visible', 'Q3 visible event');
			$this->seed($outside, 'VEVENT', 'q3-private', 'Q3 private event bytes');
			$this->seed($mixed, 'VTODO', 'q3-task', 'Q3 task before');
			foreach (['calendar' => ['read', 'create', 'edit', 'move', 'transfer', 'delete'], 'tasks' => ['read', 'create', 'edit', 'delete']] as $module => $ops) {
				foreach ($ops as $op) { Server::get(GrantPolicy::class)->setGrant($this->uid, $module, $op, true); }
			}
			(new OAuthResourceScopes($this->uid))->run(function (OAuthResourceScopes $scopes) use ($client, $source, $sourcePath, $outsidePath, $mixed, $mixedPath, $sharedPath): void {
				$scopes->set('calendar', [(string)$source, (string)$mixed]);
				$scopes->set('tasks', [(string)$mixed]);
				$calendars = $client->tool('calendar_list_calendars');
				self::assertTrue($calendars->ok(), $calendars->describe());
				$paths = array_column($calendars->json(), 'path'); sort($paths);
				$expected = [$sourcePath, $mixedPath]; sort($expected);
				self::assertSame($expected, $paths);
				$tasks = $client->tool('tasks_list_calendars');
				self::assertTrue($tasks->ok());
				self::assertSame([$mixedPath], array_column($tasks->json(), 'path'));
				self::assertTrue($client->tool('tasks_read_task', ['calendar' => $mixedPath, 'uid' => 'q3-task'])->ok());
				$missingPath = '/remote.php/dav/calendars/' . $this->uid . '/q3-missing/';
				$hiddenRead = $client->tool('calendar_list_events', ['calendar' => $outsidePath, 'from' => '2031-06-01', 'to' => '2031-06-03']);
				OAuthRefusal::tool($hiddenRead);
				self::assertSame($client->tool('calendar_list_events', ['calendar' => $missingPath, 'from' => '2031-06-01', 'to' => '2031-06-03'])->fingerprint(), $hiddenRead->fingerprint());
				$snapshot = fn (): array => array_map(NativeCalendarObjects::read(...), $this->calendars);
				$before = $snapshot();
				$create = ['summary' => 'Q3 refused event', 'start' => '2031-06-01T09:00:00Z', 'end' => '2031-06-01T10:00:00Z'];
				$event = ['calendar' => $outsidePath, 'uid' => 'q3-private'];
				$cases = [
					['calendar_create_event', ['calendar' => $outsidePath] + $create, 'calendar'],
					['calendar_update_event', $event + ['summary' => 'refused'], 'calendar'],
					['calendar_delete_event', $event, 'calendar'],
					['calendar_move_event', ['calendar' => $sourcePath, 'uid' => 'q3-visible', 'targetCalendar' => $outsidePath], 'targetCalendar'],
					['calendar_move_event', $event + ['targetCalendar' => $sourcePath], 'calendar'],
					['calendar_transfer_event', ['calendar' => $sourcePath, 'uid' => 'q3-visible', 'targetCalendar' => $sharedPath, 'confirm_shared' => true], 'targetCalendar'],
				];
				foreach ($cases as [$tool, $arguments, $field]) {
					foreach ([[], ['confirm' => true]] as $phase) {
						$denied = $client->tool($tool, $arguments + $phase);
						$missing = $client->tool($tool, array_replace($arguments, [$field => $missingPath]) + $phase);
						OAuthRefusal::tool($denied, $tool . ': hidden collections must be refused');
						self::assertSame($missing->fingerprint(), $denied->fingerprint());
						self::assertFalse(str_contains($denied->raw, 'Q3 private event bytes'), 'No private native event in a refusal');
						self::assertSame($before, $snapshot());
					}
				}
				$scopes->set('tasks', []);
				$empty = $client->tool('tasks_list_calendars');
				self::assertTrue($empty->ok()); self::assertSame([], $empty->json());
				$task = ['calendar' => $mixedPath, 'uid' => 'q3-task'];
				foreach ([['tasks_read_task', $task], ['tasks_create_task', ['calendar' => $mixedPath, 'summary' => 'refused']],
					['tasks_edit_task', $task + ['summary' => 'refused']], ['tasks_complete_task', $task], ['tasks_delete_task', $task]] as [$tool, $arguments]) {
					foreach ([[], ['confirm' => true]] as $phase) {
						if ($tool === 'tasks_read_task' && $phase !== []) { continue; }
						$denied = $client->tool($tool, $arguments + $phase);
						OAuthRefusal::tool($denied);
						self::assertSame($client->tool($tool, array_replace($arguments, ['calendar' => $missingPath]) + $phase)->fingerprint(), $denied->fingerprint());
						self::assertSame($before, $snapshot());
					}
				}
				self::assertContains($mixedPath, array_column($client->tool('calendar_list_calendars')->json(), 'path'), 'An empty Tasks scope does not hide the Calendar family');
				$scopes->set('tasks', [(string)$mixed]);
				$args = ['calendar' => $sourcePath] + array_replace($create, ['summary' => 'Q3 allowed event']);
				$plan = $client->tool('calendar_create_event', $args);
				self::assertTrue($plan->ok(), $plan->describe()); self::assertSame($before, $snapshot());
				$scopes->set('calendar', []);
				OAuthRefusal::tool($client->tool('calendar_create_event', $args + ['confirm' => true]));
				self::assertSame($before, $snapshot());
				self::assertTrue($client->tool('tasks_read_task', $task)->ok(), 'An empty Calendar scope does not hide the Tasks family');
				$scopes->set('calendar', [(string)$source, (string)$mixed]);
				$flow = new OAuthWriteLifecycle($this->uid, $client);
				$made = $flow->confirm('calendar_create_event', $args, 'calendar', 'create', $snapshot)->json();
				$row = NativeCalendarObjects::byUid($source, $made['uid']);
				self::assertNotNull($row);
				self::assertSame('Q3 allowed event', (string)Reader::read($row['calendardata'])->VEVENT->SUMMARY);
				$taskRow = NativeCalendarObjects::byUid($mixed, 'q3-task');
				self::assertNotNull($taskRow);
				$flow->confirm('tasks_edit_task', $task + ['summary' => 'Q3 allowed task', 'etag' => $taskRow['etag']], 'tasks', 'edit', $snapshot);
				self::assertSame('Q3 allowed task', (string)Reader::read(NativeCalendarObjects::byUid($mixed, 'q3-task')['calendardata'])->VTODO->SUMMARY);
			});
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally { $session->close($failure); }
	}

	/** @param string $uid Fixture owner. @param list<string> $components Native collection kinds. @return array{int,string} Identity and exact created DAV path. */
	private function calendar(string $uid, array $components): array {
		$uri = 'q3-scope-' . bin2hex(random_bytes(5));
		$id = (int)Server::get(CalDavBackend::class)->createCalendar('principals/users/' . $uid, $uri,
			['{DAV:}displayname' => $uri, '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet($components)]);
		$this->calendars[] = $id;
		return [$id, '/remote.php/dav/calendars/' . rawurlencode($uid) . '/' . $uri . '/'];
	}

	/** @param int $id Native fixture collection. @param string $kind VEVENT or VTODO. @param string $uid External fixture UID. @param string $summary Synthetic bytes. @return void Native setup only; effect readbacks enumerate fresh objects. */
	private function seed(int $id, string $kind, string $uid, string $summary): void {
		Server::get(CalDavBackend::class)->createCalendarObject($id, $uid . '.ics', "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Q3 scope fixture//EN\r\nBEGIN:$kind\r\nUID:$uid\r\nDTSTAMP:20261201T120000Z\r\nSUMMARY:$summary\r\n"
			. ($kind === 'VEVENT' ? "DTSTART:20310601T090000Z\r\nDTEND:20310601T100000Z\r\n" : '') . "END:$kind\r\nEND:VCALENDAR\r\n");
	}

	/** @param int $id Other owner's native collection. @return string Share path read from the recipient's native mapping; no guessed suffix. */
	private function share(int $id): string {
		$backend = Server::get(CalDavBackend::class);
		$rows = array_values(array_filter($backend->getCalendarsForUser('principals/users/' . $this->other->getUID()), static fn (array $row): bool => (int)$row['id'] === $id));
		self::assertCount(1, $rows);
		$node = new Calendar($backend, $rows[0], Server::get(IFactory::class)->get('dav'), Server::get(IConfig::class), Server::get(LoggerInterface::class));
		$backend->updateShares($node, [['href' => 'principal:principals/users/' . $this->uid, 'commonName' => 'Q3 scope actor', 'readOnly' => false]], []);
		$recipient = array_values(array_filter($backend->getCalendarsForUser('principals/users/' . $this->uid), static fn (array $row): bool => (int)$row['id'] === $id));
		self::assertCount(1, $recipient);
		return '/remote.php/dav/calendars/' . rawurlencode($this->uid) . '/' . rawurlencode($recipient[0]['uri']) . '/';
	}
}
