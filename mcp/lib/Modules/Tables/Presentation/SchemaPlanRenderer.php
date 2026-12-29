<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Full bounded JSON plan: nested filters never disappear in the generic renderer's depth limit. The target of a relation is also named before it. */
final class SchemaPlanRenderer {
	/**
	 * @param string $tool Published tool.
	 * @return bool Whether this renderer owns it.
	 */
	public static function supports(string $tool): bool {
		return in_array($tool, ['tables_create_table', 'tables_update_table', 'tables_create_column', 'tables_update_column', 'tables_create_view', 'tables_update_view', 'tables_share_node', 'tables_unshare_node', 'tables_update_share'], true);
	}
	/**
	 * @param array<string,mixed> $plan Authorized bounded plan.
	 * @return string Complete inert plan without the HMAC.
	 */
	public static function render(array $plan): string {
		unset($plan['plan_state']);
		$json = VisibleText::escapeJson(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
		$inert = preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"/s', static fn (array $match): string => PlanText::quoted(json_decode($match[0], true, 512, JSON_THROW_ON_ERROR)), $json);
		return implode("\n", [...self::relation($plan['relation'] ?? null), ...array_map(static fn (string $line): string => '> ' . $line, explode("\n", $inert))]);
	}

	/** @param array{target:array{type:string, id:int, title:string}, label:array{id:int, title:string}}|null $relation Names behind the IDs. @return list<string> Lines the card cannot approve once a name is cut or marked. */
	private static function relation(?array $relation): array {
		if ($relation === null) return [];
		['target' => $target, 'label' => $label] = $relation;
		return ['- ' . PlanText::item(RelationMessages::target($target['type'] === 'view', self::title($target['title']), $target['id'])),
			'- ' . PlanText::item(RelationMessages::label(self::title($label['title']), $label['id'])), ''];
	}

	/** @param string $title Title with its hidden characters already marked. @return string Inert title; the card also flags one that carries a mark. */
	private static function title(string $title): string {
		return str_contains($title, VisibleText::MARKER) ? PlanText::inexact(CellPlanText::value($title)) : CellPlanText::value($title);
	}
}
