<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Pptx;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Editing\ReplacementReceipt;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficeDocumentText;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxDocument;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxReplacePlan;
use OCA\Mcp\Modules\Files\Office\Pptx\PptxReplaceReceipt;
use OCA\Mcp\Modules\Files\Office\Pptx\ReplacePptxHandler;
use OCA\Mcp\Modules\Files\Office\Pptx\ReplacePptxPreview;
use OCA\Mcp\Modules\Files\Office\PptxText;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Modules\Files\Tools\ReplacePptxText;
use OCA\Mcp\Modules\Files\Writing\ContentWritePlan;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\Contract\FilesActorRootFixture;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLockManager;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Tests\Unit\Tools\Files\AbsentFileTypePolicy;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** End-to-end tool tests for `files_office_pptx_replace`: grants, plan, disambiguation, confirmation, read-back and rendering. */
final class PptxReplaceToolTest extends TestCase {
	private const PATH = '/Decks/roadmap.pptx';
	private const NODE = '/alice/files/Decks/roadmap.pptx';

	private FakeTree $tree;
	private GrantPolicy $policy;
	private ReplacePptxText $tool;
	private OfficePackages $packages;

	/** @return void builds a full real pipeline over FakeTree and in-memory policy */
	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$this->tree->addFolder('/alice/files/Decks');
		$this->tree->addFile(self::NODE, self::samplePptx(), OfficeDocumentText::PPTX);

