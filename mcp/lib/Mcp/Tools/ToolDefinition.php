<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\ToolUi;

/**
 * What a {@see Tool} publishes and what the registry needs to gate it. The title and the annotations are derived by
 * {@see ToolPresentation} from the name, the operation and {@see $destructiveHint}; a tool never declares them.
 */
final readonly class ToolDefinition {
	/**
	 * @param string $name technical name, `<module>_<verb>[_<object>]`, never renamed once published
	 * @param string $module module id in the grant catalog
	 * @param string $operation grant operation: `read`, or the write it performs
	 * @param string $description English description for the model
	 * @param array<string, mixed> $inputSchema JSON Schema of the arguments
	 * @param string|null $app optional Nextcloud app the tool needs enabled for the user
	 * @param list<string>|null $grantAnyOf grant alternatives when the kind of write depends on the arguments
	 * @param bool $destructiveHint whether the annotations mark the tool destructive beyond its operation's default
 * @param bool $requiresConfirmation whether a call needs the plan and `confirm: true` of {@see WriteGate} before it
 *     runs; false publishes the write without the `confirm` argument, so an authorized call executes immediately
 *     (an autonomous agent that cannot answer an interactive confirmation); the write annotations stay
	 * @param list<string> $requires capabilities of the current installation and request, all required
	 * @param list<string> $apps Nextcloud apps a tool that combines several apps needs, every one enabled for the user;
	 *     published only when set, so a tool that needs one app keeps {@see $app} and its shape
	 * @param array<string, string> $argumentGrants optional arguments that each need one more operation of the same module,
	 *     checked by the registry from their mere presence before validation ({@see ArgumentGrants}); empty by default
	 * @param list<string> $grantAllOf further operations of the same module that must all be granted too, besides the
	 *     operation (or the alternative of grantAnyOf); checked by the registry in discovery and on every call, so a tool
	 *     that needs two grants is neither listed nor callable with one of them; empty by default
	 * @param array<string, mixed> $meta extension metadata published as the tool's `_meta` in tools/list, only when set
	 *     and only while the tool is listed (for example `openai/fileParams`); empty by default
	 * @param ToolUi|null $ui presentation and visibility for MCP Apps, kept out of the generic metadata
	 * @param array<string, string> $moduleGrantsAnyOf cross-module grant alternatives (`module => operation`), at least
	 *     one granted, allowed by Guests and enabled for the user; empty by default
	 * @throws \LogicException when an argument grant names an argument the schema lacks or an operation outside the catalog,
	 *     or a conjunct or cross-module grant names a pair outside the catalog
	 */
	public function __construct(
		public string $name,
		public string $module,
		public string $operation,
		public string $description,
		public array $inputSchema,
		public ?string $app = null,
		public ?array $grantAnyOf = null,
		public bool $destructiveHint = false,
		public bool $requiresConfirmation = true,
		public array $requires = [],
		public array $apps = [],
		public array $argumentGrants = [],
		public array $grantAllOf = [],
		public array $meta = [],
		public ?ToolUi $ui = null,
		public array $moduleGrantsAnyOf = [],
	) {
		$properties = (array)($inputSchema['properties'] ?? []);
		foreach ($argumentGrants as $argument => $operation) {
			if (!array_key_exists($argument, $properties) || !GrantPolicy::inCatalog($module, $operation)) {
				throw new \LogicException('Invalid argument grant of ' . $name . ': ' . $argument . ' → ' . $module . '.' . $operation);
			}
		}
		foreach ($grantAllOf as $operation) {
			if (!GrantPolicy::inCatalog($module, $operation)) {
				throw new \LogicException('Invalid conjunct grant of ' . $name . ': ' . $module . '.' . $operation);
			}
		}
		foreach ($moduleGrantsAnyOf as $grantModule => $grantOperation) {
			if (!GrantPolicy::inCatalog($grantModule, $grantOperation)) {
				throw new \LogicException('Invalid module grant of ' . $name . ': ' . $grantModule . '.' . $grantOperation);
			}
		}
	}

	/**
	 * @param array{app?:string, apps?:list<string>} $definition a definition in its array shape
	 * @return list<string> every app the tool needs enabled for the user: its app, then each of its apps, once
	 */
	public static function requiredApps(array $definition): array {
		return array_values(array_unique([...(isset($definition['app']) ? [$definition['app']] : []), ...($definition['apps'] ?? [])]));
	}

	/**
	 * The definition in the array shape of a legacy {@see ToolModule}, which the registry and the guide read.
	 * Optional fields appear only when set, as a legacy module writes them.
	 *
	 * @return array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string, app?:string, grantAnyOf?:list<string>, destructiveHint?:true, requiresConfirmation?:false, requires?:list<string>, apps?:list<string>, argumentGrants?:array<string, string>, grantAllOf?:list<string>, moduleGrantsAnyOf?:array<string, string>, _meta?:array<string, mixed>, ui?:ToolUi}
	 */
	public function toArray(): array {
		return [
			'name' => $this->name,
			'description' => $this->description,
			'inputSchema' => $this->inputSchema,
			'module' => $this->module,
			'operation' => $this->operation,
		] + ($this->app !== null ? ['app' => $this->app] : [])
			+ ($this->grantAnyOf !== null ? ['grantAnyOf' => $this->grantAnyOf] : [])
			+ ($this->destructiveHint ? ['destructiveHint' => true] : [])
			+ ($this->requiresConfirmation ? [] : ['requiresConfirmation' => false])
			+ ($this->requires !== [] ? ['requires' => $this->requires] : [])
			+ ($this->apps !== [] ? ['apps' => $this->apps] : [])
			+ ($this->argumentGrants !== [] ? ['argumentGrants' => $this->argumentGrants] : [])
			+ ($this->grantAllOf !== [] ? ['grantAllOf' => $this->grantAllOf] : [])
			+ ($this->moduleGrantsAnyOf !== [] ? ['moduleGrantsAnyOf' => $this->moduleGrantsAnyOf] : [])
			+ ($this->meta !== [] ? ['_meta' => $this->meta] : [])
			+ ($this->ui !== null ? ['ui' => $this->ui] : []);
	}
}
