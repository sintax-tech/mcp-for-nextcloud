<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Applications;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Presentation\ApplicationMessages;

/** Preserves native start-page order and composes the complete list the Tables update needs. */
final class ApplicationItems {
	public const MAX = 50;
	private const BITS = ['read' => 1, 'create' => 2, 'update' => 4, 'delete' => 8, 'manage' => 16];
	private const KINDS = [0 => 'table', 1 => 'view'];

	/** @param array $context Native context. @param bool $mergeDuplicates Native duplicate relations may coexist only on reads. @return array<string,array> Nodes keyed by type and ID in start-page order. */
	public static function of(array $context, bool $mergeDuplicates = false): array {
		$positions = [];
		foreach ($context['pages'] as $page) {
			if ($page['page_type'] !== 'startpage') continue;
			foreach ($page['content'] as $content) {
				if ($content['node_rel_id'] !== null) $positions[$content['node_rel_id']] = $content['order'];
			}
			break;
		}
		$nodes = array_values($context['nodes']);
		usort($nodes, static fn (array $a, array $b): int => [
			$positions[$a['id']] ?? PHP_INT_MAX, $a['id'],
		] <=> [$positions[$b['id']] ?? PHP_INT_MAX, $b['id']]);
		$result = [];
		foreach ($nodes as $node) {
			$kind = self::KINDS[$node['node_type']] ?? throw new ToolFailure(ApplicationMessages::refused());
			$id = $node['node_id'];
			$key = $kind . ':' . $id;
			if (isset($result[$key])) {
				if (!$mergeDuplicates) throw new ToolFailure(ApplicationMessages::refused());
				$result[$key]['permissions'] |= $node['permissions'];
				continue;
			}
			$result[$key] = ['type' => $kind, 'id' => $id, 'permissions' => $node['permissions']];
		}
		return $result;
	}

	/**
	 * @param array<string,array> $before Current ordered items.
	 * @param list<array> $changes User-requested actions in order.
	 * @return array<string,array> Proposed ordered items.
	 */
	public static function apply(array $before, array $changes): array {
		$final = $before;
		$seen = [];
		foreach ($changes as $change) {
			$key = $change['type'] . ':' . $change['id'];
			if (isset($seen[$key])) throw new ToolFailure(ApplicationMessages::duplicate());
			$seen[$key] = true;
			$action = $change['action'] ?? 'add';
			if (($action === 'add') === isset($before[$key])) throw new ToolFailure(ApplicationMessages::itemAction());
			if ($action === 'remove') {
				if (isset($change['permissions'])) throw new ToolFailure(ApplicationMessages::itemAction());
				unset($final[$key]);
				continue;
			}
			if ($action === 'set_permissions' && !isset($change['permissions'])) throw new ToolFailure(ApplicationMessages::itemAction());
			$mask = 1;
			foreach ($change['permissions'] ?? [] as $permission) $mask |= self::BITS[$permission];
			$final[$key] = ['type' => $change['type'], 'id' => $change['id'], 'permissions' => $mask];
		}
		if (count($final) > self::MAX) throw new ToolFailure(ApplicationMessages::budget());
		return $final;
	}

	/** @param int $mask Native bitmask. @return list<string> Exact native item permissions, with read implied by input. */
	public static function names(int $mask): array {
		return array_keys(array_filter(self::BITS, static fn (int $bit): bool => ($bit & $mask) !== 0));
	}

	/** @param array $item Public item source. @return array The item and its permission names. */
	public static function present(array $item): array {
		return ['type' => $item['type'], 'id' => $item['id'], 'permissions' => self::names($item['permissions'])];
	}

	/** @param array<string,array> $nodes Reviewed ordered items. @return list<array> Native inputs in this order. */
	public static function native(array $nodes): array {
		return array_values(array_map(static fn (array $item): array => [
			'id' => $item['id'], 'type' => array_search($item['type'], self::KINDS, true), 'permissions' => $item['permissions'],
		], $nodes));
	}
}
