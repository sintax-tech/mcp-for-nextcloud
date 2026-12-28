<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Activity;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Activity\Integration\ActivityCapabilities;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Registers the lazy native surface probe and its access inspection port. */
final class ActivityRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(ActivityAvailability::class, static fn (ContainerInterface $c): ActivityAvailability => $c->get(ActivityCapabilities::class));
	}
	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> installation-only capability */
	public function probes(): array { return [ActivityCapabilities::class]; }
}
