<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Mcp\Activity\TablesActivityLink;
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\{TablesLinks, TablesSessionGuard};

/** Resolves a Tables route only after a current scoped native read. */
final class NativeActivityLink implements TablesActivityLink {
	/**
	 * @param TablesServices $tables Actor-aware native reads.
	 * @param TableReferences $scope Current selected tables.
	 * @param TableQueryScope $queries Relation rules of views.
	 * @param TablesSessionGuard $session Current actor.
	 * @param TablesLinks $links Tables UI routes.
	 */
	public function __construct(private TablesServices $tables, private TableReferences $scope, private TableQueryScope $queries,
		private TablesSessionGuard $session, private TablesLinks $links) {}

	/** {@inheritDoc} */
	public function url(string $actor, string $kind, int $id): ?string {
		$this->session->assertCaller($actor);
		if ($kind === 'application') {
			if ($this->scope->restricted($actor) || $this->tables->version() !== ApplicationApi::VERSION || !ApplicationApi::pinned()) return null;
			$native = $this->tables->contextService($actor)->findById($id, $actor);
			return $native->getId() === $id ? $this->links->application($id) : null;
		}
		$this->scope->require($actor, $kind, $id);
		if ($kind === 'view') {
			$native = $this->tables->viewService($actor)->find($id, true, $actor);
			$this->queries->view($actor, $id);
			$this->queries->columns($actor, $native->getColumnIds());
			return $native->getId() === $id ? $this->links->view($id) : null;
		}
		$native = $this->tables->tableService($actor)->find($id, true, $actor);
		return $native->getId() === $id ? $this->links->table($id) : null;
	}
}
