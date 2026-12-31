<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms;

use OCA\Mcp\Mcp\Tools\CatalogModule;
use OCA\Mcp\Modules\Forms\Presentation\FormsGuideNotes;
use OCA\Mcp\Modules\Forms\Presentation\FormsPlanRenderer;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;

/** Publishes the Forms catalog, its original scope notes and complete plan presentation. */
final class FormsModule extends CatalogModule {
	/**
	 * @param ContainerInterface $container Lazy tool resolver.
	 * @param IAppManager|null $apps Runtime Forms version for projected discovery.
	 */
	public function __construct(ContainerInterface $container, private ?IAppManager $apps = null) {
		parent::__construct($container);
	}

	/** {@inheritDoc} */
	public function definitions(): array {
		$definitions = parent::definitions();
		if (!isset($this->apps) || $this->supportsSearch()) {
			return $definitions;
		}
		foreach ($definitions as &$definition) {
			if ($definition['name'] === 'forms_list_submissions') {
				unset($definition['inputSchema']['properties']['query']);
				break;
			}
		}
		return $definitions;
	}

	/** @return bool Whether the installed profile can advertise the native search argument. */
	private function supportsSearch(): bool {
		try {
			return FormsVersionProfiles::supportsSubmissionSearch((string)$this->apps?->getAppVersion('forms'));
		} catch (\Throwable) {
			return false;
		}
	}

	/** {@inheritDoc} */
	public static function catalog(): array {
		return FormsToolCatalog::TOOLS;
	}

	/** {@inheritDoc} */
	protected static function activityTargets(): array {
		return FormsToolCatalog::ACTIVITY_TARGETS;
	}

	/** @return class-string<FormsRegistration> the capability probe of the structure tools */
	public static function registration(): ?string {
		return FormsRegistration::class;
	}

	/** {@inheritDoc} */
	public function guideNotes(): array {
		return FormsGuideNotes::notes();
	}

	/** {@inheritDoc} */
	public function renderPlan(string $tool, array $plan): ?string {
		return (new FormsPlanRenderer())->render($tool, $plan);
	}
}
