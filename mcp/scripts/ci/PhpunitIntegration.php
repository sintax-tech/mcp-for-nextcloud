<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts\Ci;

require_once __DIR__ . '/PhpunitPartitions.php';

/** Integration cells, directory groups and conditional skips exercised by the GitHub workflow. */
final class PhpunitIntegration {
	private const PREFIX = 'OCA\\Mcp\\Tests\\Integration\\';
	/** Cell the workflow gives Tables 2.5.0; every other one has the older pin of its Nextcloud. */
	public const TABLES_250 = 'nc35-mariadb-fresh';
	private const AUTH = ['Compat', 'OAuth', 'Policy', 'Last'];

	/**
	 * Groups balanced from JUnit times in runs 48824469634 and 48843203940.
	 * The last shard gets every unlisted folder. Keep the compatibility snapshot, baseline credentials,
	 * policy and final epoch mutation together in the original PHPUnit order.
	 * @var array<int,array<int,list<string>>>
	 */
	private const GROUPS = [
		2 => [
			'1' => ['Deck', 'Protection', ...self::AUTH, 'Polls', 'Talk', 'Collectives', 'Guests', 'Notes', 'Activity', 'Tasks', 'Smoke', 'Protocol', 'AppInfo'],
			// Shard 2 includes Calendar, Files, Mail, Forms, Tables and the other directories.
		],
		3 => [
			'1' => ['AppInfo', 'Deck', 'Exclusion', 'Mail', 'Protocol'],
			'2' => [...self::AUTH, 'Activity', 'Availability', 'Calendar', 'Collectives', 'Forms',
				'Guests', 'News', 'Notes', 'Notifications', 'Smoke', 'Tasks'],
			// Shard 3 includes Files, Protection, Routines, Tables, Talk and the other directories.
		],
		4 => [
			'1' => ['Deck', 'Routines', 'Activity'],
			'2' => ['Calendar', 'Forms', 'Collectives', 'Status', 'Tasks', 'Smoke', 'News'],
			'3' => ['Files', 'Polls', 'Talk', 'Guests', 'Notifications', 'Availability'],
			// Shard 4 includes Protection, Mail, Compat, OAuth, Policy, Last, Tables and the other directories.
		],
	];

	/**
	 * The required cells and proof sizes. Zero denotes the existing v1.5.0 probe.
	 * @return array<string,int> Cell identifiers and counts.
	 */
	public static function cells(): array {
		return [
			'nc34-mariadb-fresh' => 3,
			'nc34-mariadb-upgrade' => 2,
			'nc35-mariadb-fresh' => 3,
			'nc35-mariadb-upgrade' => 3,
			'nc35-pgsql-fresh' => 3,
			'nc35-pgsql-upgrade' => 4,
			'nc35-sqlite-fresh' => 2,
			'nc35-sqlite-upgrade' => 2,
			'nc34-mariadb-upgrade-v1.5.0' => 0,
			'nc35-mariadb-upgrade-v1.5.0' => 0,
		];
	}

	/**
	 * Selects the versioned directory groups or the existing release probe scope.
	 * @param int $count Number of shards in the cell, or zero for the release probe.
	 * @return array<int|string,string> PHPUnit filters by shard number or probe.
	 */
	public static function filters(int $count): array {
		if ($count === 0) {
			return ['probe' => self::probeScope()];
		}
		$groups = self::GROUPS[$count] ?? throw new \RuntimeException('Unknown integration shard count: ' . $count);
		return PhpunitPartitions::directories(self::PREFIX, $groups, (string)$count);
	}

	/** @return string Scope applied to the full inventory for the existing calendar-fold probe. */
	public static function probeScope(): string {
		return '~^' . preg_quote(self::PREFIX . 'Compat\\ReleaseUpgradeTest::', '~') . '~';
	}

