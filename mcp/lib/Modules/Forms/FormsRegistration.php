<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms;

use OCA\Mcp\Access\Grants\FormsAvailability;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Registers the installation-wide probe of the native Forms structure API; tools and work classes are autowired. */
final class FormsRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(\OCA\Mcp\Mcp\Activity\FormsActivityLink::class,
			static fn (ContainerInterface $c): \OCA\Mcp\Mcp\Activity\FormsActivityLink => $c->get(\OCA\Mcp\Modules\Forms\Integration\NativeActivityLink::class));
		$context->registerService(FormsModule::class, static fn (ContainerInterface $c): FormsModule => new FormsModule($c, $c->get(IAppManager::class)));
		$context->registerService(FormsAvailability::class, static fn (ContainerInterface $c): FormsAvailability => $c->get(StructureCapabilities::class));
	}

	/** {@inheritDoc} */
	public function probes(): array {
		return [StructureCapabilities::class];
	}
}
