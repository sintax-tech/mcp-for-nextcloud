<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Activity;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Mcp\Activity\{ActivityEventLink, ActivityReference, WriteActivity, WriteActivityProvider, WriteActivitySetting, WriteOutcomeReader};
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Activity\Integration\{ActivityCapabilities, ActivityFeedCache};
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Psr\Container\ContainerInterface;

/** Registers the lazy native surface probe and its access inspection port. */
final class ActivityRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerMiddleware(ActivityFeedCache::class, true);
		$context->registerService(ActivityAvailability::class, static fn (ContainerInterface $c): ActivityAvailability => $c->get(ActivityCapabilities::class));
		$context->registerService(WriteActivity::class, static fn (ContainerInterface $c): WriteActivity => new WriteActivity(
			$c->get(WriteActivitySetting::class), $c->get(WriteOutcomeReader::class), $c->get(IManager::class),
			$c->get(IAppManager::class), $c->get(ITimeFactory::class), $c->get(LoggerInterface::class), $c->get(ActivityReference::class),
		));
		$context->registerService(WriteActivityProvider::class, static fn (ContainerInterface $c): WriteActivityProvider => new WriteActivityProvider(
			$c->get(IFactory::class), $c->get(IURLGenerator::class), $c->get(ActivityEventLink::class),
		));
	}
	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> installation-only capability */
	public function probes(): array { return [ActivityCapabilities::class]; }
}
