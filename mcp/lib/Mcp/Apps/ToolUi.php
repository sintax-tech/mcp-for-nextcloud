<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

use LogicException;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\{CatalogModule, ToolModule};

/** Declarative view association and explicit opt-in to host calls from a view. */
final readonly class ToolUi {
	/**
	 * @param string|null $resourceUri registered UI resource rendered with the tool result
	 * @param non-empty-list<'model'|'app'> $visibility callers the host may expose this tool to
	 * @throws LogicException for malformed UI metadata
	 */
	public function __construct(public ?string $resourceUri = null, public array $visibility = ['model']) {
		if ($resourceUri !== null && (!str_starts_with($resourceUri, 'ui://') || strlen($resourceUri) === 5)) {
			throw new LogicException('Invalid MCP App resource URI');
		}
		if (!in_array($visibility, [['model'], ['app'], ['model', 'app'], ['app', 'model']], true)) {
			throw new LogicException('Invalid MCP App tool visibility');
		}
	}

	/**
	 * @param array<string, mixed> $definition catalog or legacy tool definition
	 * @throws LogicException when a write is exposed to views or raw metadata circumvents the declaration
	 */
	public static function validate(array $definition): void {
		$meta = (array)($definition['_meta'] ?? []);
		if (array_key_exists('ui', $meta) || array_key_exists('openai/outputTemplate', $meta)) {
			throw new LogicException('Use ToolUi to declare MCP Apps for ' . $definition['name']);
		}
		$ui = $definition['ui'] ?? null;
		if ($ui !== null && !$ui instanceof self) {
			throw new LogicException('Invalid MCP App declaration for ' . $definition['name']);
		}
		if (WriteGate::isWrite($definition) && in_array('app', $ui?->visibility ?? [], true)) {
			throw new LogicException('A writing tool cannot be callable by an MCP App: ' . $definition['name']);
		}
	}

	/**
	 * @param array<string, mixed> $definition tool definition
	 * @param bool $chatApps whether the request may use app tools
	 * @return bool whether the tool remains visible in the current presentation context
	 */
	public static function available(array $definition, bool $chatApps): bool {
		return $chatApps || ($definition['ui']->visibility ?? ['model']) !== ['app'];
	}

	/**
	 * @param ToolModule $module module providing definitions
	 * @return list<array<string, mixed>> definitions checked even for a legacy module without a catalog
	 */
	public static function definitions(ToolModule $module): array {
		$definitions = $module->definitions();
		if (!$module instanceof CatalogModule) {
			foreach ($definitions as $definition) {
				self::validate($definition);
			}
		}
		return $definitions;
	}

	/**
	 * @param array<string, mixed> $definition tool definition after the write gate
	 * @param bool $chatApps whether views can use this catalog
	 * @return array<string, mixed> protocol metadata field, when present
	 */
	public static function publish(array $definition, bool $chatApps): array {
		$meta = $definition['_meta'] ?? [];
		if ($chatApps) {
			$meta += ($definition['ui'] ?? new self())->metadata();
		}
		return $meta !== [] || isset($definition['_meta']) ? ['_meta' => $meta] : [];
	}

	/** @return array<string, mixed> `_meta` keys to merge into the published tool */
	public function metadata(): array {
		$ui = ['visibility' => $this->visibility];
		if ($this->resourceUri === null) {
			return ['ui' => $ui];
		}
		return ['ui' => ['resourceUri' => $this->resourceUri] + $ui, 'openai/outputTemplate' => $this->resourceUri];
	}
}
