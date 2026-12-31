<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Applications;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Checking\{TableReferences, TableScope};
use OCA\Mcp\Modules\Tables\Integration\ApplicationNative;
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationMessages, ApplicationSchema, TablesMessages, TablesText};
use OCA\Mcp\Platform\Text\VisibleText;

/** Reads a complete authorized snapshot, evaluates edits and binds the exact native intent to the reviewed plan. */
final class ApplicationPlan {
	/**
	 * @param ApplicationNative $native Native access, audience and snapshot.
	 * @param TableReferences $references Scope for table/view references.
	 * @param TableScope $scope Admission to create resources.
	 * @param PlanState $tokens Signed approval of the exact snapshot and intent.
	 */
	public function __construct(private ApplicationNative $native, private TableReferences $references,
		private TableScope $scope, private PlanState $tokens) {}

	/** @param array $args Validated write request. @param string $uid Caller. @param string $tool Write tool name. @return array Reviewed intent and its public plan. */
	public function prepare(array $args, string $uid, string $tool): array {
		$id = $args['application_id'] ?? null;
		$current = $id === null ? null : $this->application($id, $uid);
		if ($id === null) $this->scope->assertMayCreate($uid);
		$old = $current === null ? [] : ApplicationItems::of($current);
		if ($current !== null && $old === [] && $this->references->restricted($uid)) throw new ToolFailure(ApplicationMessages::refused());
		if (count($old) > ApplicationItems::MAX) throw new ToolFailure(ApplicationMessages::budget());
		foreach ($old as $node) $this->references->require($uid, $node['type'], $node['id']);

		$metadata = self::metadata($args, $current);
		if (isset($metadata['icon'])) $this->native->checkIcon($metadata['icon']);
		$requested = $args['items'] ?? $args['changes'] ?? null;
		$after = $requested === null ? $old : ApplicationItems::apply($old, $requested);
		if ($id !== null && $metadata === [] && $after === $old) throw new ToolFailure(ApplicationMessages::noChange());
		$expanded = [];
		foreach ($after as $key => $item) {
			$previous = $old[$key]['permissions'] ?? 0;
			if (($item['permissions'] & ~$previous) === 0) continue;
			$this->references->require($uid, $item['type'], $item['id']);
			if (!$this->native->managesItem($item, $uid)) {
				throw new ToolFailure(ApplicationMessages::refused());
			}
			$expanded[$key] = true;
		}
		$audience = $current === null ? [] : $this->native->audience($id, $uid);
		if (count($audience) > ApplicationItems::MAX) throw new ToolFailure(ApplicationMessages::budget());
		$owner = $current['owner'] ?? $uid;
		$title = $current['name'] ?? $metadata['name'];
		$audience = array_values(array_filter($audience, static fn (array $row): bool => $row['kind'] !== 'user' || $row['recipient'] !== $owner));
		$beforeSettings = $current === null ? [] : self::settings($current);
		$expected = array_replace(['name' => '', 'icon' => '', 'description' => ''], $beforeSettings, $metadata);
		$added = array_diff_key($after, $old);
		$removed = array_diff_key($old, $after);
		$changed = array_filter(array_intersect_key($after, $old),
			static fn (array $node, string $key): bool => $node !== $old[$key], ARRAY_FILTER_USE_BOTH);
		$items = [];
		$restricted = $this->references->restricted($uid);
		foreach ($added + $removed + $changed as $key => $item) {
			if (!isset($expanded[$key]) && !$this->native->readsItem($item, $uid)) {
				throw new ToolFailure(ApplicationMessages::refused());
			}
			$items[$key] = $this->native->itemMetadata($item, $uid, $restricted && isset($expanded[$key]));
			if ($items[$key] === null && !isset($removed[$key])) {
				throw new ToolFailure(ApplicationMessages::refused());
			}
		}
		$notes = $removed === [] ? [] : [ApplicationMessages::removal()];
		if ($items !== []) {
			$notes[] = ApplicationMessages::ownerAccess();
			$notes[] = ApplicationMessages::directAccess();
			if (array_filter($added + $changed, static fn (array $node): bool => in_array('manage', ApplicationItems::names($node['permissions']), true)) !== []) {
				$notes[] = ApplicationMessages::managePermission();
			}
		}
		$nodes = $tool === ApplicationSchema::UPDATE ? null : ApplicationItems::native($after);
		$public = [
			'action' => $tool, 'target' => ['title' => VisibleText::markControls($title, multiline: true)] + ($id === null ? [] : ['id' => $id]),
			'targetInexact' => $title !== VisibleText::markControls($title, multiline: true),
			'settings' => array_map(static fn (string $value): string => VisibleText::markControls($value, multiline: true), $metadata),
			'added' => self::displayItems($added, $items, $uid), 'removed' => self::displayItems($removed, $items, $uid),
			'updated' => self::displayItems($changed, $items, $uid, $old),
			'audience' => ['owner' => TablesText::display($owner), 'recipients' => array_map(self::recipient(...), $audience)],
			'shared' => $owner !== $uid || array_filter($audience, static fn (array $row): bool => $row['kind'] !== 'user' || $row['recipient'] !== $uid) !== [],
			'notes' => $notes, 'notice' => TablesMessages::UNTRUSTED_NOTICE,
			PlanState::ARGUMENT => $this->tokens->of($tool, $uid, [$current, $audience, $metadata, $nodes, $items]),
		];
		return ['id' => $id, 'owner' => $owner, 'existingPages' => $current['pages'] ?? null,
			'metadata' => $metadata, 'expected' => $expected, 'items' => $after, 'nativeItems' => $nodes, 'plan' => $public];
	}