		$configData = new InMemoryConfig();
		$config = $configData->mock($this);
		$this->policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$this->policy->setGrant('alice', 'files', 'office_edit', true);
		$this->policy->setGrant('alice', 'files', 'edit', true);

		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(static fn (): string|false => tempnam(sys_get_temp_dir(), 'mcp-pptx-'));
		$this->packages = new OfficePackages($temp);

		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1790000000);

		$roots = FilesActorRootFixture::create($this, $this->tree->rootFolder());
		$visibility = new FilesAccessGuard($config, $this->createMock(ISystemTagObjectMapper::class), $this->tree->filesystemRoot(), $this->createMock(ISystemTagManager::class));
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$shared = new SharedWriteGuard($access);
		$locks = (new FakeLockManager())->service($this);
		$types = AbsentFileTypePolicy::gate($this);
		$backup = new FileBackup($apps, $users, $time, $config, $visibility, $locks);
		$replacement = new ProtectedFileReplacement(
			$roots,
			$visibility,
			new ContentWritePlan($shared, $access, $locks),
			$shared,
			$types,
			$backup,
			$locks,
			new ReplacementReceipt($visibility, $access),
			$this->tree->unchangedWrite(),
			$this->createMock(LoggerInterface::class),
		);
		$readLimit = new FileReadLimit($config);
		$pptx = new PptxDocument($this->packages);
		$gate = new OfficeEditAccess($this->policy);
		$plans = new PptxReplacePlan($gate, $replacement, $roots, $visibility, $readLimit, $pptx, new PlanState($config));
		$receipts = new PptxReplaceReceipt($roots, $visibility, $readLimit, $pptx);
		$this->tool = new ReplacePptxText(
			new ReplacePptxHandler($gate, $plans, $replacement, $receipts),
			new ReplacePptxPreview($plans),
		);
	}

	/** @return void resets translator after rendering tests */
	protected function tearDown(): void {
		Translator::reset();
		parent::tearDown();
	}

	/** The endpoint contract covers files.office_edit; both editor paths must reject a missing files.edit before reading. */
	#[TestWith([false], 'preview')]
	#[TestWith([true], 'confirmed execution')]
	public function testRequiresFilesEditBeforeReadingContent(bool $confirm): void {
		$this->policy->setGrant('alice', 'files', 'edit', false);
		$context = new ToolContext('alice');
		$args = ['path' => self::PATH, 'find' => 'Draft', 'replace' => 'Final'];
		try {
			if ($confirm) {
				$this->tool->execute($args + ['confirm' => true], $context);
			} else {
				$this->tool->preview($args, $context);
			}
			self::fail('Expected refusal when files.edit is denied');
		} catch (ToolFailure $e) {
			self::assertStringContainsString('files.edit', $e->getMessage());
		}
		self::assertSame([], $this->tree->opened);
		self::assertSame([], $this->tree->contentReads);
		self::assertSame([], $this->tree->ops);
	}

	/** Full flow: preview writes nothing, confirmed call with plan_state creates backup, writes once and confirms read-back. */
	public function testPlanConfirmWritesCreatesBackupAndVerifiesReadBack(): void {
		$original = $this->tree->nodes[self::NODE]['content'];
		$plan = $this->tool->preview(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap'], new ToolContext('alice'));

		self::assertFalse($plan['ambiguous']);
		self::assertSame(1, $plan['slide']);
		self::assertSame('Draft Roadmap', $plan['before']);
		self::assertSame('Final Roadmap', $plan['after']);
		self::assertNotEmpty($plan[PlanState::ARGUMENT]);
		self::assertSame([], $this->tree->ops, 'preview writes nothing');

		$raw = $this->tool->execute([
			'path' => self::PATH,
			'find' => 'Draft Roadmap',
			'replace' => 'Final Roadmap',
			'confirm' => true,
			PlanState::ARGUMENT => $plan[PlanState::ARGUMENT],
		], new ToolContext('alice'));
		$receipt = json_decode($raw['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);

		self::assertSame('replaced', $receipt['outcome']);
		self::assertTrue($receipt['verified']);
		self::assertTrue($receipt['contentVerified']);
		self::assertNotSame('', $receipt['backup']);
		self::assertSame($original, $this->tree->nodes['/alice/files' . $receipt['backup']]['content']);
		self::assertCount(1, array_filter($this->tree->ops, static fn (string $op): bool => $op === 'write ' . self::NODE));
		self::assertStringContainsString('Final Roadmap', $this->extractText($this->tree->nodes[self::NODE]['content']));
	}

	/** A genuine Strict package fails before a plan or any write, even if confirm is sent directly. */
	public function testStrictPresentationIsRefusedBeforePlanningOrWriting(): void {
		$parts = $this->parts(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'Draft'), null]]));
		$strict = OoxmlFixture::zip(array_map(static fn (string $xml): string => strtr($xml, [
			'http://schemas.openxmlformats.org/presentationml/2006/main' => 'http://purl.oclc.org/ooxml/presentationml/main',
			'http://schemas.openxmlformats.org/drawingml/2006/main' => 'http://purl.oclc.org/ooxml/drawingml/main',
			'http://schemas.openxmlformats.org/officeDocument/2006/relationships' => 'http://purl.oclc.org/ooxml/officeDocument/relationships',
		]), $parts));
		$this->tree->nodes[self::NODE]['content'] = $strict;
		$args = ['path' => self::PATH, 'find' => 'Draft', 'replace' => 'Final'];
		$context = new ToolContext('alice');

		foreach ([
			fn () => $this->tool->preview($args, $context),
			fn () => $this->tool->execute($args + ['confirm' => true, PlanState::ARGUMENT => 'stale'], $context),
		] as $request) {
			try {
				$request();
				self::fail('Expected an explicit Strict refusal');
			} catch (ToolFailure $error) {
				self::assertStringContainsString('Strict PowerPoint presentations cannot be edited', $error->getMessage());
			}
		}
		self::assertSame([], $this->tree->ops);
		self::assertSame($strict, $this->tree->nodes[self::NODE]['content']);
	}

	/** A PPTM edits slide text while preserving the VBA bytes and warning in the confirmed plan. */
	public function testMacroEnabledPresentationWarnsAndPreservesVba(): void {
		$parts = $this->parts(OoxmlFixture::pptx([[OoxmlFixture::shape('', 'Draft'), null]]));
		$vba = 'ppt/vbaProject.bin';
		$parts['[Content_Types].xml'] = OoxmlFixture::types([
			'ppt/presentation.xml' => 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml',
			'ppt/slides/slide1.xml' => 'application/vnd.openxmlformats-officedocument.presentationml.slide+xml',
			$vba => 'application/vnd.ms-office.vbaProject',
		]);
		$parts['ppt/_rels/presentation.xml.rels'] = str_replace('</Relationships>',
			'<Relationship Id="rIdVba" Type="http://schemas.microsoft.com/office/2006/relationships/vbaProject" Target="vbaProject.bin"/></Relationships>',
			$parts['ppt/_rels/presentation.xml.rels']);
		$parts[$vba] = "\x00VBA fixture\xFF";
		$path = '/Decks/roadmap.pptm';
		$node = '/alice/files' . $path;
		$this->tree->addFile($node, OoxmlFixture::zip($parts), OfficeDocumentText::PPTM);
		$args = ['path' => $path, 'find' => 'Draft', 'replace' => 'Final'];
		$context = new ToolContext('alice');

		$plan = $this->tool->preview($args, $context);
		self::assertContains('macros_preserved', array_column($plan['warnings'], 'code'));
		self::assertSame([], $this->tree->ops);
		$this->tool->execute($args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], $context);
		$written = $this->parts($this->tree->nodes[$node]['content']);
		self::assertStringContainsString('<a:t>Final</a:t>', $written['ppt/slides/slide1.xml']);
		foreach ($parts as $name => $xml) {
			if ($name !== 'ppt/slides/slide1.xml') {
				self::assertSame($xml, $written[$name], $name);
			}
		}
	}

	/** @param string $bytes PPTX archive bytes @return array<string,string> package parts */
	private function parts(string $bytes): array {
		$package = $this->packages->open($bytes);
		try {
			$parts = [];
			foreach ($package->entries() as $entry) {
				$parts[$entry['name']] = $package->part($entry['name']);
			}
			return $parts;
		} finally {
			$package->close();
		}
	}

	/** Ambiguous match lists occurrences in preview and refuses confirmation without occurrence. */
	public function testAmbiguousMatchListsOccurrencesAndRefusesConfirmWithoutChoice(): void {
		$plan = $this->tool->preview(['path' => self::PATH, 'find' => 'Milestone', 'replace' => 'Deliverable'], new ToolContext('alice'));

		self::assertTrue($plan['ambiguous']);
		self::assertSame(2, $plan['total_occurrences']);
		self::assertCount(2, $plan['occurrences']);
		self::assertArrayNotHasKey(PlanState::ARGUMENT, $plan);

		try {
			$this->tool->execute([
				'path' => self::PATH,
				'find' => 'Milestone',
				'replace' => 'Deliverable',
				'confirm' => true,
				PlanState::ARGUMENT => 'ignored',
			], new ToolContext('alice'));
			self::fail('Expected refusal for ambiguous confirm without occurrence');
		} catch (ToolFailure $e) {
			self::assertStringContainsString('2 occurrences', $e->getMessage());
		}
		self::assertSame([], $this->tree->ops);
	}

	/** Changing the file between plan and confirm triggers PlanChanged; stale explicit ETag refuses both plan and confirm. */
	public function testPlanChangedStaleEtagAndMissingPlanStateProtectTheWrite(): void {
		$plan = $this->tool->preview(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap'], new ToolContext('alice'));

		try {
			$this->tool->execute(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap', 'confirm' => true], new ToolContext('alice'));
			self::fail('Expected ArgumentValidationException when plan_state is omitted');
		} catch (ArgumentValidationException $e) {
			self::assertSame(PlanState::ARGUMENT, $e->details()['field']);
		}

		$this->tree->nodes[self::NODE]['etag'] = 'changed-etag';
		try {
			$this->tool->execute([
				'path' => self::PATH,
				'find' => 'Draft Roadmap',
				'replace' => 'Final Roadmap',
				'confirm' => true,
				PlanState::ARGUMENT => $plan[PlanState::ARGUMENT],
			], new ToolContext('alice'));
			self::fail('Expected PlanChanged');
		} catch (PlanChanged $e) {
			self::assertNotSame($plan[PlanState::ARGUMENT], $e->plan[PlanState::ARGUMENT]);
			self::assertNotEmpty($e->plan['warnings']);
		}

		try {
			$this->tool->preview(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap', 'etag' => 'old-etag'], new ToolContext('alice'));
			self::fail('Expected stale ETag refusal');
		} catch (ToolFailure $e) {
			self::assertStringContainsString('etag', strtolower($e->getMessage()));
		}
		self::assertSame([], $this->tree->ops);
	}

	/** Shared presentations ask for confirm_shared before writing, and succeed once confirmed. */
	public function testSharedPresentationRequiresConfirmShared(): void {
		$sharedNode = '/alice/files/Shared/deck.pptx';
		$this->tree->addFile($sharedNode, self::samplePptx(), OfficeDocumentText::PPTX, ['scope' => 'shared']);
		$plan = $this->tool->preview(['path' => '/Shared/deck.pptx', 'find' => 'Draft Roadmap', 'replace' => 'Shared Final'], new ToolContext('alice'));
		self::assertTrue($plan['requiresSharedConfirmation']);

		$first = json_decode($this->tool->execute([
			'path' => '/Shared/deck.pptx',
			'find' => 'Draft Roadmap',
			'replace' => 'Shared Final',
			'confirm' => true,
			PlanState::ARGUMENT => $plan[PlanState::ARGUMENT],
		], new ToolContext('alice'))['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertTrue($first['requiresConfirmation']);
		self::assertSame([], $this->tree->ops);

		$second = json_decode($this->tool->execute([
			'path' => '/Shared/deck.pptx',
			'find' => 'Draft Roadmap',
			'replace' => 'Shared Final',
			'confirm' => true,
			'confirm_shared' => true,
			PlanState::ARGUMENT => $plan[PlanState::ARGUMENT],
		], new ToolContext('alice'))['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('replaced', $second['outcome']);
		self::assertTrue($second['verified']);
	}

	/** Non-PPTX files are refused cleanly before opening any archive. */
	public function testRefusesNonPptxFiles(): void {
		$this->tree->addFile('/alice/files/Decks/notes.md', 'Draft Roadmap', 'text/markdown');
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('PowerPoint');
		$this->tool->preview(['path' => '/Decks/notes.md', 'find' => 'Draft Roadmap', 'replace' => 'Final'], new ToolContext('alice'));
	}

	/** Whichever read after the write finds the scope unreadable, the 503 is marked as coming after it. */
	#[TestWith([0], 'copy made, nothing written yet')]
	#[TestWith([1], 'receipt of the write')]
	#[TestWith([3], 'read-back of the presentation')]
	public function testAnUnreadableScopeAfterTheWriteIsMarked(int $nth): void {
		$plan = $this->tool->preview(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap'], new ToolContext('alice'));
		$original = $this->tree->nodes[self::NODE]['content'];
		$reads = 0;
		$this->tree->beforeGet = function (string $asked) use ($nth, $original, &$reads): void {
			$copied = array_filter(array_keys($this->tree->nodes), static fn (string $path): bool => str_ends_with($path, '.bak')) !== [];
			if ($asked === self::NODE && ($nth === 0 ? $copied : $this->tree->nodes[self::NODE]['content'] !== $original && ++$reads === $nth)) {
				throw new PolicyUnavailable('Policy');
			}
		};
		try {
			$this->tool->execute(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => 'Final Roadmap', 'confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], new ToolContext('alice'));
			self::fail("read $nth never happened");
		} catch (PolicyUnavailable $failure) {
			self::assertSame(['Policy', true], [$failure->getMessage(), $failure->uncertain]);
			self::assertSame($nth === 0, $this->tree->nodes[self::NODE]['content'] === $original);
			self::assertStringContainsString(['UnchangedWrite', 'ReplacementReceipt', 2 => '', 3 => 'PptxReplaceReceipt'][$nth], $failure->getPrevious()?->getTraceAsString() ?? '');
		}
	}

	/** Unconfirmed read-back reports uncertain honestly without retrying or rolling back. */
	#[TestWith([false], 'different text')]
	#[TestWith([true], 'saved slide exceeds the archive XML budget')]
	public function testUnconfirmedReadBackReportsUncertainWithoutRetrying(bool $overBudget): void {
		$part = 'ppt/slides/slide2.xml';
		$expected = 'Text That Is Not There';
		if ($overBudget) {
			// Model the stored bytes seen after the write, with the expected text but more XML than the archive admits.
			$part = 'ppt/slides/slide1.xml';
			$expected = 'Final';
			$parts = $this->parts(OoxmlFixture::pptx([[OoxmlFixture::shape('', $expected), null]]));
			$parts[$part] .= str_repeat(' ', 3500000);
			$media = 'ppt/media/video.mp4';
			$parts[$media] = random_bytes(15 * 1024 * 1024);
			$this->tree->addFile(self::NODE, OoxmlFixture::zip($parts, [$part => true, $media => true]), OfficeDocumentText::PPTX);
		}
		$configData = new InMemoryConfig();
		$config = $configData->mock($this);
		$roots = FilesActorRootFixture::create($this, $this->tree->rootFolder());
		$visibility = new FilesAccessGuard($config, $this->createMock(ISystemTagObjectMapper::class), $this->tree->filesystemRoot(), $this->createMock(ISystemTagManager::class));
		$receipts = new PptxReplaceReceipt($roots, $visibility, new FileReadLimit($config), new PptxDocument($this->packages));

		$built = [
			'inspect' => ['path' => self::PATH],
			'analysis' => [
				'macros' => false,
				'expectedParagraph' => $expected,
				'selected' => ['slide' => 1, 'location' => 'slide', 'part' => $part, 'shape' => 's', 'shapeIndex' => 0, 'paragraphIndex' => 0, 'occurrence' => 1, 'before' => 'Draft', 'after' => 'Final'],
			],
		];
		$result = $receipts->verify('alice', $built, ['outcome' => 'replaced', 'verified' => true, 'backup' => '/MCP backups/Decks/roadmap.pptx.bak']);

		self::assertSame('uncertain', $result['outcome']);
		self::assertFalse($result['verified']);
		self::assertFalse($result['contentVerified']);
		self::assertStringContainsString('/MCP backups/Decks/roadmap.pptx.bak', $result['message']);
		if ($overBudget) {
			self::assertStringContainsString('Reduce embedded media or use the Nextcloud editor.', $result['message']);
		}
	}

	/** Choice and Fallback are separate occurrences and confirmation edits only the warned variant. */
	public function testAlternateContentWarnsAndEditsOnlyTheSelectedVariant(): void {
		$shape = OoxmlFixture::shape('', 'Draft');
		$alternate = '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">'
			. '<mc:Choice Requires="a">' . $shape . '</mc:Choice><mc:Fallback>' . $shape . '</mc:Fallback></mc:AlternateContent>';
		$this->tree->nodes[self::NODE]['content'] = OoxmlFixture::pptx([[$alternate, null]]);
		$context = new ToolContext('alice');
		$args = ['path' => self::PATH, 'find' => 'Draft', 'replace' => 'Final'];
		$list = $this->tool->preview($args, $context);
		self::assertSame(2, $list['total_occurrences']);
		self::assertSame(['choice', 'fallback'], array_column($list['occurrences'], 'variant'));
		self::assertStringContainsString('These matches include compatibility variants.', $list['warnings'][0]['message']);
		$rendered = (string)FilesPlanRenderer::render('files_office_pptx_replace', $list);
		self::assertStringContainsString('Choice', $rendered);
		self::assertStringContainsString('Fallback', $rendered);
		self::assertContains('alternate_shape', array_column($list['warnings'], 'code'));

		$args['occurrence'] = 2;
		$plan = $this->tool->preview($args, $context);
		self::assertContains('alternate_shape', array_column($plan['warnings'], 'code'));
		self::assertSame([], $this->tree->ops);
		$this->tool->execute($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], $context);

		$package = $this->packages->open($this->tree->nodes[self::NODE]['content']);
		try {
			$xml = $package->part('ppt/slides/slide1.xml');
			self::assertMatchesRegularExpression('~<mc:Choice[^>]*>.*?<a:t>Draft</a:t>.*?</mc:Choice>~s', $xml);
			self::assertMatchesRegularExpression('~<mc:Fallback>.*?<a:t>Final</a:t>.*?</mc:Fallback>~s', $xml);
		} finally {
			$package->close();
		}
	}

	/** Plan renders clearly in English and pt-BR for both single and ambiguous plans, keeping hostile Markdown inert. */
	public function testPlanRendersInEnglishAndPortugueseAndKeepsHostileMarkdownInert(): void {
		$single = $this->tool->preview(['path' => self::PATH, 'find' => 'Draft Roadmap', 'replace' => '**Bold** [x](javascript:1) ### Warnings'], new ToolContext('alice'));
		$single['macros'] = true;
		$en = (string)FilesPlanRenderer::render('files_office_pptx_replace', $single);
		self::assertStringContainsString('**/Decks/roadmap.pptx**', $en);
		self::assertStringContainsString('Slide 1', $en);
		self::assertStringContainsString('macros', $en);
		self::assertStringNotContainsString("\n### Warnings", $en);
		self::assertStringContainsString('\[x\]\(javascript:1)', $en);

		Translator::use(new JsonL10n('pt_BR'));
		$pt = (string)FilesPlanRenderer::render('files_office_pptx_replace', $single);
		self::assertNotSame($en, $pt);
		self::assertStringContainsString('Substituir texto na apresentação', $pt);
		self::assertStringContainsString('macros', $pt);

		$ambiguous = $this->tool->preview(['path' => self::PATH, 'find' => 'Milestone', 'replace' => 'Deliverable'], new ToolContext('alice'));
		$ptAmbiguous = (string)FilesPlanRenderer::render('files_office_pptx_replace', $ambiguous);
		self::assertStringContainsString('Várias ocorrências encontradas', $ptAmbiguous);
		self::assertStringContainsString('#1', $ptAmbiguous);
		self::assertStringContainsString('#2', $ptAmbiguous);
	}

	/** @return string PPTX with two slides: one unique phrase and one repeated word */
	private static function samplePptx(): string {
		return OoxmlFixture::pptx([
			[OoxmlFixture::shape('', 'Draft Roadmap', 'Milestone one'), null],
			[OoxmlFixture::shape('', 'Milestone two'), null],
		]);
	}

	/** @param string $bytes PPTX archive bytes @return string extracted text */
	private function extractText(string $bytes): string {
		$pkg = $this->packages->open($bytes);
		try {
			return PptxText::extract($pkg);
		} finally {
			$pkg->close();
		}
	}
}
