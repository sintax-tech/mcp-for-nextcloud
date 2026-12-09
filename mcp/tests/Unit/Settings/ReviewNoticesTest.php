<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Settings;

use OCA\Mcp\Access\Grants\Migration\FilesGrantFold;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Controller\ReviewNoticeController;
use OCA\Mcp\Settings\Review\ReviewNotices;
use OCA\Mcp\Tests\Unit\Access\Grants\Migration\GrantFoldRig;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** The grant fold notice as the admin page draws it, and its dismissal. */
final class ReviewNoticesTest extends TestCase {
	private ReviewNoticeStore $store;
	private ReviewNotices $notices;

	public function testTheDismissControllerIsFinal(): void {
		$this->assertTrue((new \ReflectionClass(ReviewNoticeController::class))->isFinal());
	}

	protected function setUp(): void {
		$this->store = (new GrantFoldRig($this))->notices;
		$this->notices = new ReviewNotices($this->store);
	}

	/** @param list<array> $notices reviewNotices of the page @return string the markup of templates/admin/review-notices.php */
	private static function render(array $notices, array $blocked = []): string {
		require_once dirname(__DIR__) . '/Admin/AdminTemplateRuntime.php';
		$_ = ['reviewNotices' => $notices, 'grantFoldBlocked' => $blocked];
		$l = new class {
			/** @param string $text source @param array $parameters values @return string the source with the values */
			public function t(string $text, array $parameters = []): string { return vsprintf($text, $parameters); }
			/** @param string $one singular @param string $many plural @param int $count count @return string the chosen form */
			public function n(string $one, string $many, int $count): string { return str_replace('%n', (string)$count, $count === 1 ? $one : $many); }
		};
		ob_start();
		try {
			include dirname(__DIR__, 3) . '/templates/admin/review-notices.php';
			return (string)ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testPendingMigrationShowsTheBlockedModulesAndRetryButton(): void {
		$this->assertStringNotContainsString('mcp-grant-fold-retry', self::render([]));
		$html = self::render([], ['Calendar', 'Mail']);
		$this->assertStringContainsString('MCP access is paused for Calendar, Mail', $html);
		$this->assertStringContainsString('class="mcp-grant-fold-retry">Try again</button>', $html);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testReviewNotesNameTheCalendarAndMailChanges(): void {
		$html = self::render([['id' => 'grant_fold', 'total' => 3, 'items' => [[
			'scope' => 'user', 'subject' => 'Alice', 'module' => 'calendar', 'operation' => 'edit',
			'change' => 'widened', 'note' => 'calendar.edit.series', 'missing' => ['occurrence.edit'], 'covered' => [],
		], [
			'scope' => 'default', 'subject' => null, 'module' => 'mail', 'operation' => 'read',
			'change' => 'lost', 'note' => null, 'missing' => ['messages'], 'covered' => [],
		], [
			'scope' => 'user', 'subject' => 'Alice', 'module' => 'mail', 'operation' => 'draft',
			'change' => 'lost', 'note' => null, 'missing' => ['attach_files'], 'covered' => [],
		]]]]);
		$this->assertStringContainsString('calendar.edit now also changes whole recurring series and single occurrences', $html);
		$this->assertStringContainsString('reading accounts, folders, and messages in Mail now requires a grant', $html);
		$this->assertStringContainsString('mail.draft is no longer allowed, because mail.attach_files was not allowed.', $html);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testCalendarSubscriptionDenialExplainsTheReadLossAndRecovery(): void {
		$html = self::render([['id' => 'grant_fold', 'total' => 1, 'items' => [[
			'scope' => 'user', 'subject' => 'Alice', 'module' => 'calendar', 'operation' => 'read',
			'change' => 'lost', 'note' => null, 'missing' => ['subscriptions'], 'covered' => [],
		]]]]);
		$this->assertStringContainsString('calendar.read is no longer allowed because the user explicitly denied access to subscribed calendars.', $html);
		$this->assertStringContainsString('You can grant calendar.read again in the matrix.', $html);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testCalendarRecurrenceDenialExplainsWhichBaseGrantWasLost(): void {
		$html = self::render([['id' => 'grant_fold', 'total' => 1, 'items' => [[
			'scope' => 'user', 'subject' => 'Alice', 'module' => 'calendar', 'operation' => 'edit',
			'change' => 'lost', 'note' => null, 'missing' => ['recurrence'], 'covered' => [],
		]]]]);
		$this->assertStringContainsString('calendar.edit is no longer allowed because the user explicitly denied recurring events.', $html);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testEveryEntryKindBecomesOneTranslatedLine(): void {
		$entry = static fn (string $scope, ?string $subject, string $change, array $missing = ['legacy']): array => ['scope' => $scope,
			'subject' => $subject, 'module' => 'notes', 'operation' => 'edit', 'change' => $change, 'note' => null, 'missing' => $missing, 'covered' => ['legacy_occ']];
		$this->store->append('grant_fold', [
			$entry('default', null, 'widened'), $entry('group', '<staff>', 'widened'), $entry('user', 'ana', 'widened', ['legacy', 'other']),
			$entry('default', null, 'lost'), $entry('group', '<staff>', 'lost'), $entry('user', 'ana', 'lost'),
			$entry('default', null, 'absorbed', ['edit']), $entry('group', '<staff>', 'absorbed', ['edit']), $entry('user', 'ana', 'absorbed', ['edit']),
			$entry('user', 'ana', 'kept', []), $entry('user', 'ana', 'unknown'), ['scope' => 'group'], 'not an entry',
		]);
		$html = self::render($this->notices->forAdmin());
		preg_match_all('/<li>(.*?)<\/li>/', $html, $lines);
		$this->assertSame([
			'Default: notes.edit now also covers notes.legacy.',
			'Group “&lt;staff&gt;”: notes.edit now also covers notes.legacy.',
			'User “ana”: notes.edit now also covers notes.legacy, notes.other.',
			'Default: notes.edit is no longer allowed by default, because notes.legacy was not.',
			'Group “&lt;staff&gt;”: notes.edit is no longer granted, because the group did not grant notes.legacy.',
			'User “ana”: notes.edit is no longer allowed, because notes.legacy was not allowed.',
			'Default: what notes.legacy_occ allowed now needs notes.edit, which is not allowed by default.',
			'Group “&lt;staff&gt;”: what notes.legacy_occ allowed now needs notes.edit, which the group does not grant.',
			'User “ana”: what notes.legacy_occ allowed now needs notes.edit, which is not allowed.',
			'User “ana”: notes.edit is now set individually, to keep exactly the access the user had.',
		], $lines[1]);
		$this->assertStringContainsString('data-notice-id="grant_fold"', $html);
		$this->assertStringContainsString('Review permissions changed by the update', $html);
		$this->assertStringContainsString('Show 13 policies', $html);
		$this->assertStringContainsString('3 more entries are not listed here.', $html);
		$this->assertStringContainsString('<svg class="mcp-review-icon"', $html);
		$this->assertStringContainsString('class="mcp-review-dismiss"', $html);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testNoNoticeDrawsNothing(): void {
		$this->assertSame([], $this->notices->forAdmin());
		$this->assertSame('', self::render([]));
		$this->assertSame('', self::render([['id' => 'unknown', 'items' => [], 'total' => 1]]));
	}

	/** @return void The Files preset notice identifies the affected policies and how to grant the operations. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testFilesFullNoticeNamesBothOperationsAndTheAffectedSources(): void {
		$this->store->append(FilesGrantFold::NOTICE, [
			['scope' => 'group', 'subject' => '<staff>', 'operations' => ['move_across', 'import_url']],
			['scope' => 'user', 'subject' => 'Ana', 'operations' => ['import_url']],
		]);
		$html = self::render($this->notices->forAdmin());
		self::assertStringContainsString('data-notice-id="files_full"', $html);
		self::assertStringContainsString('Review Full access in Files', $html);
		self::assertStringContainsString('Group “&lt;staff&gt;” still leaves move across storages, chat attachments off.', $html);
		self::assertStringContainsString('The upgrade kept chat attachments denied for user “Ana”.', $html);
		self::assertStringContainsString('You can grant them in the permission settings.', $html);
	}

	/** The default access notice uses the common actionable, escaped presentation. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testNewDefaultReadUsesTheSharedReviewNotice(): void {
		$this->store->append('read_activation', [['module' => 'notes', 'uid' => 'ana', 'name' => '<Ana>', 'app' => 'notes']]);
		$html = self::render($this->notices->forAdmin());
		$this->assertStringContainsString('data-notice-id="read_activation"', $html);
		$this->assertStringContainsString('Default read access identified', $html);
		$this->assertStringContainsString('&lt;Ana&gt; (ana) has read access to Notes by default.', $html);
		$this->assertStringContainsString('class="mcp-review-dismiss"', $html);
	}

	public function testDismissRemovesOnlyAKnownNotice(): void {
		$this->store->append('grant_fold', [['scope' => 'default']]);
		$controller = new ReviewNoticeController('mcp', $this->createMock(IRequest::class), $this->store);
		$this->assertSame(404, $controller->dismiss('other')->getStatus());
		$this->assertNotNull($this->store->get('grant_fold'));
		$response = $controller->dismiss('grant_fold');
		$this->assertSame(['dismissed' => true], $response->getData());
		$this->assertNull($this->store->get('grant_fold'));
		$this->assertSame([], $this->notices->forAdmin());
	}
}
