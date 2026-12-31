<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Compat;

use OCA\Mcp\Tests\Integration\Compat\UpgradeBaseline;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Tools\ListFiles;
use OCA\Mcp\Modules\Files\Tools\MoveBatch;
use OCA\Mcp\Modules\Files\Tools\MoveFile;
use OCA\Mcp\Modules\Files\Tools\ReadFile;
use OCA\Mcp\Modules\Files\Tools\SearchFiles;
use OCA\Mcp\Modules\Files\Tools\UndoBatch;
use OCA\Mcp\Modules\Mail\Tools\ReadMessage;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Locating\{CalendarAccess, ScopedCalendarAccess, SubscriptionAccess, SubscriptionStore};
use OCA\Mcp\Modules\Calendar\Reading\ListCalendarsHandler;
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Tests\Unit\Tools\Calendar\{FakeCalendarStore, ScopeStub};
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Integration/Compat/LegacyCatalogContract.php';
require_once __DIR__ . '/../../Integration/Compat/UpgradeBaseline.php';

/** Upgrade fixture guards cannot turn removals, unknown additions or malformed input into passing comparisons. */
final class UpgradeBaselineContractTest extends TestCase {
	/** @return void Every reviewed 1.5 operation or its current counterpart is explicit and denied independently of the old Full levels. */
	public function testFifteenCatalogAdditionsStartDenied(): void {
		foreach (['files' => ['move_across', 'favorites'], 'calendar' => ['availability', 'external_guests'],
			'mail' => ['send', 'draft', 'read', 'read_attachments', 'save_attachments'], 'talk' => ['file.initialize']] as $module => $operations) {
			foreach ($operations as $operation) {
				self::assertTrue(\OCA\Mcp\Access\Grants\GrantPolicy::inCatalog($module, $operation));
				self::assertFalse(\OCA\Mcp\Access\Grants\GrantPolicy::defaultGranted($module, $operation));
			}
		}
	}
	/** @return void All legacy operations remain exact and only the documented additions through 1.4.0 are accepted. */
	public function testCatalogRecognizesTheExplicitAdditionAndRejectsOtherChanges(): void {
		LegacyCatalogAssertions::catalog();
	}

	/** @return void Existing calls do not acquire a page size implicitly. */
	public function testFilesListOnlyAddsTheReviewedOptionalPageArguments(): void {
		$definition = ListFiles::definition();
		$schema = $definition->inputSchema;
		self::assertSame(['files_list', 'files', 'read'], [$definition->name, $definition->module, $definition->operation]);
		self::assertSame(['path', ...LegacyCatalogContract::FILES_LIST_1_7_0], array_keys($schema['properties']));
		self::assertSame(['path' => '/', 'offset' => 0], ArgumentValidator::validate($schema, []));
		self::assertSame(['path' => '/Folder', 'offset' => 0], ArgumentValidator::validate($schema, ['path' => '/Folder']));
	}

	/** @return void Existing file reads keep the same grant and receive no implicit pagination arguments. */
	public function testFilesReadOnlyAddsTheReviewedOptionalPageArguments(): void {
		$definition = ReadFile::definition();
		$schema = $definition->inputSchema;
		self::assertSame(['files_read', 'files', 'read'], [$definition->name, $definition->module, $definition->operation]);
		self::assertSame(['path', ...LegacyCatalogContract::FILES_READ_1_8_0], array_keys($schema['properties']));
		self::assertSame(['path'], $schema['required']);
		self::assertSame(['path' => '/File.txt'], ArgumentValidator::validate($schema, ['path' => '/File.txt']));
	}

	/** @return void A search with only a query keeps its grant, its page size and its automatic mode; every addition is optional (#91). */
	public function testFilesSearchOnlyAddsTheReviewedOptionalArguments(): void {
		$definition = SearchFiles::definition();
		$schema = $definition->inputSchema;
		self::assertSame(['files_search', 'files', 'read'], [$definition->name, $definition->module, $definition->operation]);
		self::assertSame(['query', 'limit', 'mode', ...LegacyCatalogContract::FILES_SEARCH_1_8_0], array_keys($schema['properties']));
		self::assertSame(['auto', 'name', ...LegacyCatalogContract::FILES_SEARCH_MODES_1_8_0], $schema['properties']['mode']['enum']);
		self::assertSame(['query'], $schema['required']);
		self::assertSame(['query' => 'x', 'limit' => 25, 'mode' => 'auto'], ArgumentValidator::validate($schema, ['query' => 'x']));
	}

