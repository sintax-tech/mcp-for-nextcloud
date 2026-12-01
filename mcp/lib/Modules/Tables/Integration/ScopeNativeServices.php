<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\TablesUnavailableException;
use Psr\Container\ContainerInterface;

/** Metadata-only native readers, including admin reads for an explicit target UID without impersonation. */
final class ScopeNativeServices implements TableMetadataServices {
	/** Native readers needed for identity/ACL checks; no row/cell service is exposed. */
	private const READERS = [
		'table' => 'OCA\\Tables\\Db\\TableMapper',
		'view' => 'OCA\\Tables\\Db\\ViewMapper',
		'column' => 'OCA\\Tables\\Db\\ColumnMapper',
		'row' => 'OCA\\Tables\\Db\\RowSleeveMapper',
		'shares' => 'OCA\\Tables\\Service\\ShareService',
	];
	/** @param TablesServices $services Enablement. @param ContainerInterface $container Native dependencies. */
	public function __construct(private TablesServices $services, private ContainerInterface $container) {}
	/** @param string $kind Fixed reader key. @param string $uid Explicit native user. @return object Metadata reader. */
	public function get(string $kind, string $uid): object {
		if ($uid === '' || !$this->services->isEnabledFor($uid)) throw new TablesUnavailableException();
		$class = self::READERS[$kind] ?? throw new \InvalidArgumentException('Unknown Tables metadata reader');
		if (!class_exists($class)) throw new TablesUnavailableException();
		if ($kind === 'shares') return $this->container->get($class);
		// Mappers cache entities. A new reader prevents a stale parent from surviving another native operation.
		$args = [];
		$reflection = new \ReflectionClass($class);
		foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			if ($parameter->getName() === 'userId') $args[] = $uid;
			elseif ($parameter->getName() === 'isCLI') $args[] = false;
			elseif ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) $args[] = $this->container->get($type->getName());
			elseif ($parameter->isDefaultValueAvailable()) $args[] = $parameter->getDefaultValue();
			else throw new TablesUnavailableException();
		}
		return $reflection->newInstanceArgs($args);
	}
}