	/**
	 * The existing cluster, engine, mode and release conditions account for the skips
	 * observed in each cell. This is an exact list of identities, including datasets.
	 *
	 * @param string $cell Artifact cell identifier from cells().
	 * @return list<string> Identities expected to be reported as skipped in that cell.
	 */
	public static function expectedSkips(string $cell): array {
		$release = 'Compat\\ReleaseUpgradeTest::';
		if (str_ends_with($cell, '-v1.5.0')) {
			return [self::PREFIX . $release . 'testFreshFilesFullPresetAndDefaults'];
		}
		[$nc, $db, $mode] = explode('-', $cell);
		$skips = $mode === 'fresh'
			? [$release . 'testUpgradePreservesConfigurationGrantsCredentialAndLegacyBackup',
				'Compat\\NativeClientMigrationTest::testTheNativeSwitchOfTheBaselineIsInTheTableAfterTheUpgrade',
				'OAuth\\LegacyCredentialsTest::testCredentialsIssuedByTheBaselineSurviveTheUpgradeAndStillWork']
			: [$release . 'testFreshFilesFullPresetAndDefaults'];
		array_push($skips,
			$release . 'testCalendarGrantFoldFromFifteen',
			$release . 'testFilesFullGrantFoldFromFifteen',
			'Compat\\DeckCommentsUpgradeTest::testDeckFullFromSixteen',
			'Compat\\UpgradeSnapshotTest::testThePlanCoversEveryOperationInEveryStateAndTheBaselineStoredExactlyIt',
			'Compat\\UpgradeSnapshotTest::testUpgradeAndReexecutionKeepEveryByteAndRevokeNothing',
			'Compat\\UpgradeSnapshotTest::testTheBranchAndTheBaselineCodeGiveTheBaselineAnswersOverTheSameBytes',
			'Compat\\UpgradeSnapshotTest::testEveryBaselineTokenAuthenticatesAndRefreshesExactlyWhenTheBaselineAllowedIt',
			'Files\\DeleteNativeOutcomeTest::testNativeVoidVetoIsPreservedError',
			'Files\\DeleteNativeOutcomeTest::testNativeExceptionAfterRemovalIsUncertain',
			'Mail\\McpMailReplyTest::testReplyWhenSentCopyIsDisabled');
		// GitHub cells have no isolated SMTP sink. The opt-in local Forms proof supplies it.
		$skips[] = 'Forms\\Editing\\McpFormsSettingsTest::testConfirmationEmailOnlySendsOnTheNextSubmission';
		// NC34 pins Forms 5.4.2 and NC35 SQLite pins 5.4.1; these proofs require newer pins.
		if ($nc === 'nc34' || $db === 'sqlite') {
			array_push($skips,
				'Forms\\McpFormsAnalysisTest::testNativeSummarySearchAndExport',
				'Forms\\McpFormsCloneTest::testClonesPreserveStructureWithoutResponsesOrShareAccess',
				'Forms\\McpFormsDeleteTest::testClosedEmptyFormDisappearsAndUnsafeFormsSurvive',
				'Forms\\McpFormsDeleteTest::testFilesAtRiskAreNamedOnlyWithReadAccessAndSurvive',
				'Forms\\Sharing\\McpFormSharesTest::testNativeSharingLifecycle',
				'Forms\\Sharing\\McpFormSharesTest::testInstanceAccessRespectsFormsConfiguration',
				'Forms\\Sharing\\McpPublicFormLinkTest::testNativeLinkLifecycleAndApplicationLog');
		}
		// The one cell with Tables 2.5.0, the release these tools open with; MCP_IT_TABLES_RELEASE in the workflow.
		if ($cell !== self::TABLES_250) {
			array_push($skips,
				'Tables\\Write\\McpTablesApplicationsTest::testAnApplicationGivesAndRemovesAccessWithoutChangingOrderOnRename',
				'Tables\\Write\\McpTablesDeleteTest::testTb49cUpdatesOnlyOnePermissionOnAFilteredView',
				'Tables\\Write\\McpTablesDeleteTest::testTb49cDelegatedManagerConfirmsADecrease');
		}
		if ($nc === 'nc34') {
			$skips[] = 'Collectives\\CollectiveFoundingSessionTest::testTheSessionTheHelperLeavesOpenIsClosedInTheSameRequest';
		}
		if ($db !== 'pgsql') {
			array_push($skips,
				'Smoke\\PostgresQueryLogTest::testCapturesEachSessionsStatementsAndTransactionBoundaries',
				'Smoke\\PostgresQueryLogTest::testAListenerWithoutQueriesLeavesAnEmptyWindowInsideTheCallersTransaction',
				'Smoke\\PostgresQueryLogTest::testAListenerQueryInsideTheCallersTransactionIsCaught');
		}
		if ($db === 'sqlite') {
			array_push($skips,
				'OAuth\\GroupGrantsTest::testAPreEventCommittedAfterTheReadUnderTheMutexIsNeverOverwritten',
				'Policy\\RealDeadlockTest::testDeadlockVictimRollsBackAndSurvivorCommits#retry succeeds',
				'Policy\\RealDeadlockTest::testDeadlockVictimRollsBackAndSurvivorCommits#survivor makes revision stale');
		}
		return array_map(static fn (string $test): string => self::PREFIX . $test, $skips);
	}
}
