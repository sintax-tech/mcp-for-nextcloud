<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News;

use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\News\Integration\NewsCapabilities;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Registers the lazy News native capability probe without resolving any News services at boot. */
final class NewsRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(NewsAvailability::class, static fn (ContainerInterface $c): NewsAvailability => $c->get(NewsCapabilities::class));
	}

	/** @return list<class-string<CapabilityProbe>> Lazy News native API probe. */
	public function probes(): array {
		return [NewsCapabilities::class];
	}
}
