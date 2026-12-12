<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Files_Versions\Versions\FakeVersion;
use OCA\Files_Versions\Versions\FakeVersionManager;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCA\Mcp\Tests\Unit\Contract\EffectContracts\FilesContractWiring;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;
use OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Integration\VersionTools;
use OCA\Mcp\Mcp\Tools\RendersPlans;
use PHPUnit\Framework\Attributes\DataProvider;

/** The Markdown a person reads for every Files write plan, built from the plans the module really returns. */
final class FilesPlanRendererTest extends FilesToolsTestCase {
	use \OCA\Mcp\Tests\Unit\Tools\AssertsReadablePlans;

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/Stubs/versions_api.php';
		$this->tree->addFile('/alice/files/Documentos/plano.md', "um\ndois\n", 'text/markdown');
		$this->tree->addFolder('/alice/files/Arquivo');
		$backup = $this->createMock(FileBackup::class);
		$manager = FakeVersionManager::with([new FakeVersion(1759100000, 1759100000, 4, 'text/markdown', 'ata.md')]);
		$container = $this->createMock(\Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id) => $id === 'OCA\Files_Versions\Versions\IVersionManager' ? $manager : null);
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$versions = new VersionTools($this->apps, $this->users, $backup, $access, $container);
		$this->module = FilesCatalogWiring::replacing($this->module, [VersionTools::class => $versions]);
	}

	protected function tearDown(): void {
		Translator::reset();
		parent::tearDown();
	}

	/** @return string the body of the tool's plan, in the language of the current translator */
	private function body(string $tool, array $arguments): string {
		$body = $this->module->renderPlan($tool, $this->plan($tool, $arguments));
		$this->assertNotNull($body, $tool);
		$this->assertStringNotContainsString('{', $body, 'no JSON in a human text');
		return $body;
	}

	/** @return array<string, array{string, array<string, mixed>}> every write tool with arguments that plan cleanly */
	public static function toolsProvider(): array {
		return [
			'edit' => ['files_edit', ['path' => '/Documentos/plano.md', 'content' => "um\ntrês\n"]],
			'replace' => ['files_replace', ['path' => '/Documentos/plano.md', 'old' => 'dois', 'new' => 'quatro']],
			'checkout' => ['files_checkout', ['path' => '/Documentos/ata.md']],
			'copy' => ['files_copy', ['from' => '/Documentos/ata.md', 'to' => '/Arquivo/ata.md']],
			'mkdir' => ['files_mkdir', ['path' => '/Arquivo/2026/Q3']],
			'move' => ['files_move', ['from' => '/Documentos/ata.md', 'to' => '/Arquivo/ata.md']],
			'batch' => ['files_move_batch', ['moves' => [['from' => '/Documentos/ata.md', 'to' => '/Arquivo/ata.md']], 'mkdirs' => ['/Novo']]],
			'restore' => ['files_version_restore', ['path' => '/Documentos/ata.md', 'version' => '1759100000']],
			'upload' => ['files_upload', ['path' => '/Arquivo/Relatório.docx', 'size' => 2048]],
			'create' => ['files_create', ['path' => '/Arquivo/notas.md', 'content' => "# Notas\nlinha 2"]],
		];
	}

	public function testUploadNamesTheFileTheFolderTheLinkAndTheLimit(): void {
		Translator::use(new JsonL10n('pt_BR'));
		$body = $this->body('files_upload', ['path' => '/Arquivo/Relatório.docx', 'size' => 2048]);

		$this->assertStringContainsString('**/Arquivo/Relatório.docx**', $body);
		$this->assertStringContainsString('Dentro de: **/Arquivo**', $body);
		$this->assertStringContainsString('2 KB', $body);
		$this->assertStringContainsString('15 minutos', $body);
		$this->assertStringContainsString('50 MB', $body);
		$this->assertStringContainsString('nada é sobrescrito', mb_strtolower($body));
		// M1: the promise is about a file WITH content; an empty one created in the same instant may be taken over.
		$this->assertStringContainsString('com conteúdo', $body);
	}

	/** The text of files_create is shown as a quote: a heading or a link in it stays inert and cannot open a section. */
	public function testCreateQuotesTheContentInertly(): void {
		$body = $this->body('files_create', ['path' => '/Arquivo/notas.md', 'content' => "# Título\n[clique](javascript:alert(1)) <b>x</b>\n### Warnings"]);

		$this->assertStringContainsString('**/Arquivo/notas.md**', $body);
		$this->assertStringContainsString("Content:\n> \\# Título\n> \\[clique\\]\\(javascript:alert(1)) \\<b\\>x\\</b\\>\n> \\#\\#\\# Warnings", $body);
		$this->assertStringNotContainsString("\n### ", $body);
		$this->assertStringNotContainsString('<b>', $body);
	}

	public function testALongCreateContentShowsOnlyItsBeginning(): void {
		$body = $this->body('files_create', ['path' => '/Arquivo/longo.txt', 'content' => str_repeat('a', 3000)]);

		$this->assertStringContainsString('Beginning of the content:', $body);
		$this->assertStringContainsString(str_repeat('a', \OCA\Mcp\Modules\Files\Creation\FileCreation::PREVIEW_CHARS) . '…', $body);
		$this->assertStringNotContainsString(str_repeat('a', \OCA\Mcp\Modules\Files\Creation\FileCreation::PREVIEW_CHARS + 1), $body);
		$this->assertStringContainsString('2.9 KB', $body);
	}

	/**
	 * B7: a file name with Markdown, a link, HTML and a forged section, planned by the module itself, renders inert for
	 * both new file tools. It has no "/" because a name cannot hold one: the path would name another folder.
	 */
	public function testHostileNamesOfNewFilesStayInert(): void {
		$name = '**x** [l](javascript:alert(1)) <b>y a_b*c ### Warnings &amp; Nothing was changed.md';
		foreach (['files_upload' => [], 'files_create' => ['content' => 'texto']] as $tool => $extra) {
			$plan = $this->plan($tool, ['path' => '/Arquivo/' . $name] + $extra);
			$this->assertSame($name, $plan['name'], $tool);
			$this->assertHostileNameStaysInert($this->module, $tool, $plan, $name);
		}
	}

	public function testAnEmptyCreateSaysSo(): void {
		$this->assertStringContainsString('The file is empty.', $this->body('files_create', ['path' => '/Arquivo/vazio.txt', 'content' => '']));
	}

	/** The plan of files_upload_base64 names the new file, its folder, its decoded size and the limit. */
	public function testUploadBase64NamesTheFileTheFolderTheSizeAndTheLimit(): void {
		$payload = "binary \x00\xff payload";
		$plan = [
			'action' => 'files_upload_base64', 'path' => '/Arquivo/foto.png', 'name' => 'foto.png', 'folder' => '/Arquivo',
			'size' => strlen($payload), 'sha256' => hash('sha256', $payload),
			'maxBytes' => \OCA\Mcp\Modules\Files\Checkout\CheckoutService::DEFAULT_MAX_BYTES,
			'access' => [], 'shared' => [], 'requiresSharedConfirmation' => false, 'recoverable' => true,
			'consequence' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planNewFileConsequence(),
			'message' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planUploadBase64(),
		];
		$body = \OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer::render('files_upload_base64', $plan);
		$this->assertNotNull($body);
		$this->assertStringContainsString('**/Arquivo/foto.png**', $body);
		$this->assertStringContainsString('**/Arquivo**', $body);
		$this->assertStringContainsString('17 B', $body);
		$this->assertStringContainsString('50 MB', $body);
	}

	/** The plan of files_replace_base64 names the file, the size before and after, and the limit. */
	public function testReplaceBase64NamesTheFileTheSizesAndTheLimit(): void {
		$payload = "binary \x00\xff payload";
		$plan = [
			'action' => 'files_replace_base64', 'path' => '/Documentos/ata.md', 'access' => [], 'shared' => [],
			'requiresSharedConfirmation' => false,
			'replaces' => ['path' => '/Documentos/ata.md', 'fileId' => 102, 'size' => 10, 'etag' => 'e102+'],
			'backup' => '/MCP backups', 'recoverable' => true, 'backupNote' => 'note',
			'size' => strlen($payload), 'sha256' => hash('sha256', $payload),
			'maxBytes' => \OCA\Mcp\Modules\Files\Checkout\CheckoutService::DEFAULT_MAX_BYTES,
			'message' => \OCA\Mcp\Modules\Files\Presentation\EditingMessages::planReplaceBase64(),
		];
		$body = \OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer::render('files_replace_base64', $plan);
		$this->assertNotNull($body);
		$this->assertStringContainsString('**/Documentos/ata.md**', $body);
		$this->assertStringContainsString('10 B \u2192 17 B', $body);
		$this->assertStringContainsString('50 MB', $body);
		$this->assertStringContainsString('**/MCP backups**', $body);
	}

	#[DataProvider('toolsProvider')]
	public function testEveryToolRendersInEnglishAndPortuguese(string $tool, array $arguments): void {
		$english = $this->body($tool, $arguments);
		Translator::use(new JsonL10n('pt_BR'));
		$portuguese = $this->body($tool, $arguments);

		$this->assertNotSame($english, $portuguese);
		$this->assertStringContainsString('/', $english);
	}

	public function testModuleIsAPlanRenderer(): void {
		$this->assertInstanceOf(RendersPlans::class, $this->module);
	}

	public function testEditShowsBeforeAfterSizeAndBackup(): void {
		$body = $this->body('files_edit', ['path' => '/Documentos/plano.md', 'content' => "um\ntrês\n"]);

		$this->assertStringContainsString('**/Documentos/plano.md**', $body);
		$this->assertStringContainsString('«dois»', $body);
		$this->assertStringContainsString('«três»', $body);
		$this->assertStringContainsString('8 B → 9 B', $body);
		$this->assertStringContainsString('MCP backups', $body);
	}

	public function testEditExcerptIsCutAt200Characters(): void {
		$this->tree->addFile('/alice/files/Documentos/longo.md', "x\n", 'text/markdown');
		$body = $this->body('files_edit', ['path' => '/Documentos/longo.md', 'content' => str_repeat('a', 500) . "\n"]);

		$this->assertStringContainsString(str_repeat('a', 200) . '…', $body);
		$this->assertStringNotContainsString(str_repeat('a', 201), $body);
	}

	public function testEditOfASharedFileSaysWhoSharedItAndAsksForTheExtraConfirmation(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', "a\n", 'text/markdown', ['scope' => 'shared']);
		Translator::use(new JsonL10n('pt_BR'));
		$body = $this->body('files_edit', ['path' => '/Compartilhado/plano.md', 'content' => "b\n"]);

		$this->assertStringContainsString('Paulo Exemplo', $body);
		$this->assertStringContainsString('confirmação', $body);
	}

	/** A folder the batch cannot create is named with its reason, and is not listed among the folders to be made. */
	public function testMoveBatchNamesAFolderItCannotCreate(): void {
		$this->tree->addFile('/alice/files/Documentos/ata.md', 'ata', 'text/markdown');
		$this->tree->addFile('/alice/files/Ocupado', 'um arquivo', 'text/plain');
		Translator::use(new JsonL10n('pt_BR'));
		$body = $this->body('files_move_batch', [
			'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Novo/ata.md']],
			'mkdirs' => ['/Novo', '/Ocupado'],
		]);

		$this->assertStringContainsString("Pastas que não podem ser criadas, então nada do lote é executado:\n- **/Ocupado** — ", $body);
		$this->assertStringContainsString('Pastas que serão criadas antes: **/Novo**' . "\n", $body);
	}

	/** M1: a folder made in somebody else's share is named in the plan, in every language, with the extra confirmation. */
	public function testMoveBatchNamesAFolderCreatedInASharedFolder(): void {
		$this->tree->addFile('/alice/files/Documentos/ata.md', 'ata', 'text/markdown');
		$this->tree->addFolder('/alice/files/Arquivado');
		$this->tree->addFolder('/alice/files/Engenharia', ['scope' => 'team']);
		$this->tree->mountPath = '/alice/files/Engenharia';
		foreach (['pt_BR' => 'Pastas criadas em local compartilhado, que também exigem a confirmação de conteúdo compartilhado:',
			'es' => 'Carpetas creadas en un lugar compartido, que también requieren la confirmación de contenido compartido:',
			'en' => 'Folders created in a shared location, which also need the shared-content confirmation:'] as $language => $heading) {
			Translator::use(new JsonL10n($language));
			$body = $this->body('files_move_batch', [
				'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Arquivado/ata.md']],
				'mkdirs' => ['/Engenharia/Nova'],
			]);

			$this->assertStringContainsString($heading . "\n- **/Engenharia/Nova**", $body, $language);
		}
	}

	public function testMoveBatchInPortugueseListsFromToCreatedFoldersAndUndo(): void {
		$this->tree->addFile('/alice/files/Documentos/ata.md', 'ata', 'text/markdown');
		Translator::use(new JsonL10n('pt_BR'));
		$body = $this->body('files_move_batch', [
			'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Arquivo/ata.md'], ['from' => '/Documentos/nada.md', 'to' => '/Arquivo/nada.md']],
			'mkdirs' => ['/Novo'],
		]);

		$this->assertStringContainsString('Mover 1 item:', $body);
		$this->assertStringContainsString('**/Documentos/ata.md** → **/Arquivo/ata.md**', $body);
		$this->assertSame(1, substr_count($body, '**/Documentos/nada.md**'), 'the denied item shows once in its heading, not in the move list');
		$this->assertStringNotContainsString("- **/Documentos/nada.md** → **/Arquivo/nada.md**\n\nPastas", $body);
		$this->assertStringContainsString('**/Novo**', $body);
		$this->assertStringContainsString('desfazer', $body);
	}

	public function testEditInPortugueseText(): void {
		Translator::use(new JsonL10n('pt_BR'));
		$body = $this->body('files_edit', ['path' => '/Documentos/plano.md', 'content' => "um\ntrês\n"]);

		$this->assertStringContainsString('Sobrescrever o conteúdo de', $body);
		$this->assertStringContainsString('Antes:', $body);
	}

	public function testUndoBatchListsWhatGoesBack(): void {
		$id = $this->json('files_move_batch', [
			'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Arquivo/ata.md']],
			'confirm' => true,
		])['batch_id'];
		$body = $this->body('files_undo_batch', ['batch_id' => $id]);

		$this->assertStringContainsString('**/Arquivo/ata.md** → **/Documentos/ata.md**', $body);
		Translator::use(new JsonL10n('pt_BR'));
		$this->assertStringContainsString('Desfazer', $this->body('files_undo_batch', ['batch_id' => $id]));
	}

	public function testRestoreShowsTheVersionDateInTheUserTimezone(): void {
		$plan = $this->plan('files_version_restore', ['path' => '/Documentos/ata.md', 'version' => '1759100000']);
		$plan['timezone'] = 'America/Sao_Paulo';

		$body = (string)$this->module->renderPlan('files_version_restore', $plan);

		// 1759100000 = 2025-09-28 22:53:20 UTC = 19:53 in São Paulo.
		$this->assertStringContainsString('09/28/2025 19:53', $body);
	}

	public function testRestoreDateIsInTheLanguageFormatOfTheUser(): void {
		Translator::use(new JsonL10n('pt_BR'));
		$plan = $this->plan('files_version_restore', ['path' => '/Documentos/ata.md', 'version' => '1759100000']);
		$plan['timezone'] = 'America/Sao_Paulo';

		$this->assertStringContainsString('Voltar **/Documentos/ata.md** para a versão de 28/09/2025 19:53.', (string)$this->module->renderPlan('files_version_restore', $plan));
	}

	public function testMissingKeysGiveNull(): void {
		foreach (['files_edit', 'files_replace', 'files_checkout', 'files_copy', 'files_mkdir', 'files_move', 'files_move_batch', 'files_undo_batch', 'files_version_restore', 'files_list', 'files_share', 'files_unshare'] as $tool) {
			$this->assertNull(FilesPlanRenderer::render($tool, []), $tool);
			$this->assertNull($this->module->renderPlan($tool, ['unknown' => 1]), $tool);
		}
	}

	public function testGarbageInThePlanNeverThrows(): void {
		$this->assertNull(FilesPlanRenderer::render('files_move_batch', ['order' => 'x']));
		$this->assertNull(FilesPlanRenderer::render('files_edit', ['path' => ['a'], 'diff' => 5]));
	}

	/** Every write tool of the module renders a plan of its own: none falls back to the generic field list. */
	public function testEveryWriteToolHasAReadablePlan(): void {
		$plans = [];
		foreach (self::toolsProvider() as [$tool, $arguments]) {
			$plans[$tool] = $this->plan($tool, $arguments);
		}
		// An undo needs a batch that really ran, so one move is confirmed first and its id is undone.
		$this->tree->addFile('/alice/files/Documentos/lote.md', 'lote', 'text/markdown');
		$ran = $this->module->call('files_move_batch', ['moves' => [['from' => '/Documentos/lote.md', 'to' => '/Arquivo/lote.md']], 'confirm' => true], 'alice');
		$batchId = json_decode($ran['content'][0]['text'], true)['batch_id'];
		$plans['files_undo_batch'] = $this->plan('files_undo_batch', ['batch_id' => $batchId]);
		// The update of a web-made share carries the most text: both notes, the name and the re-share line.
		$this->sharePolicy->setGrant('alice', 'files', 'share', true);
		$this->shares->add(['node' => $this->tree->nodes['/alice/files/Documentos/ata.md']['id'], 'with' => 'bruno', 'permissions' => 19,
			'note' => 'antes', 'nodeObject' => $this->tree->node('/alice/files/Documentos/ata.md')]);
		$plans['files_share'] = $this->plan('files_share', ['path' => '/Documentos/ata.md', 'with' => 'user:bruno', 'note' => 'depois', 'expires' => '2026-12-31']);
		// The removal of a share names the recipient and the file, the two texts other people can write.
		$this->sharePolicy->setGrant('alice', 'files', 'link', true);
		$plans['files_unshare'] = $this->plan('files_unshare', ['path' => '/Documentos/ata.md', 'with' => 'user:bruno']);
		// The tag change runs on the native DAV pipeline, which this fake tree has not: its plan is the sample whose keys
		// SetTagTest keeps equal to the real plan's.
		$plans['files_set_tag'] = \OCA\Mcp\Tests\Unit\Modules\Files\SetTagWorld::samplePlan();
		// The comment runs on the native DAV pipeline, which this fake tree has not: its plan is the sample whose keys
		// AddCommentTest keeps equal to the real plan's.
		$plans['files_add_comment'] = \OCA\Mcp\Tests\Unit\Modules\Files\CommentWorld::samplePlan();
		$favorite = new \OCA\Mcp\Tests\Unit\Modules\Files\FavoriteWriteWorld(fn (string $class): object => $this->createMock($class));
		$plans['files_set_favorite'] = $favorite->tool->preview(['path' => '/shared.txt', 'favorite' => true], new \OCA\Mcp\Mcp\Tools\ToolContext('alice'));
		$plans['files_office_docx_replace'] = $this->docxPlan();
		// Full PPTX plans and both languages are exercised by PptxReplaceToolTest.
		$plans['files_office_pptx_replace'] = ['path' => '/slides.pptx', 'slide' => 1, 'shape' => 'Title', 'before' => 'Draft', 'after' => 'Final'];
		// The cell edit reads a real workbook through the guarded replacement, which this fake tree has not: its plan is
		// the sample whose keys XlsxSetCellsHandlerTest keeps equal to the real plan's.
		$plans['files_office_xlsx_set_cells'] = \OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx\XlsxEditFixture::samplePlan();
		// The attachment tools need an origin this wiring has not: their samples keep the keys of the real plans (flow tests).
		$plans['files_import_attachment'] = \OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentPlanSamples::import();
		$plans['files_replace_with_attachment'] = \OCA\Mcp\Tests\Unit\Modules\Files\Importing\AttachmentPlanSamples::replace();
		// The base64 upload runs the real protected destination, which this wiring has not: its plan is the sample whose
		// keys FilesBase64TransferTest keeps equal to the real plan's.
		$payload = "binary \x00\xff payload";
		$plans['files_upload_base64'] = [
			'action' => 'files_upload_base64',
			'path' => '/Arquivo/foto.png',
			'name' => 'foto.png',
			'folder' => '/Arquivo',
			'size' => strlen($payload),
			'sha256' => hash('sha256', $payload),
			'maxBytes' => \OCA\Mcp\Modules\Files\Checkout\CheckoutService::DEFAULT_MAX_BYTES,
			'access' => [],
			'shared' => [],
			'requiresSharedConfirmation' => false,
			'recoverable' => true,
			'consequence' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planNewFileConsequence(),
			'message' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planUploadBase64(),
		];
		// The base64 replacement runs the real protected replacement, which this wiring has not: its plan is the
		// sample whose keys FilesBase64TransferTest keeps equal to the real plan's.
		$plans['files_replace_base64'] = [
			'action' => 'files_replace_base64',
			'path' => '/Documentos/ata.md',
			'access' => [],
			'shared' => [],
			'requiresSharedConfirmation' => false,
			'replaces' => ['path' => '/Documentos/ata.md', 'fileId' => 102, 'size' => 10, 'etag' => 'e102+'],
			'backup' => '/MCP backups',
			'recoverable' => true,
			'backupNote' => 'The previous content stays available in the backup folder.',
			'size' => strlen($payload),
			'sha256' => hash('sha256', $payload),
			'maxBytes' => \OCA\Mcp\Modules\Files\Checkout\CheckoutService::DEFAULT_MAX_BYTES,
			'message' => \OCA\Mcp\Modules\Files\Presentation\EditingMessages::planReplaceBase64(),
		];
		$this->assertEveryWriteToolHasAReadablePlan($this->module, \OCA\Mcp\Tests\Unit\Tools\Files\Deletion\DeletePlanContract::include($this, $this->tree, $plans));
	}

	/** @return void Adjacent matches have independent positions and strong markup on the matched text alone. */
	public function testDocxPlanHighlightsEachOccurrence(): void {
		$plan = $this->docxPlan('<w:p><w:r><w:t>Prefix</w:t><w:tab/><w:t>Test and Test today</w:t></w:r></w:p>');
		$text = $this->module->renderPlan('files_office_docx_replace', $plan);
		self::assertStringContainsString('#1 (word/document.xml, text byte 8) Prefix **Test** and Test today', $text);
		self::assertStringContainsString('#2 (word/document.xml, text byte 17) Prefix Test and **Test** today', $text);
	}

	/** @param ?string $body optional Word body @return array<string,mixed> real DOCX preview through the Files module */
	private function docxPlan(?string $body = null): array {
		$body ??= '<w:p><w:r><w:t>Test</w:t></w:r><w:hyperlink><w:r><w:t>Test</w:t></w:r></w:hyperlink></w:p>';
		$this->tree->addFile('/alice/files/document.docx', OoxmlFixture::zip(OoxmlFixture::docxParts($body)));
		$gate = new EffectsGate($this);
		$wiring = new FilesContractWiring($this, $gate, $this->tree, new FakeShares($this));
		$gate->serve(fn (): array => [$wiring->module()]);
		$preview = $gate->call('files_office_docx_replace', ['path' => '/document.docx', 'find' => 'Test', 'replace' => 'New'])['body']->result->structuredContent;
		return json_decode(json_encode($preview, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
	}

	public function testNamesWithMarkdownStayLiteralInsteadOfBreakingTheBold(): void {
		$body = (string)FilesPlanRenderer::render('files_move', ['from' => 'a_b*c.md', 'to' => 'x/[clique](javascript:alert(1)).md']);

		$this->assertSame('Move **a\\_b\\*c.md** to **x/\\[clique\\]\\(javascript:alert(1)).md**.', trim($body));
	}

	public function testADiffCannotOpenAnotherLineOrLinkOfThePlan(): void {
		$body = (string)FilesPlanRenderer::render('files_edit', ['path' => 'a.md', 'diff' => "-old\n+**new**\n+[c](javascript:1)\n+\n+### Warnings"]);

		$this->assertStringContainsString('After: «\\*\\*new\\*\\* \\[c\\]\\(javascript:1) \\#\\#\\# Warnings»', $body);
		$this->assertStringNotContainsString("\n### ", $body);
	}
}
