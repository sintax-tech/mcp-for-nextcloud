<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\Storage\IStorage;
use OCP\Lock\ILockingProvider;

/**
 * Compares the private storage wrapper of Nextcloud with the one {@see ExclusiveMoveWrapper} was written for.
 *
 * PHP stops the request when a class overrides a method whose signature changed, so this is asked before that class is
 * loaded. Any difference refuses the move, also a parameter that became a reference, optional or variadic.
 */
final class MoveWrapperProbe {
	/** Parameter types and return type of each overridden method, equal in Nextcloud 34.0.4 and 35.0.1. */
	private const METHODS = [
		'__construct' => [['array'], ''],
		'rename' => [['string', 'string'], 'bool'],
		'moveFromStorage' => [[IStorage::class, 'string', 'string'], 'bool'],
		'acquireLock' => [['string', 'int', ILockingProvider::class], 'void'],
		'releaseLock' => [['string', 'int', ILockingProvider::class], 'void'],
		'changeLock' => [['string', 'int', ILockingProvider::class], 'void'],
	];

	/** @param string $class class to compare @return bool whether the wrapper of the move can extend it */
	public static function supports(string $class = Wrapper::class): bool {
		if (!class_exists($class)) {
			return false;
		}
		$native = new \ReflectionClass($class);
		if (!$native->isInstantiable() || $native->isFinal() || $native->isReadOnly()) {
			return false;
		}
		foreach (self::METHODS as $name => [$parameters, $return]) {
			if (!$native->hasMethod($name)) {
				return false;
			}
			$method = $native->getMethod($name);
			$types = array_map(self::shape(...), $method->getParameters());
			if (!$method->isPublic() || $method->isStatic() || $method->isFinal() || $types !== $parameters || (string)$method->getReturnType() !== $return) {
				return false;
			}
		}
		return true;
	}

	/** @param \ReflectionParameter $parameter native parameter @return string its type, marked when it is a reference, optional or variadic: none of the known ones is */
	private static function shape(\ReflectionParameter $parameter): string {
		return ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : ($parameter->isOptional() ? '?=' : '')) . $parameter->getType();
	}
}
