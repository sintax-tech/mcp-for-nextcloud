<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Access\ResourceScope\NativeTables;
use OCA\Mcp\Access\ResourceScope\Identity\DecimalIdentity;
use OCA\Mcp\Modules\Tables\Presentation\ScopeMessages;
use OCA\Mcp\Modules\Tables\Checking\ViewCandidates;
use OCA\Mcp\Modules\Tables\Reading\TablesDiscovery;
use OCA\Mcp\Modules\Tables\Presentation\TablesText;

/** Flat admin enumeration, including the parent of a native view-only share without reading its forbidden title. */
final class TablesScopeResources implements NativeTables {
	/** @param TablesDiscovery $tables Raw native discovery, never the MCP-scoped decorator. @param ViewCandidates $views Raw metadata under native ACLs, with no MCP scope. */
	public function __construct(private TablesDiscovery $tables, private ViewCandidates $views) {}
	/** {@inheritDoc} */
	public function candidates(string $uid, string $module, ?string $parent): array {
		$this->module($module);
		if ($parent !== null) throw new \InvalidArgumentException('Tables is a flat scope family');
		return ['items' => array_values($this->all($uid)), 'parent' => null];
	}
	/** {@inheritDoc} */
	public function named(string $uid, string $module, array $ids): array {
		$this->module($module);
		return array_intersect_key($this->all($uid), array_fill_keys($ids, true));
	}
	/** {@inheritDoc} */
	public function inaccessible(string $uid, string $module, array $ids): array {
		$found = $this->named($uid, $module, $ids);
		return array_values(array_filter($ids, static fn (string $id): bool => !isset($found[$id])));
	}
	/** @param string $uid Explicit target user. @return array<string,array{id:string,name:string,path:null,excluded:false}> Reachable metadata only. */
	private function all(string $uid): array {
		$tables = $this->tables->tables($uid);
		$found = [];
		foreach ($tables as $entry) {
			$table = $entry['table'];
			$id = $this->identity($table->getId());
			$found[$id] = $this->item($id, TablesText::clean($table->getTitle()));
		}
		foreach ($this->views->views($uid, $tables) as $entry) {
			$id = $this->identity($entry['view']->getTableId());
			// A view share exposes its parent ID, but never grants the right to read that parent's title.
			$found[$id] ??= $this->item($id, ScopeMessages::viewParent($id));
		}
		uasort($found, static fn (array $a, array $b): int => (new DecimalIdentity())->compare($a['id'], $b['id']));
		return $found;
	}
	/** @param mixed $id Native table ID. @return string Canonical identity. */
	private function identity(mixed $id): string {
		if (!is_int($id) || $id < 1) throw new \UnexpectedValueException('Invalid native Tables table identity');
		return (string)$id;
	}
	/** @param string $id Table ID. @param string $name Native readable title or generic view-parent label. @return array{id:string,name:string,path:null,excluded:false} Selection metadata. */
	private function item(string $id, string $name): array { return ['id' => $id, 'name' => $name, 'path' => null, 'excluded' => false]; }
	/** @param string $module Scope family. @return void */
	private function module(string $module): void { if ($module !== 'tables') throw new \InvalidArgumentException('Invalid Tables scope family'); }
}
