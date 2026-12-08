<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notes;

use OCA\Mcp\Access\ResourceScope\NativeNotes;
use OCA\Mcp\Access\ResourceScope\NotesObjectScope;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Mcp\Resources\NoteResource;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Notes\Checking\NoteScope;
use OCA\Mcp\Modules\Notes\Integration\NotesNotificationObjects;
use OCA\Mcp\Modules\Notes\Integration\NotesScopeResources;
use OCA\Mcp\Modules\Notes\Locating\NotesFolderResolver;
use OCA\Mcp\Modules\Notes\Locating\NotesRepository;
use OCA\Mcp\Modules\Notes\Locating\ScopedNotesRepository;
use OCA\Mcp\Modules\Notes\Reading\NoteResourceReader;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use Psr\Container\ContainerInterface;

/**
 * Every Notes tool and resource shares the scoped repository. Admin folder enumeration and notification admission
 * implement Access ports; neither reuses the Files resource scope (D4). The module has no capability probe.
 */
final class NotesRegistration implements ModuleRegistration {
	/**
	 * {@inheritDoc}
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(NotesRepository::class, static fn (ContainerInterface $c): NotesRepository => new ScopedNotesRepository(
			new NotesRepository($c->get(IRootFolder::class), $c->get(IConfig::class), $c->get(VisibilityGuard::class), $c->get(NotesFolderResolver::class)),
			$c->get(NoteScope::class),
		));
		$context->registerService(NoteResource::class, static fn (ContainerInterface $c): NoteResource => new NoteResourceReader(
			$c->get(NotesRepository::class), $c->get(VisibilityGuard::class),
		));
		$context->registerService(NativeNotes::class, static fn (ContainerInterface $c): NativeNotes => $c->get(NotesScopeResources::class));
		$context->registerService(NotesObjectScope::class, static fn (ContainerInterface $c): NotesObjectScope => $c->get(NotesNotificationObjects::class));
	}

	/**
	 * @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> none: every Notes tool exists wherever the app does
	 */
	public function probes(): array {
		return [];
	}
}