	/** @return void Moving tools keep their grant and their required arguments; the approval of a checked folder is optional (#94). */
	public function testFolderMovesOnlyAddTheOptionalPlanState(): void {
		foreach ([MoveFile::class => ['from', 'to'], MoveBatch::class => ['moves'], UndoBatch::class => ['batch_id']] as $tool => $required) {
			$definition = $tool::definition();
			self::assertSame(['files', 'move'], [$definition->module, $definition->operation]);
			self::assertSame($required, $definition->inputSchema['required']);
			foreach (LegacyCatalogContract::FILES_FOLDER_MOVE_ARGUMENTS_1_8_0[$definition->name] as $argument) {
				self::assertArrayHasKey($argument, $definition->inputSchema['properties']);
			}
		}
	}

	/** @return void Paging accepts its boundary values and rejects arguments outside the published schema. */
	public function testFilesReadPaginationArgumentLimits(): void {
		$schema = ReadFile::definition()->inputSchema;
		foreach ([['offset' => 0, 'limit' => 1, 'expected_etag' => 'e'],
			['offset' => 12, 'limit' => 100000, 'expected_etag' => str_repeat('e', 1024)]] as $page) {
			$args = ['path' => '/File.txt'] + $page;
			self::assertSame($args, ArgumentValidator::validate($schema, $args));
		}
		foreach (['offset' => [-1, 1.5], 'limit' => [0, 100001], 'expected_etag' => ['', str_repeat('e', 1025)]]
			as $argument => $invalidValues) {
			foreach ($invalidValues as $value) {
				try {
					ArgumentValidator::validate($schema, ['path' => '/File.txt', $argument => $value]);
					self::fail("Pagination accepted an out-of-range $argument");
				} catch (ArgumentValidationException $error) {
					self::assertStringContainsString($argument, $error->getMessage());
				}
			}
		}
	}

	/** @return void Mail message links are optional and disabled by default under the existing read grant. */
	public function testMailReadMessageOnlyAddsTheReviewedOptionalLinksArgument(): void {
		$definition = ReadMessage::definition();
		$schema = $definition->inputSchema;
		self::assertSame(['mail_read_message', 'mail', 'read'], [$definition->name, $definition->module, $definition->operation]);
		self::assertSame(['message_id', 'max_chars', ...LegacyCatalogContract::MAIL_READ_MESSAGE_1_7_1], array_keys($schema['properties']));
		self::assertSame(['message_id'], $schema['required']);
		self::assertSame('boolean', $schema['properties']['links']['type']);
		self::assertFalse(ArgumentValidator::validate($schema, ['message_id' => 1])['links']);
		self::assertTrue(ArgumentValidator::validate($schema, ['message_id' => 1, 'links' => true])['links']);
	}

