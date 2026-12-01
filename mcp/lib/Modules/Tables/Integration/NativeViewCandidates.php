<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Checking\ViewCandidates;

/** The three native view sources without ViewService enhancement, row counts or tutorial writes. */
final class NativeViewCandidates implements ViewCandidates {
	/** @param TablesServices $services Native ACLs and contexts. @param TableMetadataServices $native Raw metadata. @param bool $includeCreateOnly Admin parent enumeration only; never enable for tool discovery. */
	public function __construct(private TablesServices $services, private TableMetadataServices $native, private bool $includeCreateOnly = false) {}
	/** {@inheritDoc} */
	public function views(string $uid, array $tables): array {
		$mapper = TablesCalls::run(fn (): object => $this->native->get('view', $uid));
		$permissions = $this->services->permissionsService($uid);
		$candidates = [];
		foreach ($tables as $entry) {
			if (!$entry['manages']) continue;
			foreach (TablesCalls::run(fn (): array => $mapper->findAll($entry['table']->getId())) as $view) $candidates[] = [$view, 'table'];
		}
		foreach (TablesCalls::run(fn (): array => $this->native->get('shares', $uid)->findViewsSharedWithMe($uid)) as $view) $candidates[] = [$view, 'shared'];
		$contexts = TablesCalls::run(fn (): array => $this->services->contextService($uid)->findAll($uid));
		$type = $this->services->viewNodeType($uid);
		foreach ($contexts as $context) {
			foreach ((array)$context->getNodes() as $node) {
				if (!is_array($node) || ($node['node_type'] ?? null) !== $type || !is_int($node['node_id'] ?? null) || $node['node_id'] < 1) continue;
				try { $candidates[] = [$mapper->find($node['node_id']), 'context']; }
				catch (\Throwable $e) { if (!TablesCalls::isNotFound($e)) TablesCalls::run(static fn (): never => throw $e); }
			}
		}
		$found = [];
		foreach ($candidates as [$view, $via]) {
			$id = $view->getId();
			if (!is_int($id) || $id < 1) throw new \UnexpectedValueException('Invalid native Tables view identity');
			if (!TablesCalls::run(fn (): bool => $permissions->canAccessView($view, $uid)
				|| ($this->includeCreateOnly && $permissions->canCreateRows($view, 'view', $uid)))) continue;
			$found[$id] ??= ['view' => $view, 'via' => []];
			if (!in_array($via, $found[$id]['via'], true)) $found[$id]['via'][] = $via;
		}
		uasort($found, static fn (array $a, array $b): int => [$a['view']->getTableId(), $a['view']->getId()] <=> [$b['view']->getTableId(), $b['view']->getId()]);
		return array_values($found);
	}
}
