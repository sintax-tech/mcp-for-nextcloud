<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\TablesUnavailableException;
use Psr\Container\ContainerInterface;

/** Lazy resolvers for schema/sharing; the existing TablesServices never grows. */
class SchemaServices {
	/**
	 * @param TablesServices $existing Enablement and existing read resolvers.
	 * @param ContainerInterface $container Native app container.
	 * @param TablesSessionGuard $session Caller guard.
	 */
	public function __construct(private TablesServices $existing, private ContainerInterface $container, private TablesSessionGuard $session) {}
	/** @return string Installed Tables version. */
	public function version(): string { return $this->existing->version(); }
	/**
	 * @param string $name Native service/mapper short name.
	 * @param string $uid Caller.
	 * @return object Freshly resolved collaborator.
	 */
	public function get(string $name, string $uid): object {
		$this->session->assertCaller($uid);
		if (!$this->existing->isEnabledFor($uid)) throw new TablesUnavailableException();
		$class = match ($name) {
			'tables' => 'OCA\\Tables\\Service\\TableService', 'views' => 'OCA\\Tables\\Service\\ViewService',
			'columns' => 'OCA\\Tables\\Service\\ColumnService', 'shares' => 'OCA\\Tables\\Service\\ShareService',
			'permissions' => 'OCA\\Tables\\Service\\PermissionsService', 'tableMapper' => 'OCA\\Tables\\Db\\TableMapper',
			'viewMapper' => 'OCA\\Tables\\Db\\ViewMapper', 'columnMapper' => 'OCA\\Tables\\Db\\ColumnMapper', 'contextNodeMapper' => 'OCA\\Tables\\Db\\ContextNodeRelationMapper',
			'contextMapper' => 'OCA\\Tables\\Db\\ContextMapper',
			'contexts' => 'OCA\\Tables\\Service\\ContextService',
			// The instance ColumnService updates from, with what it already read in this request.
			'columnState' => 'OCA\\Tables\\Db\\ColumnMapper',
			'import' => 'OCA\\Tables\\Service\\ImportService',
			'validator' => 'OCA\\Tables\\Validation\\ColumnDtoValidator',
			'circles' => 'OCA\\Tables\\Helper\\CircleHelper',
		};
		if (!class_exists($class)) throw new TablesUnavailableException();
		return str_ends_with($name, 'Mapper') || in_array($name, ['permissions', 'import'], true) ? $this->fresh($class, $uid) : $this->container->get($class);
	}
	/**
	 * @param 'table'|'view' $type Kind of node.
	 * @param string $uid Caller.
	 * @return int The number Tables gives that kind in an application.
	 * @throws TablesUnavailableException When Tables is not available or no longer names it.
	 */
	public function nodeType(string $type, string $uid): int {
		$constant = match ($type) {
			'table' => 'OCA\\Tables\\AppInfo\\Application::NODE_TYPE_TABLE',
			'view' => 'OCA\\Tables\\AppInfo\\Application::NODE_TYPE_VIEW',
		};
		if (!$this->existing->isEnabledFor($uid) || !defined($constant)) throw new TablesUnavailableException();
		return (int)constant($constant);
	}
	/**
	 * @param class-string $class Native read boundary.
	 * @param string $uid Authenticated HTTP actor.
	 * @return object Uncached mapper/permission reader.
	 */
	private function fresh(string $class, string $uid): object {
		$reflection = new \ReflectionClass($class);
		$args = [];
		foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			if ($parameter->getName() === 'userId') $args[] = $uid;
			elseif ($parameter->getName() === 'isCLI') $args[] = false;
			elseif ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
				$name = $type->getName();
				$args[] = in_array($name, ['OCA\\Tables\\Db\\TableMapper', 'OCA\\Tables\\Db\\ViewMapper', 'OCA\\Tables\\Db\\ColumnMapper', 'OCA\\Tables\\Db\\ShareMapper', 'OCA\\Tables\\Db\\ContextMapper'], true) ? $this->fresh($name, $uid) : $this->container->get($name);
			} elseif ($parameter->isDefaultValueAvailable()) $args[] = $parameter->getDefaultValue();
			else throw new TablesUnavailableException();
		}
		return $reflection->newInstanceArgs($args);
	}
}