	/** @return void A subscription keeps its published fields, with only the feed URL removed and nothing added. */
	public function testCalendarListOnlyRemovesTheFeedUrl(): void {
		$store = $this->createMock(SubscriptionStore::class);
		$store->method('subscriptionsForPrincipal')->willReturn([
			['id' => 7, 'uri' => 'feed', 'displayName' => 'Feed', 'lastUpdated' => null],
		]);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('granted')->willReturn(true);
		$scope = new ScopeStub();
		$access = new ScopedCalendarAccess(new CalendarAccess(new FakeCalendarStore()), $scope, new SubscriptionAccess($store, $grants, $scope),
			exclusions: new NoCollectionExclusions());
		$row = json_decode((new ListCalendarsHandler($access))->handle('alice', [])['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)[0];
		self::assertSame(['name', 'path', 'owner', 'writable', 'subscription', 'readOnly', 'provenance', 'lastUpdated'], array_keys($row));
		self::assertSame([], array_intersect(LegacyCatalogContract::CALENDAR_LIST_CALENDARS_REMOVED_1_7_2, array_keys($row)));
	}

	/** @return void known snapshots are distinct and malformed or unexpected checkpoints are never silently skipped */
	public function testOnlyRecognizedSnapshotStructuresAreAccepted(): void {
		LegacyPolicyCommandAssertions::isolation();
		$old = ['appVersion' => '1.0.8', 'catalog' => [], 'plan' => [], 'raw' => [], 'answers' => [], 'tokens' => []];
		$new = ['baseline' => '1.2.0', 'snapshot' => ['rows' => [], 'auth' => []]];
		self::assertSame('1.0.8', UpgradeBaseline::recognize($old));
		self::assertSame('1.2.0', UpgradeBaseline::recognize($new));
		foreach ([[], ['baseline' => '1.2.0'], ['appVersion' => '1.0.8'], [...$old, 'appVersion' => 'unknown'], [...$new, 'snapshot' => null]] as $invalid) {
			try { UpgradeBaseline::recognize($invalid); self::fail('Malformed checkpoint accepted'); } catch (\UnexpectedValueException) { }
		}
	}
	/** @return void The modern probe requires each release's specific grant checkpoint. */
	public function testPublishedBaselinesUseTheModernProbe(): void {
		foreach (['1.2.5', '1.3.0-rc.1', '1.3.0', '1.3.5', '1.4.0', '1.5.0', '1.6.0'] as $version) {
			self::assertTrue(UpgradeBaseline::isModern($version), $version);
			self::assertTrue(UpgradeBaseline::isRelease($version), $version);
		}
		foreach (['1.0.8', '1.2.0', '1.2.4', '1.4', '1.4.1', '1.4.0-rc.1', '1.5.1', 'v1.4.0', ' 1.4.0', "1.4.0\n", '1.4.0.1'] as $version) {
			self::assertFalse(UpgradeBaseline::isModern($version), $version);
		}
		foreach (['1.4.1', '1.4.0-rc.1', '1.5.1', "1.4.0\n", null, 140] as $version) {
			self::assertFalse(UpgradeBaseline::isRelease($version), var_export($version, true));
		}
		$modern = ['baseline' => '1.4.0', 'snapshot' => ['rows' => [], 'auth' => [], 'receipts' => []]];
		self::assertSame('1.4.0', UpgradeBaseline::recognize($modern));
		self::assertSame('1.5.0', UpgradeBaseline::recognize(array_replace($modern, ['baseline' => '1.5.0', 'calendarFold' => []])));
		self::assertSame('1.6.0', UpgradeBaseline::recognize(array_replace($modern, ['baseline' => '1.6.0', 'deckComments' => []])));
		foreach ([['snapshot' => ['rows' => [], 'auth' => []]], ['baseline' => '1.4.1'], ['baseline' => '1.5.0'], ['baseline' => '1.6.0'], ['appVersion' => '1.4.0']] as $change) {
			try { UpgradeBaseline::recognize(array_replace($modern, $change)); self::fail('Unrecognized 1.4 checkpoint accepted'); } catch (\UnexpectedValueException) { }
		}
	}

	/** @return void file/JSON failures cannot become skips; only the other recognized baseline is intentionally skipped */
	public function testFileBoundaryFailsClosedAndSkipsOnlyTheOtherRecognizedBaseline(): void {
		$mode = getenv('MCP_IT_MODE');
		$path = getenv('MCP_IT_SNAPSHOT');
		$file = tempnam(sys_get_temp_dir(), 'mcp-upgrade-');
		try {
			putenv('MCP_IT_MODE=upgrade');
			putenv('MCP_IT_SNAPSHOT=' . $file);
			$old = ['appVersion' => '1.0.8', 'catalog' => [], 'plan' => [], 'raw' => [], 'answers' => [], 'tokens' => []];
			$new = ['baseline' => '1.2.0', 'snapshot' => ['rows' => [], 'auth' => []]];
			file_put_contents($file, json_encode($new));
			self::assertSame($new, UpgradeBaseline::forVersion('1.2.0'));
			foreach ([['{invalid', \JsonException::class], ['{}', \UnexpectedValueException::class], [json_encode($old), \PHPUnit\Framework\SkippedWithMessageException::class]] as [$raw, $expected]) {
				file_put_contents($file, $raw);
				try { UpgradeBaseline::forVersion('1.2.0'); self::fail('Invalid checkpoint accepted'); }
				catch (\Throwable $error) { self::assertSame($expected, $error::class); }
			}
			unlink($file);
			try { UpgradeBaseline::forVersion('1.2.0'); self::fail('Missing checkpoint accepted'); }
			catch (\Throwable $error) { self::assertSame(\RuntimeException::class, $error::class); }
		} finally {
			if (is_file($file)) { unlink($file); }
			putenv($mode === false ? 'MCP_IT_MODE' : 'MCP_IT_MODE=' . $mode);
			putenv($path === false ? 'MCP_IT_SNAPSHOT' : 'MCP_IT_SNAPSHOT=' . $path);
		}
	}

	/** @return void Every new default is checked and every legacy answer remains observable. */
	public function testMatrixChecksTheNewCellBeforeRemovingOnlyThatCell(): void {
		LegacyCatalogAssertions::matrix();
		ScenePolicyAssertions::unchanged($this);
		ServiceSwitchAssertions::roundTrip($this);
		SnapshotClientAssertions::trusted($this);
	}

}
