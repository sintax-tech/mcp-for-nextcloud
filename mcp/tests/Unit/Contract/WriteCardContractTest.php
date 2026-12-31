<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanChanged, PlanRenderer, PlanText, WriteCardResult};
use OCA\Mcp\Mcp\Tools\{PreviewsWrites, RendersPlans, RendersReceiptFields, ToolModule, ToolRegistry};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
use OCA\Mcp\Tests\Unit\Support\HiddenText;
use OCA\Mcp\Tests\Unit\{InMemoryConfig, OAuth\Storage\InMemoryOAuthStore};
use OCP\App\IAppManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Exercise the real plan presenters and registry with inputs and receipts from the existing effect oracles. */
final class WriteCardContractTest extends TestCase {
	/** @return iterable<string, array{string, string, string, string, string, int}> fixture, module, target, affected, receipt and diff count */
	public static function writes(): iterable {
		yield 'create text' => ['files.create-text', 'Files', '/Documentos/novo.txt', '', '/Documentos/novo.txt', 0];
		yield 'edit text' => ['files.edit-backup', 'Files', '/Documentos/ata.md', '', '/Documentos/ata.md', 1];
		yield 'replace text' => ['files.replace-backup', 'Files', '/Documentos/ata.md', '', '/Documentos/ata.md', 1];
		yield 'move file' => ['files.move', 'Files', '/Arquivo/ata.md', '', '/Arquivo/ata.md', 0];
		yield 'delete file' => ['files.delete-file', 'Files', '/Documentos/rascunho.txt', '', 'recoverability have not been confirmed', 0];
		yield 'DOCX' => ['files.docx-replace', 'Files', '/document.docx', '', '/document.docx', 1];
		yield 'XLSX' => ['files.office-xlsx-set-cells', 'Files', '/Planilhas/orcamento.xlsx', '', '/Planilhas/orcamento.xlsx', 2];
		yield 'PPTX' => ['files.pptx-replace', 'Files', '/document.pptx', '', '/document.pptx', 1];
		yield 'create event' => ['calendar.create-event', 'Calendar', 'Reunião de equipe', 'No invitations', 'Reunião de equipe', 0];
		yield 'edit event' => ['calendar.update-event', 'Calendar', 'Planejamento trimestral', 'No invitations', 'Planejamento trimestral', 0];
		yield 'create card' => ['deck.create-card-shared', 'Deck', 'Pauta da reunião', 'Paulo Exemplo', 'Pauta da reunião', 0];
		yield 'send draft' => ['mail.send-draft', 'Mail', 'Saved draft', 'bob@example.com', 'SMTP server', 0];
		yield 'edit contact' => ['contacts.edit-contact', 'Contacts', 'Maria Souza', '', 'Maria Souza Lima', 0];
		yield 'edit task' => ['tasks.edit-task', 'Tasks', 'Editar', '', 'Revisar contrato', 0];
	}

