<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Access\Inspection;

use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Access\Inspection\AccessInspector as I;
use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Access\Grants\TablesAvailability;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Access\Grants\FormsAvailability;
use OCA\Mcp\Access\Grants\DeckMembershipAvailability;
use OCA\Mcp\Access\Grants\MailToolsAvailability;
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\Inspection\CalendarAccessExplainer;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\ScopeFixture;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Modules\Activity\Integration\ActivityCapabilities;
use OCA\Mcp\Modules\Activity\Integration\ActivitySurface;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The inspector's answers are the decisions of the tools (ticket 13: T9 inspection equals the real tool, T11 the next
 * operation; issue #4 A5/S13 for a path): the effective access of every operation with its first gate and its resolved
 * grant, and for one path the gate, scope or exclusion that keeps the Files tools out, "allowed" only with every gate
 * evaluated.
 *
 * alice's tree (ScopeFixture): /Projects, /Archive, /Secret (tagged excluded), /Locked (unreadable), /notes.txt.
 */
final class AccessInspectorTest extends TestCase {
	private ScopeFixture $fx;
	private PolicyWriter $writer;
	private I $inspector;

	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		$this->fx->config->app['mcp']['service_enabled'] = '1';
		$this->fx->config->user['alice']['mcp']['eligible'] = '1';
		$this->fx->config->user['alice']['mcp']['connected'] = '1';
		$this->fx->tree->addFile('/alice/files/Secret/plan.md', 'x');
		$this->writer = $this->fx->writer();
		$this->inspector = $this->inspector();
	}

	/** Builds the inspector with the requested installation capabilities. */
	private function inspector(?ActivityAvailability $activity = null, ?NewsAvailability $news = null, ?TablesAvailability $tables = null, ?FormsAvailability $forms = null, ?DeckMembershipAvailability $deck = null, ?MailToolsAvailability $mail = null): I {
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice' ? $this->fx->tree->rootFolder() : throw new NotFoundException());
		$resolver = $this->fx->resolver($this->writer, $activity, $news, $tables, $forms, $deck, $mail);
		return new I($resolver, $root, $this->fx->guard,
			new CalendarAccessExplainer($resolver, new \OCA\Mcp\Modules\Calendar\NativeCalendarsAdapter(new CalendarAccess($this->fx->calendars)), new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions()),
			new \OCA\Mcp\Access\ResourceScope\FilesScope($this->fx->policy($this->writer), $this->fx->guard, $this->fx->tree->filesystemRoot()));
	}

	/** @return array<string, array> by "module.operation" */
	private function effective(string $uid = 'alice'): array {
		$out = [];
		foreach ($this->inspector->effective($uid)['operations'] as $row) {
			$out[$row['module'] . '.' . $row['operation']] = $row;
		}
		return $out;
	}

	/** @return array<string,array{string,bool,array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}}> */
	public static function activityFailures(): array {
		return [
			'missing' => ['', false, ['code' => 'activity_unavailable']],
			'disabled' => ['8.0.0', false, ['code' => 'activity_unavailable']],
			'too old' => ['6.9.0', true, ['code' => 'activity_version', 'version' => '6.9.0', 'minimum' => '7.0.0', 'exclusiveMaximum' => '9.0.0']],
			'too new' => ['9.1.0', true, ['code' => 'activity_version', 'version' => '9.1.0', 'minimum' => '7.0.0', 'exclusiveMaximum' => '9.0.0']],
			'wrong API' => ['8.0.0', true, ['code' => 'activity_api']],
		];
	}

	/** Confirms discovery and the inspector record agree, with News diagnosed independently. */
	#[DataProvider('activityFailures')]
	public function testReportsInstallationCapabilityFailures(string $version, bool $enabled, array $expected): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->expects(self::once())->method('getAppVersion')->willReturn($version);
		$apps->method('isEnabledForAnyone')->willReturn($enabled);
		$activity = new ActivityCapabilities($apps, new ActivitySurface(data: \stdClass::class));
		$news = $this->createStub(NewsAvailability::class);
		$news->method('incompatibility')->willReturn(NewsAvailability::VERSION);
		$news->method('unsupportedVersion')->willReturn('30.0.0');
		$this->fx->config->user['alice']['mcp']['grant_activity_read'] = '1';

		$this->inspector = $this->inspector($activity, $news);
		$data = $this->inspector->effective('alice');
		self::assertFalse($activity->supports('activity.native'));
		self::assertSame([
			'news' => ['code' => NewsAvailability::VERSION, 'version' => '30.0.0'],
			'activity' => $expected,
		], $data['capabilityReasons']);
		$rows = $this->effective();
		self::assertSame([false, $expected['code'], $expected['code'], 'individual_allow'], self::summary($rows['activity.read']));
		self::assertSame([], $rows['activity.read']['activationRequired']);
		self::assertSame(NewsAvailability::VERSION, $rows['news.read']['blockingGate']);
	}

	/** An unknown Tables version blocks schema, sharing and deletion in the inspector while rows remain available. */
	public function testTablesVersionHasAnOperationScopedReason(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('2.5.1');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$probe = new TablesWriteCapabilities($apps, new \Psr\Log\NullLogger(), 35, static fn (): bool => true);
		$this->inspector = $this->inspector(tables: $probe);
		foreach (['read', 'create', 'edit', 'schema', 'share', 'delete', 'apps', 'import_file'] as $operation) {
			$this->fx->config->user['alice']['mcp']['grant_tables_' . $operation] = '1';
		}
		$data = $this->inspector->effective('alice');
		self::assertSame([
			'code' => 'tables_version',
			'version' => '2.5.1',
			'supportedVersions' => ['2.2.2', '2.3.1', '2.3.2', '2.4.0', '2.5.0'],
			'operations' => ['schema', 'share', 'delete', 'import_file'],
			'also' => [['code' => 'tables_application_version', 'operations' => ['apps'], 'tools' => \OCA\Mcp\Modules\Tables\Integration\ApplicationApi::TOOLS]],
		], $data['capabilityReasons']['tables']);
		$rows = $this->effective();
		foreach (['schema', 'share', 'delete', 'apps', 'import_file'] as $operation) {
			self::assertFalse($rows['tables.' . $operation]['allowed']);
			self::assertSame($operation === 'apps' ? 'tables_application_version' : 'tables_version', $rows['tables.' . $operation]['blockingGate']);
		}
		foreach (['read', 'create', 'edit'] as $operation) {
			self::assertTrue($rows['tables.' . $operation]['allowed']);
		}
	}

	/** A missing Deck membership API blocks its tools while other Deck reads stay available. */
	public function testDeckMembershipReasonIncludesReadAndWriteToolNames(): void {
		$deck = $this->createStub(DeckMembershipAvailability::class);
		$reason = ['code' => 'deck_members_api', 'operations' => ['share'],
			'tools' => ['deck_list_members', 'deck_add_member', 'deck_set_member_permissions', 'deck_remove_member']];
		$deck->method('capabilityReason')->willReturn($reason);
		$this->inspector = $this->inspector(deck: $deck);
		self::assertSame($reason, $this->inspector->effective('alice')['capabilityReasons']['deck']);
		$rows = $this->effective();
		self::assertTrue($rows['deck.read']['allowed']);
		self::assertSame('deck_members_api', $rows['deck.share']['blockingGate']);
	}

	/** Without what a list of messages needs, only that tool is named; the flags operation keeps its single tool. */
	public function testAMailAppWithoutTheListOfMessagesBlocksOnlyThatTool(): void {
		$mail = $this->createStub(MailToolsAvailability::class);
		$reason = ['code' => 'mail_flags_batch_api', 'operations' => [], 'tools' => ['mail_set_flags_batch']];
		$mail->method('capabilityReason')->willReturn($reason);
		$this->inspector = $this->inspector(mail: $mail);
		$this->fx->config->user['alice']['mcp']['grant_mail_flags'] = '1';
		self::assertSame($reason, $this->inspector->effective('alice')['capabilityReasons']['mail']);
		self::assertTrue($this->effective()['mail.flags']['allowed']);
	}

	/** Reports unproven Forms writes independently of authorized reads and results. */
	public function testFormsVersionHasAnOperationScopedReason(): void {
		$apps = $this->createStub(IAppManager::class);
		$version = '5.5.3';
		$apps->method('getAppVersion')->willReturnCallback(static function () use (&$version): string { return $version; });
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$hasStructureApi = true;
		$probe = new StructureCapabilities($apps, new \Psr\Log\NullLogger(), 35, static function (string $class, string $member) use (&$hasStructureApi): bool {
			return $hasStructureApi || $member !== 'reorderQuestions';
		});
		$this->inspector = $this->inspector(forms: $probe);
		foreach (['read', 'results', 'create', 'edit', 'settings', 'share', 'link', 'delete'] as $operation) {
			$this->fx->config->user['alice']['mcp']['grant_forms_' . $operation] = '1';
		}

		$data = $this->inspector->effective('alice');
		self::assertSame([
			'code' => 'forms_version',
			'version' => '5.5.3',
			'supportedVersions' => ['5.3.0', '5.3.7', '5.4.0', '5.4.1', '5.4.2', '5.4.3', '5.4.4', '5.4.5', '5.4.6', '5.5.0', '5.5.1', '5.5.2'],
			'operations' => ['create', 'edit', 'settings', 'share', 'link', 'delete'],
		], $data['capabilityReasons']['forms']);
		self::assertFalse($probe->supports(StructureCapabilities::KEY));
		$rows = $this->effective();
		foreach (['create', 'edit', 'settings', 'share', 'link', 'delete'] as $operation) {
			self::assertFalse($rows['forms.' . $operation]['allowed']);
			self::assertSame('forms_version', $rows['forms.' . $operation]['blockingGate']);
		}
		foreach (['read', 'results'] as $operation) {
			self::assertTrue($rows['forms.' . $operation]['allowed']);
		}

		$version = '5.5.1';
		self::assertSame(['code' => 'forms_version', 'version' => '5.5.1', 'supportedVersions' => ['5.5.2'], 'operations' => ['share', 'link', 'delete'],
			'tools' => ['forms_summarize_submissions', 'forms_export_submissions'], 'toolReason' => 'forms_analysis_version',
			'also' => ['tools' => ['forms_clone_form', 'forms_clone_question'], 'code' => 'forms_clone_version']],
			$this->inspector->effective('alice')['capabilityReasons']['forms']);
		$rows = $this->effective();
		self::assertSame('forms_version', $rows['forms.share']['blockingGate']);
		self::assertSame('forms_version', $rows['forms.link']['blockingGate']);
		foreach (['read', 'results', 'create', 'edit', 'settings'] as $operation) {
			self::assertTrue($rows['forms.' . $operation]['allowed']);
		}

		$version = '5.5.2';
		self::assertArrayNotHasKey('forms', $this->inspector->effective('alice')['capabilityReasons'] ?? []);
		self::assertTrue($probe->supports(StructureCapabilities::KEY));

		$hasStructureApi = false;
		$data = $this->inspector->effective('alice');
		self::assertSame(['code' => 'forms_capability_unknown', 'operations' => ['edit']], $data['capabilityReasons']['forms']);
		$rows = $this->effective();
		self::assertSame('forms_capability_unknown', $rows['forms.edit']['blockingGate']);
		foreach (['read', 'results', 'create', 'settings', 'share', 'link'] as $operation) {
			self::assertTrue($rows['forms.' . $operation]['allowed']);
		}
	}

	public function testT9EveryCatalogOperationHasItsFirstGateAndItsResolvedGrant(): void {
		$this->fx->config->user['alice']['mcp']['grant_notes_edit'] = '1';
		$this->fx->config->user['alice']['mcp']['grant_files_read'] = '0';
		$rows = $this->effective();

		$expected = 0;
		foreach (GrantCatalog::CATALOG as $operations) {
			$expected += count($operations);
		}
		$this->assertCount($expected, $rows);
		$this->assertSame([true, 'allowed', null, 'default'], self::summary($rows['notes.read']));
		$this->assertSame([true, 'allowed', null, 'individual_allow'], self::summary($rows['notes.edit']));
		$this->assertSame([false, 'grant', 'grant', 'default'], self::summary($rows['notes.delete']));
		$this->assertSame([false, 'grant', 'grant', 'individual_deny'], self::summary($rows['files.read']));
		$this->assertSame(['mode' => 'unrestricted', 'count' => null], $rows['notes.read']['scope']);
	}

	public function testT9AGrantStaysReadableWhileATemporaryGateBlocks(): void {
		$this->fx->config->user['alice']['mcp']['grant_notes_edit'] = '1';
		$this->fx->config->app['mcp']['service_enabled'] = '0';
		$rows = $this->effective();
		$this->assertSame([false, 'service', 'service', 'individual_allow'], self::summary($rows['notes.edit']));
		$this->assertTrue($rows['notes.edit']['grant']['allowed']);
		$this->assertSame([], $rows['notes.edit']['activationRequired']);

		$this->fx->config->app['mcp']['service_enabled'] = '1';
		unset($this->fx->config->user['alice']['mcp']['connected']);
		$this->assertSame([false, 'connection', 'connection', 'individual_allow'], self::summary($this->effective()['notes.edit']));
		$this->assertSame(['connection'], $this->effective()['notes.edit']['activationRequired']);
		$this->assertSame([], $this->effective()['notes.delete']['activationRequired']);
		unset($this->fx->config->user['alice']['mcp']['eligible']);
		$this->assertSame(['eligibility', 'connection'], $this->effective()['notes.edit']['activationRequired']);
		$this->fx->config->user['alice']['mcp']['deny_module_notes'] = 'unexpected';
		$this->assertSame([], $this->effective()['notes.edit']['activationRequired']);
		$this->assertSame('module_deny', $this->effective()['notes.edit']['grant']['source']);
	}

	/** T9: what the inspector allows is exactly what the tools' admission (connection + grant) allows. */
	public function testT9TheInspectorAgreesWithTheToolsAdmission(): void {
		$policy = $this->fx->policy($this->writer);
		foreach ([[], ['grant_deck_edit' => '1'], ['grant_files_read' => '0'], ['connected' => null]] as $values) {
			foreach ($values as $key => $value) {
				if ($value === null) {
					unset($this->fx->config->user['alice']['mcp'][$key]);
				} else {
					$this->fx->config->user['alice']['mcp'][$key] = $value;
				}
			}
			foreach ($this->effective() as $key => $row) {
				// The operation may itself hold a dot ('collective.create'): only the first one splits the module off.
				[$module, $operation] = explode('.', $key, 2);
				$tool = $policy->canConnect('alice') && $policy->granted('alice', $module, $operation);
				$this->assertSame($tool, $row['allowed'], $key . ' ' . json_encode($values));
			}
		}
	}

	public function testAnAccountThatDoesNotExistIsBlockedByTheAccountGate(): void {
		foreach ($this->effective('nobody') as $key => $row) {
			$this->assertSame([false, 'account'], [$row['allowed'], $row['blockingGate']], $key);
		}
	}

	/** T11: a change applies to the next question, which reads the policy again. */
	public function testT11TheNextQuestionReadsThePolicyAgain(): void {
		$this->assertFalse($this->effective()['notes.edit']['allowed']);
		$this->fx->config->user['alice']['mcp']['grant_notes_edit'] = '1';
		$this->assertTrue($this->effective()['notes.edit']['allowed']);
	}

	/** @return array<string, array{\Closure(self): void, string, string, array{reason:string, gate:?string, exclusion:?string, folder:?string}}> */
	public static function paths(): array {
		$none = static function (): void {};
		$answer = static fn (string $reason, ?string $gate, ?string $exclusion = null, ?string $folder = null): array
			=> ['reason' => $reason, 'gate' => $gate, 'exclusion' => $exclusion, 'folder' => $folder];
		return [
			'readable folder' => [$none, 'alice', '/Projects', $answer(I::ALLOWED, null)],
			'file at the top' => [$none, 'alice', '/notes.txt', $answer(I::ALLOWED, null)],
			'direct tag' => [$none, 'alice', '/Secret', $answer(I::EXCLUDED, 'exclusion', VisibilityGuard::EXPLAINED_TAG_DIRECT)],
			'inherited from a folder' => [$none, 'alice', '/Secret/plan.md', $answer(I::EXCLUDED, 'exclusion', VisibilityGuard::EXPLAINED_TAG_FOLDER, '/Secret')],
			'invalid configuration' => [static fn (self $t) => $t->fx->config->app['mcp'][VisibilityGuard::CONFIG_KEY] = '{}', 'alice', '/Projects',
				$answer(I::EXCLUDED, 'exclusion', VisibilityGuard::EXPLAINED_INVALID_CONFIGURATION)],
			'no native access' => [$none, 'alice', '/Locked', $answer(I::NO_NATIVE_ACCESS, 'native_acl')],
			'missing path' => [$none, 'alice', '/Nowhere', $answer(I::NOT_FOUND, 'native_acl')],
			'outside the Files scope' => [static fn (self $t) => $t->writer->setResourceScope($t->fx->revision(), 'root', 'alice', 'files', [$t->fx->archive]),
				'alice', '/Projects', $answer(I::OUT_OF_SCOPE, 'resource_scope')],
			'grant first' => [static fn (self $t) => $t->fx->config->user['alice']['mcp']['grant_files_read'] = '0', 'alice', '/Secret', $answer(I::BLOCKED, 'grant')],
			'service off' => [static fn (self $t) => $t->fx->config->app['mcp']['service_enabled'] = '0', 'alice', '/Projects', $answer(I::BLOCKED, 'service')],
			'unreadable scope' => [static fn (self $t) => $t->fx->database->dbal->executeStatement('DROP TABLE ' . ResourceScopeMapper::ITEMS_TABLE),
				'alice', '/Projects', $answer(I::NOT_EVALUATED, 'resource_scope_unknown')],
			'unreadable policy' => [static fn (self $t) => $t->fx->database->dbal->executeStatement('DELETE FROM mcp_policy_state'),
				'alice', '/Projects', $answer(I::NOT_EVALUATED, 'policy')],
			'account that does not exist' => [$none, 'nobody', '/Projects', $answer(I::BLOCKED, 'account')],
		];
	}

	#[DataProvider('paths')]
	public function testS13APathIsExplainedByTheDecisionOfTheTools(\Closure $arrange, string $uid, string $path, array $expected): void {
		$arrange($this);
		$this->assertSame($expected, $this->inspector->path($uid, $path));
		// The Files tools reach the path only when the inspector says allowed (visibility guard + native read).
		if (in_array($expected['reason'], [I::ALLOWED, I::EXCLUDED], true)) {
			$node = $this->fx->tree->node('/alice/files' . $path);
			$this->assertSame($expected['reason'] === I::ALLOWED, $this->fx->guard->isVisible($node) && $node->isReadable());
		}
	}

	/** @return array<string, array{string}> */
	public static function invalidPaths(): array {
		return ['parent segment' => ['/Projects/../Secret'], 'NUL' => ["/Projects\0"], 'control character' => ["/Pro\x01jects"]];
	}

	#[DataProvider('invalidPaths')]
	public function testAPathOutsideTheContractIsRefused(string $path): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->inspector->path('alice', $path);
	}

	/** B1 of the 13/A5 review: the path is read as the tools read it (PathGuard::normalize, '/' is the home). */
	public function testAPathIsNormalizedLikeTheTools(): void {
		$allowed = ['reason' => I::ALLOWED, 'gate' => null, 'exclusion' => null, 'folder' => null];
		foreach (['Projects', '/./Projects', '//Projects/', '\\Projects', '/Projects/.'] as $path) {
			$this->assertSame($allowed, $this->inspector->path('alice', $path), $path);
		}
		foreach (['', '/'] as $home) {
			$this->assertSame($allowed, $this->inspector->path('alice', $home), 'the home: ' . json_encode($home));
		}
	}

	/** B2 of the 13/A5 review: the exclusion is checked before the native read, as NodeAccess::get does. */
	public function testAnExcludedItemTheUserCannotReadIsExcludedFirst(): void {
		$id = (string)$this->fx->tree->addFolder('/alice/files/Closed', ['readable' => false]);
		$this->fx->tags[$id] = [ScopeFixture::HIDDEN_TAG];
		$this->assertSame(['reason' => I::EXCLUDED, 'gate' => 'exclusion', 'exclusion' => VisibilityGuard::EXPLAINED_TAG_DIRECT, 'folder' => null],
			$this->inspector->path('alice', '/Closed'));
	}

	public function testACalendarIsExplainedByTheCalendarExplainer(): void {
		$this->writer->setResourceScope($this->fx->revision(), 'root', 'alice', 'calendar', ['11']);
		$this->assertSame(['reason' => I::OUT_OF_SCOPE, 'gate' => 'resource_scope'], $this->inspector->calendar('alice', 'calendar', '12', 'read'));
		$this->assertSame(['reason' => I::ALLOWED, 'gate' => null], $this->inspector->calendar('alice', 'calendar', '11', 'read'));
	}

	/** @return array{?bool, string, ?string, string} allowed, reason, gate and grant source */
	private static function summary(array $row): array {
		return [$row['allowed'], $row['reasonCode'], $row['blockingGate'], $row['grant']['source']];
	}

	/**
	 * B1 of the merge review: candidates that cannot be built leave the scope gate not evaluated under the one name the
	 * admin page knows for it, resource_scope_unknown, the same as an unreadable scope.
	 */
	public function testUnbuildableCandidatesNameTheUnknownScopeGate(): void {
		$this->writer->setResourceScope($this->fx->revision(), 'root', 'alice', 'files', [$this->fx->projects]);
		$scope = $this->createMock(\OCA\Mcp\Access\ResourceScope\FilesScope::class);
		$scope->method('candidatesIn')->willThrowException(new \RuntimeException('Unresolved chain'));
		$resolver = $this->fx->resolver($this->writer);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $this->fx->tree->rootFolder());
		$inspector = new I($resolver, $root, $this->fx->guard, new CalendarAccessExplainer($resolver, new \OCA\Mcp\Modules\Calendar\NativeCalendarsAdapter(new CalendarAccess($this->fx->calendars)), new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions()), $scope);
		$this->assertSame(['reason' => I::NOT_EVALUATED, 'gate' => 'resource_scope_unknown', 'exclusion' => null, 'folder' => null],
			$inspector->path('alice', '/Projects'));
	}
}
