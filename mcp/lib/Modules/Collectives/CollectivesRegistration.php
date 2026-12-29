<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives;

use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities;
use OCA\Mcp\Modules\Collectives\Integration\CollectivesMarkdownPolicy;
use OCA\Mcp\Modules\Collectives\Integration\FoundingCapabilities;
use OCA\Mcp\Modules\Collectives\Integration\TeamsCapabilities;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * The DI of the Collectives module. Its tools and work classes are built by the container from their constructors;
 * native Collectives services are only resolved by the gateway, after admission. The module answers the
 * `collectives.native` capability through its probe, `collectives.founding` through the probe of creating a
 * collective ({@see FoundingCapabilities}), `collectives.teams` through the probe of its members ({@see TeamsCapabilities}),
 * and binds its page writes to {@see CollectivesMarkdownPolicy}
 * (decision C4 of #22, contract §4): only `.md` UTF-8 pages the page service resolved, in place of the Files
 * allowlist of #15, which `files_*` tools keep for the same folder.
 */
final class CollectivesRegistration implements ModuleRegistration {
	/**
	 * {@inheritDoc}
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(CollectivesMarkdownPolicy::class, static fn (): CollectivesMarkdownPolicy => new CollectivesMarkdownPolicy());
		$context->registerService(BatchClock::class, static fn (): BatchClock => new BatchClock());
	}

	/**
	 * @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> the probes of the native Collectives shape, of
	 *     creating a collective through Teams and of managing its members
	 */
	public function probes(): array {
		return [CollectivesCapabilities::class, FoundingCapabilities::class, TeamsCapabilities::class];
	}
}