	/**
	 * @param string $fixture captured effect oracle
	 * @param string $module production presenter owner
	 * @param string $target name or path expected in the visible plan
	 * @param string $affected same affected person or invitation as the text, when present
	 * @param string $receiptValue expected native read-back field
	 * @param int $diffs number of visual differences
	 */
	#[DataProvider('writes')]
	public function testCardUsesTheSameVisiblePlanAndReceipt(string $fixture, string $module, string $target, string $affected, string $receiptValue, int $diffs): void {
		$input = json_decode(file_get_contents(__DIR__ . "/effects/$fixture.json"), true, flags: JSON_THROW_ON_ERROR);
		$steps = array_column($input['steps'], null, 'step');
		$tool = $input['tool'];
		$preview = $steps['preview']['response']['body']['result'];
		$confirmed = $steps['confirmed']['response']['body']['result'];
		// The oracle replaces volatile numeric timestamps with unquoted placeholders for comparison.
		$confirmed['content'][0]['text'] = preg_replace('/(?<=: )<[\w-]+#\d+>(?=[,\n])/', '0', $confirmed['content'][0]['text']);
		$plan = $preview['structuredContent'];
		$renderer = (new ModuleBuilder($this))->build("OCA\\Mcp\\Modules\\$module\\{$module}Module");
		$registry = $this->registry($tool, $plan, $confirmed, $renderer);

		$without = $registry->call($tool, [], 'alice');
		self::assertSame(ToolResult::structured(PlanRenderer::render($renderer, $tool, $plan), $plan), $without);
		$with = $registry->call($tool, [], 'alice', true);
		$card = $with['structuredContent'][PlanCard::KEY];
		unset($with['structuredContent'][PlanCard::KEY]);
		self::assertSame($without, $with);
		self::assertSame('plan', $card['mode']);
		self::assertStringContainsString($target, self::rows($card, 'target'));
		self::assertStringContainsString($target, $with['content'][0]['text']);
		if ($affected !== '') {
			self::assertStringContainsString($affected, self::rows($card, 'affected'));
			self::assertStringContainsString($affected, $with['content'][0]['text']);
		}
		self::assertCount($diffs, array_filter($card['rows'], static fn (array $row): bool => $row['kind'] === 'diff'));
		foreach ($card['rows'] as $row) {
			foreach (array_intersect_key($row, ['text' => true, 'before' => true, 'after' => true]) as $text) {
				self::assertStringContainsString($text, $with['content'][0]['text']);
			}
		}

		self::assertSame($confirmed, $registry->call($tool, ['confirm' => true], 'alice'));
		$receipt = $registry->call($tool, ['confirm' => true], 'alice', true);
		self::assertSame($confirmed['content'], $receipt['content']);
		$fields = $receipt['structuredContent'];
		$receiptCard = $fields[PlanCard::KEY];
		unset($fields[PlanCard::KEY]);
		$original = $confirmed['structuredContent'] ?? (array)json_decode($confirmed['content'][0]['text'], flags: JSON_THROW_ON_ERROR);
		self::assertSame(WriteCardResult::encode($original), WriteCardResult::encode($fields));
		self::assertSame('receipt', $receiptCard['mode']);
		self::assertStringContainsString($receiptValue, self::rows($receiptCard));
		foreach (['removed_destination_unconfirmed', 'NEEDS-ACTION', 'not_confirmed', 'Outcome', 'Draft id', 'Board id', 'Stack id', 'Status'] as $technical) {
			self::assertStringNotContainsString($technical, WriteCardResult::encode($receiptCard));
		}
		if ($fixture === 'tasks.edit-task') {
			self::assertContains(['kind' => 'field', 'label' => 'Priority', 'text' => 'high priority'], $receiptCard['rows']);
		}
	}

	/** The projection marks hidden controls while preserving the characters used to display legitimate names. */
	public function testPlanAndCardKeepTextShapingWhenMakingHiddenCharactersVisible(): void {
		$tool = 'files_create';
		$name = "می\u{200C}خواهم 👨\u{200D}👩\u{200D}👧 soft\u{00AD}hyphen";
		$plan = ['title' => "Create\u{200B} $name", 'path' => "/Visible/$name\u{E0041}\u{E0042}.txt\u{202E}"];
		$renderer = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$without = PlanRenderer::result($renderer, $tool, $plan, false, false);
		$with = PlanRenderer::result($renderer, $tool, $plan, true, false);
		$card = $with['structuredContent'][PlanCard::KEY];
		unset($with['structuredContent'][PlanCard::KEY]);
		self::assertSame($without, $with);
		self::assertSame($plan, $with['structuredContent']);
		self::assertStringContainsString($name, $with['content'][0]['text']);
		self::assertStringNotContainsString("\u{E0041}", $with['content'][0]['text']);
		self::assertSame("**Create� $name**", $card['title']);
		self::assertStringContainsString("/Visible/{$name}�.txt�", self::rows($card, 'target'));
		self::assertDoesNotMatchRegularExpression('/[\x{E0041}\x{E0042}\x{200B}\x{202E}]/u', WriteCardResult::encode($card));
	}