	/** @param int $id Existing application. @param string $uid Caller. @return array Complete snapshot. */
	private function application(int $id, string $uid): array {
		$row = $this->native->read($id, $uid);
		if ($row['id'] !== $id || !$this->native->managesApplication($id, $uid)) {
			throw new ToolFailure(ApplicationMessages::refused());
		}
		return $row;
	}

	/** @param array $args Requested settings. @param array|null $current Existing native state. @return array Validated changed values. */
	private static function metadata(array $args, ?array $current): array {
		$metadata = array_map(trim(...), array_intersect_key($args, array_flip(['name', 'icon', 'description'])));
		if ($current === null) $metadata += ['icon' => 'apps', 'description' => ''];
		if (str_contains($args['description'] ?? '', "\r")) throw new ToolFailure(ApplicationMessages::descriptionLineEndings());
		foreach ($metadata as $field => $value) {
			$limit = match ($field) { 'name' => 200, 'icon' => 64, default => 2000 };
			if (mb_strlen($value) > $limit || VisibleText::markControls($value, multiline: true) !== $value
				|| ($field !== 'description' && $value === '')) {
				throw new ToolFailure($field === 'icon' ? ApplicationMessages::icon() : ApplicationMessages::refused());
			}
		}
		return $current === null ? $metadata : array_diff_assoc($metadata, self::settings($current));
	}

	/** @param array $context Native application. @return array The metadata used for exact comparison. */
	public static function settings(array $context): array {
		return ['name' => $context['name'], 'icon' => $context['iconName'], 'description' => $context['description'] ?? ''];
	}

	/**
	 * @param array<string,array> $items Changed nodes.
	 * @param array<string,array{title:string,owner:string}|null> $details Authorized native metadata or null for an orphan.
	 * @param string $uid Caller.
	 * @param array<string,array> $previous Optional previous permissions for the changed items.
	 * @return list<array> Inert titles, technical IDs and named permissions.
	 */
	private static function displayItems(array $items, array $details, string $uid, array $previous = []): array {
		$result = [];
		foreach ($items as $key => $item) {
			if ($details[$key] === null) {
				$result[] = ApplicationItems::present($item) + ['available' => false];
				continue;
			}
			$raw = $details[$key]['title'];
			$shown = TablesText::display($raw, true);
			$row = ApplicationItems::present($item) + [
				'title' => $shown, 'titleInexact' => $shown !== $raw, 'otherOwner' => $details[$key]['owner'] !== $uid,
			];
			if (isset($previous[$key])) $row['previousPermissions'] = ApplicationItems::names($previous[$key]['permissions']);
			$result[] = $row;
		}
		return $result;
	}

	/** @param array $row Native share. @return array Safe audience entry. */
	private static function recipient(array $row): array {
		return ['type' => $row['kind'], 'id' => VisibleText::markControls($row['recipient']), 'label' => TablesText::display($row['label'], true)];
	}
}
