<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\BatchReceipt;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Mcp\Tools\{CatalogModule, ExplainsUnsupportedArguments, RendersReceiptFields};
use OCA\Mcp\Modules\Tables\Creation\CreateRowsPlan;
use OCA\Mcp\Modules\Tables\Deletion\{RowDeletionPlan, ViewDeletionPlan};
use OCA\Mcp\Modules\Tables\Importing\ImportPlan;
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationPlanRenderer, ApplicationSchema, DeletionPlanRenderer, ImportPlanRenderer};
use OCA\Mcp\Modules\Tables\Presentation\RowBatchPlanRenderer;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages, SchemaPlanRenderer, SchemaToolSchema};
use OCA\Mcp\Modules\Tables\Presentation\TablesGuideNotes;
use OCA\Mcp\Modules\Tables\Presentation\RowWritePlanRenderer;
use OCA\Mcp\Modules\Tables\Creation\CreateRowHandler;
use OCA\Mcp\Modules\Tables\Editing\UpdateRowHandler;
use Psr\Container\ContainerInterface;

/** Delegates the Tables catalog, guide notes and row plan rendering. */
final class TablesModule extends CatalogModule implements RendersReceiptFields, ExplainsUnsupportedArguments {
	/** Grant module of the tools. */
	public const MODULE = 'tables';

	/** @var list<array<string, mixed>>|null definitions of this installation, read once per request */
	private ?array $supported = null;

	/**
	 * @param ContainerInterface $container lazy tool resolver
	 * @param TablesWriteCapabilities|null $capabilities what the installed Tables supports; without it the whole contract is published
	 */
	public function __construct(ContainerInterface $container, private ?TablesWriteCapabilities $capabilities = null) {
		parent::__construct($container);
	}

	/** {@inheritDoc} The column tools publish only the fields the installed Tables accepts. */
	public function definitions(): array {
		return $this->supported ??= $this->supportedDefinitions();
	}

	/** @return list<array<string, mixed>> the catalog without the fields the installation refuses */
	private function supportedDefinitions(): array {
		[$relation, $technicalName] = $this->columnFields();
		return array_map(static fn (array $tool): array => SchemaToolSchema::supported($tool, $relation, $technicalName), parent::definitions());
	}

	/** @return array{0:bool, 1:bool} whether this installation has relation columns, and technical names */
	private function columnFields(): array {
		if (!isset($this->capabilities)) return [true, true];
		try {
			return [$this->capabilities->supports(TablesWriteCapabilities::RELATION), $this->capabilities->profile() !== '1.0.10'];
		} catch (\Throwable) {
			return [false, false];
		}
	}

	/** {@inheritDoc} */
	public function unsupportedArgument(string $name, #[\SensitiveParameter] array $arguments): ?string {
		if (!in_array($name, ['tables_create_column', 'tables_update_column'], true)) return null;
		$fields = $name === 'tables_create_column' ? $arguments : (array)($arguments['patch'] ?? []);
		$relation = isset($fields['relation']) || isset($fields['relation_label_column_id']) || ($fields['type'] ?? null) === 'relation';
		if (!$relation && !isset($fields['technical_name'])) return null;
		[$relations, $technicalNames] = $this->columnFields();
		if ($relation && !$relations) return RelationMessages::unsupported();
		return isset($fields['technical_name']) && !$technicalNames ? SchemaMessages::incompatible() : null;
	}

	/** {@inheritDoc} */
	public static function catalog(): array {
		return TablesToolCatalog::TOOLS;
	}

	/** {@inheritDoc} */
	protected static function activityTargets(): array {
		return TablesToolCatalog::ACTIVITY_TARGETS;
	}

	/** @return class-string<\OCA\Mcp\Mcp\Tools\ModuleRegistration> Native capabilities. */
	public static function registration(): ?string { return TablesRegistration::class; }

	/** {@inheritDoc} */
	public function guideNotes(): array {
		return TablesGuideNotes::notes();
	}

	/** {@inheritDoc} */
	public function renderPlan(string $tool, array $plan): ?string {
		if (in_array($tool, ApplicationSchema::WRITES, true)) return ApplicationPlanRenderer::render($plan);
		if (SchemaPlanRenderer::supports($tool)) return SchemaPlanRenderer::render($plan);
		if ($tool === CreateRowsPlan::TOOL) return (new RowBatchPlanRenderer())->render($plan);
		if ($tool === ImportPlan::TOOL) return (new ImportPlanRenderer())->render($plan);
		if (in_array($tool, [RowDeletionPlan::TOOL, ViewDeletionPlan::TOOL], true)) return (new DeletionPlanRenderer())->render($plan);
		return in_array($tool, [CreateRowHandler::TOOL, UpdateRowHandler::TOOL], true) ? (new RowWritePlanRenderer())->render($plan) : null;
	}

	/** {@inheritDoc} Only a list of rows or an import shows its notes; the receipt of a single row stays as it is. */
	public function renderReceiptFields(array $receipt): array {
		if (!isset($receipt[BatchReceipt::KEY])) {
			return [];
		}
		return array_map(static fn (string $note): array => ['label' => Translator::t('Note'), 'text' => PlanText::inline($note, 400)],
			array_values(array_filter((array)($receipt['notes'] ?? []), 'is_string')));
	}
}