	public function testFilePathIsExactInThePlanAndReceiptAndEscapedOnTheWire(): void {
		$tool = 'files_create';
		$path = '/Visible/Shared  report' . HiddenText::controls() . '.txt';
		$plan = ['path' => $path];
		$renderer = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$registry = $this->registry($tool, $plan, ToolResult::json($plan), $renderer);

		$preview = $registry->call($tool, [], 'alice', true);
		$wire = ToolResult::encode($preview, pretty: false);
		$decoded = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
		$text = $decoded['content'][0]['text'];
		self::assertStringContainsString('report\\\\u200b\\\\udb40\\\\udc41\\\\u202e\\\\u2028', $text);
		self::assertStringNotContainsString("\u{E0041}", $text);
		self::assertSame(1, preg_match('/\*\*("[^"]+")\*\*/', $text, $quoted));
		self::assertSame($path, json_decode(stripcslashes($quoted[1]), true, flags: JSON_THROW_ON_ERROR));
		self::assertSame($path, $decoded['structuredContent']['path']);
		self::assertStringContainsString('/Visible/Shared  report�.txt', self::rows($decoded['structuredContent'][PlanCard::KEY], 'target'));
		self::assertStringContainsString('report\u200b\udb40\udc41\u202e\u2028', $wire);
		self::assertStringNotContainsString("\u{E0041}", $wire);

		$receipt = $registry->call($tool, ['confirm' => true], 'alice', true);
		$text = $receipt['content'][0]['text'];
		self::assertSame($path, json_decode($text, true, flags: JSON_THROW_ON_ERROR)['path']);
		self::assertStringContainsString('report\u200b\udb40\udc41\u202e\u2028', $text);
		self::assertStringContainsString('report�.txt', self::rows($receipt['structuredContent'][PlanCard::KEY], 'target'));
	}

	public function testTalkFileInstructionAndPlanBothEscapeHiddenTags(): void {
		$path = '/Shared/report' . HiddenText::controls() . '.txt';
		$file = new \OCA\Mcp\Modules\Talk\Locating\FileTarget(20, 'Report.txt', $path);
		$tool = \OCA\Mcp\Modules\Talk\Presentation\FileJoinAnswers::TOOL;
		$plan = \OCA\Mcp\Modules\Talk\Presentation\FileJoinAnswers::plan($file);
		$module = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Talk\TalkModule::class);
		$result = PlanRenderer::result($module, $tool, $plan, true, false);
		$decoded = json_decode(ToolResult::encode($result), true, flags: JSON_THROW_ON_ERROR);
		$text = $decoded['content'][0]['text'];

