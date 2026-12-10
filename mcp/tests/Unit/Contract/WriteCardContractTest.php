<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanChanged, PlanRenderer};
use OCA\Mcp\Mcp\Tools\{PreviewsWrites, RendersPlans, ToolModule, ToolRegistry};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Tests\Unit\Contract\Oracle\ModuleBuilder;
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
		self::assertSame('receipt', $receipt['structuredContent'][PlanCard::KEY]['mode']);
		self::assertStringContainsString($receiptValue, self::rows($receipt['structuredContent'][PlanCard::KEY]));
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

	/** Card rows and negotiated envelope are bounded while text-only callers receive the complete ordinary plan. */
	public function testOversizedDataKeepsTextAndConfirmationFields(): void {
		$tool = 'files_create';
		$renderer = (new ModuleBuilder($this))->build(\OCA\Mcp\Modules\Files\FilesModule::class);
		$plan = ['path' => '/Visible/Plan.txt', 'size' => 4, 'plan_state' => 'approval', 'etag' => 'version',
			'snapshot' => str_repeat("🌱\"\\", 40000), 'warnings' => array_fill(0, 101, ['message' => 'Review this warning'])];
		$registry = $this->registry($tool, $plan, ToolResult::json(['path' => '/Visible/Plan.txt']), $renderer);
		$with = $registry->call($tool, [], 'alice', true);
		$without = $registry->call($tool, [], 'alice');
		self::assertSame($without['content'], $with['content']);
		self::assertSame($without, $registry->call($tool, [], 'alice', true, false));
		self::assertSame($plan['snapshot'], $without['structuredContent']['snapshot']);
		self::assertArrayNotHasKey(PlanCard::KEY, $without['structuredContent']);
		self::assertArrayNotHasKey('snapshot', $with['structuredContent']);
		self::assertSame(1, $with['structuredContent']['omittedDetails']);
		foreach (['plan_state', 'etag', 'requiresConfirmation'] as $gate) {
			self::assertSame($without['structuredContent'][$gate], $with['structuredContent'][$gate]);
		}
		$card = $with['structuredContent'][PlanCard::KEY];
		self::assertTrue($card['truncated']);
		self::assertGreaterThan(0, $card['omittedRows']);
		self::assertLessThanOrEqual(80, count($card['rows']));
		self::assertLessThanOrEqual(136000, strlen(json_encode($with, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

		// A longer fallback keeps all the existing text, not a broken or newly refused plan.
		$extreme = $this->registry('files_delete', ['path' => '/' . str_repeat('é', 80000), 'etag' => 'still-confirmable'], [], $renderer);
		$plain = $extreme->call('files_delete', [], 'alice');
		self::assertSame($plain, $extreme->call('files_delete', [], 'alice', true));
		self::assertTrue($plain['structuredContent']['requiresConfirmation']);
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
		$module = new class($name, $plan, $receipt, $renderer) implements ToolModule, RendersPlans, PreviewsWrites {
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
