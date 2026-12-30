<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail;

use OCA\Mcp\Mcp\Tools\{CatalogModule, ExplainsUnsupportedArguments, RendersReceiptFields};
use OCA\Mcp\Modules\Mail\Integration\MailProfileAvailability;
use Psr\Container\ContainerInterface;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchPlanRenderer, MailGuideNotes, MailPlanRenderer};

/** Mail discovery and lazy tool dispatch; plans and effects belong to their dedicated work classes. */
final class MailModule extends CatalogModule implements ExplainsUnsupportedArguments, RendersReceiptFields {
	/** Grant module of the tools. */
	public const MODULE = 'mail';

	private ?MailProfileAvailability $availability = null;

	/** @param ContainerInterface $container Tool resolution. @param MailProfileAvailability|null $availability Installed Mail policy. */
	public function __construct(ContainerInterface $container, ?MailProfileAvailability $availability = null) {
		parent::__construct($container);
		$this->availability = $availability;
	}

	/** {@inheritDoc} */
	public function definitions(): array {
		$definitions = parent::definitions();
		return $this->availability?->filter($definitions) ?? $definitions;
	}

	/** {@inheritDoc} */
	public function unsupportedArgument(string $name, #[\SensitiveParameter] array $arguments): ?string {
		return $this->availability?->unsupportedArgument($name, $arguments);
	}

	/** {@inheritDoc} */
	public static function catalog(): array { return MailToolCatalog::TOOLS; }

	/** {@inheritDoc} */
	protected static function activityTargets(): array {
		return MailToolCatalog::ACTIVITY_TARGETS;
	}

	/** {@inheritDoc} */
	public static function registration(): ?string { return MailRegistration::class; }

	/** {@inheritDoc} */
	public function guideNotes(): array { return MailGuideNotes::notes(); }

	/** {@inheritDoc} */
	public function renderPlan(string $tool, array $plan): ?string { return (new MailPlanRenderer())->render($tool, $plan); }

	/** {@inheritDoc} Only a list of messages adds rows; the other receipts stay as they are. */
	public function renderReceiptFields(array $receipt): array { return MailFlagBatchPlanRenderer::receipt($receipt); }
}