		self::assertSame(2, substr_count($text, 'report\\\\u200b\\\\udb40\\\\udc41'));
		self::assertStringContainsString('only repeat the same call with confirm: true', $text);
		self::assertDoesNotMatchRegularExpression('/[\p{Cf}\p{Zl}\p{Zp}]/u', $text);
		self::assertSame($path, $decoded['structuredContent']['draft']['file']['path']);
	}

	/** Only a cut target or list item takes the reply off the card; a cut detail leaves the approved target complete. */
	public function testOnlyACutTargetOrListItemIsAnsweredInTheChat(): void {
		$files = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$collectives = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Collectives\CollectivesModule::class);
		$levels = [];
		for ($i = 1; $i <= 9; $i++) {
			$levels[] = end($levels) . '/' . str_pad('level-' . $i, 30, 'x');
		}
		$long = '/' . str_repeat('folder/', 200) . 'a.png';
		$page = ['page' => ['title' => 'Guide'], 'creates_attachment_folder' => false, 'warnings' => []];
		$list = static fn (string $path): array => $page + ['count' => 1, 'total_size' => 1,
			'items' => [['index' => 0, 'name' => 'a.png', 'source_path' => $path, 'size' => 1]]];
		foreach ([
			[$files, 'files_mkdir', ['path' => end($levels), 'created' => $levels, 'createdIn' => '/'], true, false],
			[$collectives, 'collectives_attach_file', $page + ['name' => 'a.png', 'size' => 1, 'source_path' => $long], true, false],
			[$collectives, 'collectives_attach_files', $list($long), true, true],
			[$collectives, 'collectives_attach_files', $list('/a.png'), false, false],
			[$files, 'files_mkdir', ['path' => $long, 'created' => [$long], 'createdIn' => '/'], true, true],
			[$files, 'files_move_batch', ['order' => [['from' => $long, 'to' => '/b.png']]], true, true],
			[$files, 'files_move_batch', ['order' => [['from' => '/a.png', 'to' => '/b.png']], 'mkdirs' => [['path' => $long, 'willCreate' => true]]], true, false],
			[$files, 'files_undo_batch', ['undo' => [['from' => $long, 'to' => '/b.png']]], true, true],
		] as [$module, $tool, $plan, $truncated, $chat]) {
			$card = PlanRenderer::result($module, $tool, $plan, true, false)['structuredContent'][PlanCard::KEY];
			self::assertSame([$truncated, $chat], [$card['truncated'], $card['replyInChat'] ?? false], $tool);
			self::assertStringNotContainsString("\u{FFFD}", json_encode($card, JSON_UNESCAPED_UNICODE), 'the mark of an item is never shown');
			foreach ($card['rows'] as $row) {
				self::assertSame([], array_diff(array_keys($row), ['kind', 'text']));
			}
			self::assertStringNotContainsString(PlanText::ITEM, PlanRenderer::result($module, $tool, $plan, true, false)['content'][0]['text']);
		}
	}

	/** A run of hidden controls stops before any character that should survive in the card. */
	public function testPlanCardPreservesOnlyTheInitialBomAndKeepsJoinersBetweenMarks(): void {
		$card = PlanCard::make('plan', "\u{FEFF}Title\u{FEFF}", [
			['kind' => 'diff', 'before' => "\u{FEFF}\u{FEFF}Text", 'after' => "\u{200B}\u{200C}\u{202E}\u{200D}\u{00AD}Text"],
		]);
		self::assertSame("\u{FEFF}Title�", $card['title']);
		self::assertSame("\u{FEFF}�Text", $card['rows'][0]['before']);
		self::assertSame("�\u{200C}�\u{200D}\u{00AD}Text", $card['rows'][0]['after']);
	}

	/** Inputs outside the rendered plan, workflow tokens and unreadable receipt data stay off the card. */
	public function testCardDoesNotDisplayHiddenFieldsOrBypassRefusals(): void {
		$plan = ['path' => '/Visible/Plan.txt', 'size' => 4, 'snapshot' => ['path' => '/Excluded/Secret.txt'],
			'plan_state' => 'opaque-secret', 'message' => 'hidden model-only instruction',
			'sharedCalendars' => [['name' => 'Shared with me', 'owner' => 'Example owner', 'path' => '/private-calendar-id/']]];
		$tool = 'files_create';
		$renderer = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$registry = $this->registry($tool, $plan, ToolResult::json(['path' => '/Visible/Plan.txt', 'password' => 'text-once']), $renderer);

		foreach ([[], ['confirm' => true, 'change' => true], ['confirm' => true]] as $args) {
			$result = $registry->call($tool, $args, 'alice', true);
			$mode = ($args['confirm'] ?? false) && !($args['change'] ?? false) ? 'receipt' : 'plan';
			$card = $result['structuredContent'][PlanCard::KEY];
			self::assertSame($mode, $card['mode']);
			self::assertStringContainsString('/Visible/Plan.txt', self::rows($card, 'target'));
			foreach (['/Excluded/', 'opaque-secret', 'model-only', '/private-calendar-id/', 'text-once'] as $hidden) {
				self::assertStringNotContainsString($hidden, json_encode($card, JSON_UNESCAPED_SLASHES));
			}
			if ($mode === 'plan') {
				self::assertStringContainsString('Example owner', self::rows($card, 'affected'));
			}
		}
		$denied = $registry->call($tool, ['deny' => true], 'alice', true);
		self::assertSame(ToolResult::error('This item is no longer available.'), $denied);
		$pending = $this->registry($tool, $plan, ToolResult::json(['requiresSharedConfirmation' => true, 'path' => '/Visible/Plan.txt']), $renderer);
		self::assertArrayNotHasKey('structuredContent', $pending->call($tool, ['confirm' => true], 'alice', true));
	}

	/** Negotiated compaction shortens only the card, even when the original has a large structured field. */
	public function testOversizedDataKeepsEveryFieldAndShrinksOnlyCardRows(): void {
		$tool = 'files_create';
		$renderer = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$plan = ['path' => '/Visible/Plan.txt', 'size' => 4, 'plan_state' => 'approval', 'etag' => 'version',
			'snapshot' => '', 'warnings' => array_fill(0, 101, ['message' => 'Review this warning'])];
		$baseline = $this->registry($tool, $plan, [], $renderer);
		$initial = $baseline->call($tool, [], 'alice');
		$fullCard = $baseline->call($tool, [], 'alice', true)['structuredContent'][PlanCard::KEY];
		$plan['snapshot'] = str_repeat('x', 135550 - strlen(WriteCardResult::encode($initial)));
		$registry = $this->registry($tool, $plan, [], $renderer);
		$without = $registry->call($tool, [], 'alice');
		self::assertSame($without, $registry->call($tool, [], 'alice', true));
		$with = $registry->call($tool, [], 'alice', true, true);
		$card = $with['structuredContent'][PlanCard::KEY];
		self::assertTrue($card['truncated']);
		self::assertNotEmpty($card['rows']);
		self::assertLessThan(80, count($card['rows']));
		self::assertSame($fullCard['rows'], array_merge($card['rows'], array_slice($fullCard['rows'], count($card['rows']))));
		self::assertSame(count($fullCard['rows']) + $fullCard['omittedRows'], count($card['rows']) + $card['omittedRows']);
		self::assertLessThanOrEqual(136000, strlen(WriteCardResult::encode($with)));
		unset($with['structuredContent'][PlanCard::KEY]);
		self::assertSame($without, $with);

		$plan['snapshot'] .= str_repeat('x', 440);
		$extreme = $this->registry($tool, $plan, [], $renderer);
		$plain = $extreme->call($tool, [], 'alice');
		self::assertLessThan(136000, strlen(WriteCardResult::encode($plain)));
		self::assertSame($plain, $extreme->call($tool, [], 'alice', true, true));
	}

	/** A card never replaces a plain-text or list receipt, and only augments existing structured objects. */
	public function testReceiptKeepsOriginalFallbackAndExistingStructuredFields(): void {
		$module = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		foreach ([
			ToolResult::structured('Operation completed', ['alreadyPresent' => ['x' => 1]]),
			ToolResult::json([['path' => '/example.txt']]),
			ToolResult::json(['id' => 123]),
			ToolResult::json(['path' => '/example.txt', 'payload' => str_repeat('x', 140000)]),
			ToolResult::json(['path' => '/example.txt', PlanCard::KEY => ['original' => true]]),
		] as $fallback) {
			self::assertSame($fallback, WriteCardResult::receipt($fallback, 'files_create', true, $module));
		}
		$receipt = ToolResult::json(['path' => '/example.txt']) + ['structuredContent' => ['original' => (object)[]]];
		$with = WriteCardResult::receipt($receipt, 'files_create', true, $module);
		self::assertArrayHasKey(PlanCard::KEY, $with['structuredContent']);
		unset($with['structuredContent'][PlanCard::KEY]);
		self::assertSame($receipt, $with);
	}

	/** @param array<string,mixed> $card card payload @param string|null $kind row category @return string visible strings */
	private static function rows(array $card, ?string $kind = null): string {
		return implode("\n", array_column(array_filter($card['rows'], static fn (array $row): bool => $kind === null || $row['kind'] === $kind), 'text'));
	}

	/**
	 * @param string $name tool name used by the real renderer
	 * @param array<string,mixed> $plan captured preview
	 * @param array<string,mixed> $receipt captured receipt
	 * @param ToolModule&RendersPlans $renderer production presenter via its module
	 * @return ToolRegistry real registry with a deterministic module sink
	 */
	private function registry(string $name, array $plan, array $receipt, ToolModule&RendersPlans $renderer): ToolRegistry {
		$module = new class($name, $plan, $receipt, $renderer) implements ToolModule, RendersPlans, PreviewsWrites, RendersReceiptFields {
			/** @param array<string,mixed> $plan preview @param array<string,mixed> $receipt read-back */
			public function __construct(private string $name, private array $plan, private array $receipt, private RendersPlans $renderer) {}

			public function definitions(): array {
				return [['name' => $this->name, 'module' => 'files', 'operation' => 'edit', 'description' => 'Test write',
					'inputSchema' => ['type' => 'object', 'properties' => ['deny' => ['type' => 'boolean'], 'change' => ['type' => 'boolean']], 'additionalProperties' => false]]];
			}

			public function preview(string $name, array $arguments, string $userId): array {
				if ($arguments['deny'] ?? false) {
					throw new ToolFailure('This item is no longer available.');
				}
				return $this->plan;
			}

			public function renderPlan(string $tool, array $plan): ?string {
				return $this->renderer->renderPlan($tool, $plan);
			}

			public function renderReceiptFields(array $receipt): array {
				return $this->renderer instanceof RendersReceiptFields ? $this->renderer->renderReceiptFields($receipt) : [];
			}

			public function call(string $name, array $arguments, string $userId): array {
				if ($arguments['change'] ?? false) {
					throw new PlanChanged($this->plan);
				}
				return $this->receipt;
			}
		};
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'files', 'edit', true);
		return new ToolRegistry([$module], $policy, $this->createMock(IAppManager::class), $this->createMock(IUserManager::class), $this->createMock(LoggerInterface::class));
	}
}
