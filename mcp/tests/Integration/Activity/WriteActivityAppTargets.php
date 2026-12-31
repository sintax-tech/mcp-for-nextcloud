<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Activity;

use OCA\Mcp\Tests\Integration\Deck\DeckFixture;
use OCA\Mcp\Tests\Integration\Support\{Http, LoginFactory, McpClient};
use OCA\Mcp\Tests\Integration\Tables\OAuthTablesFixture;

/** Native Activity routes and revalidation in the additional apps of the five-app cell. */
trait WriteActivityAppTargets {
	public function testDeckTablesAndCalendarLinksAreRechecked(): void {
		$actor = $this->actor();
		$reader = LoginFactory::basic($actor);
		$client = new McpClient($reader);
		$this->tables = new OAuthTablesFixture([$actor]);
		$this->turn(true);
		try {
			$deck = DeckFixture::run($actor, 'oauth-owned-seed');
			$cardId = $this->write($client, 'deck_create_card', ['stackId' => $deck['stackId'], 'title' => 'Activity card'])->json()['id'];
			$card = $this->events($reader)[0];
			self::assertTrue(str_ends_with($card['link'], '/board/' . $deck['boardId'] . '/card/' . $cardId),
				'Activity uses the native Deck card route');
			$this->write($client, 'deck_delete_card', ['cardId' => $cardId]);
			$cardAfterDeletion = array_column($this->events($reader), null, 'activity_id')[$card['activity_id']];
			$this->assertOnlyLinkDisappeared($card, $cardAfterDeletion);

			$tableId = $this->write($client, 'tables_create_table', ['title' => 'Activity table'])->json()['observed']['id'];
			$table = $this->events($reader)[0];
			self::assertTrue(str_contains($table['link'], '/apps/tables') && str_ends_with($table['link'], '#/table/' . $tableId),
				'Activity uses the native Tables route');
			self::assertSame($tableId, $this->tables->api($actor, 'GET', "tables/$tableId")['id']);
			$this->tables->api($actor, 'DELETE', "tables/$tableId");
			$this->assertOnlyLinkDisappeared($table, $this->events($reader)[0]);

			$headers = ['Authorization: ' . $reader->authorization()];
			$calendar = '/remote.php/dav/calendars/' . $actor . '/mcp-activity-proof/';
			self::assertSame(201, Http::request('MKCALENDAR', Http::BASE . $calendar, $headers)['status']);
			$item = $this->write($client, 'calendar_create_event', ['calendar' => $calendar, 'summary' => 'Activity event',
				'start' => '2027-06-01', 'end' => '2027-06-02', 'allDay' => true])->json();
			$dav = $calendar . rawurlencode($item['uid']) . '.ics';
			$event = $this->events($reader)[0];
			self::assertTrue(str_contains($event['link'], '/apps/calendar/') && str_contains(rawurldecode($event['link']), base64_encode($dav)),
				'Activity uses the native direct Calendar editor route');
			self::assertSame(200, Http::request('GET', Http::BASE . $dav, $headers)['status']);
			self::assertSame(204, Http::request('DELETE', Http::BASE . $dav, $headers)['status']);
			self::assertSame(404, Http::request('GET', Http::BASE . $dav, $headers)['status']);
			$this->assertOnlyLinkDisappeared($event, $this->events($reader)[0]);
			$feedHeaders = $this->feed($reader)['headers'];
			self::assertMatchesRegularExpression('/^Cache-Control: private, no-store\r?$/mi', $feedHeaders);
			self::assertDoesNotMatchRegularExpression('/^(ETag|Last-Modified):/mi', $feedHeaders);
		} finally {
			self::assertTrue(DeckFixture::run($actor, 'oauth-owned-cleanup')['cleaned']);
		}
	}
}
