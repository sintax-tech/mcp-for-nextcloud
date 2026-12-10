<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Integration;

use OCP\AppFramework\Db\Entity;
use OCA\News\Db\ListType;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;

/**
 * Verifies by reflection that the installed Nextcloud News app exposes every native service, entity, and exception
 * class this module depends on, without instantiating any News service or database connection.
 */
final class NewsSurface {
	public const FOLDER_SERVICE = 'OCA\\News\\Service\\FolderServiceV2';
	public const FEED_SERVICE = 'OCA\\News\\Service\\FeedServiceV2';
	public const ITEM_SERVICE = 'OCA\\News\\Service\\ItemServiceV2';
	public const FOLDER = 'OCA\\News\\Db\\Folder';
	public const FEED = 'OCA\\News\\Db\\Feed';
	public const ITEM = 'OCA\\News\\Db\\Item';
	public const NOT_FOUND = 'OCA\\News\\Service\\Exceptions\\ServiceNotFoundException';
	public const CONFLICT = 'OCA\\News\\Service\\Exceptions\\ServiceConflictException';

	/**
	 * Native methods and exact signatures proven on News 28.7.0 (NC 34) and 29.0.0 (NC 35).
	 *
	 * @var list<array{0:string, 1:string, 2:list<string>, 3:string, 4:int}>
	 */
	public const MEMBERS = [
		[self::FOLDER_SERVICE, 'findAllForUser', ['string', 'array'], 'array', 1],
		[self::FEED_SERVICE, 'findAllForUser', ['string', 'array'], 'array', 1],
		[self::ITEM_SERVICE, 'findAllWithFilters', ['string', 'int', 'int', 'int', 'bool', 'array', 'int'], 'array', 5],
		[self::ITEM_SERVICE, 'findAllInFeedWithFilters', ['string', 'int', 'int', 'int', 'bool', 'bool', 'array'], 'array', 6],
		[self::ITEM_SERVICE, 'findAllInFolderWithFilters', ['string', '?int', 'int', 'int', 'bool', 'bool', 'array'], 'array', 6],
		[self::ITEM_SERVICE, 'newest', ['string'], Entity::class, 1],
		[self::ITEM_SERVICE, 'find', ['string', 'int'], Entity::class, 2],
		[self::FOLDER, 'getName', [], 'string', 0],
		[self::FOLDER, 'getParentId', [], '?int', 0],
		[self::FOLDER, 'getOpened', [], 'bool', 0],
		[self::FEED, 'getTitle', [], '?string', 0],
		[self::FEED, 'getUrl', [], 'string', 0],
		[self::FEED, 'getLink', [], '?string', 0],
		[self::FEED, 'getFolderId', [], '?int', 0],
		[self::FEED, 'getUnreadCount', [], 'int', 0],
		[self::FEED, 'getOrdering', [], 'int', 0],
		[self::FEED, 'getPinned', [], 'bool', 0],
		[self::FEED, 'getUpdateErrorCount', [], 'int', 0],
		[self::ITEM, 'getFeedId', [], 'int', 0],
		[self::ITEM, 'getTitle', [], '?string', 0],
		[self::ITEM, 'getAuthor', [], '?string', 0],
		[self::ITEM, 'getPubDate', [], '?int', 0],
		[self::ITEM, 'getUrl', [], '?string', 0],
		[self::ITEM, 'getBody', [], '?string', 0],
		[self::ITEM, 'isUnread', [], 'bool', 0],
		[self::ITEM, 'isStarred', [], 'bool', 0],
	];

	/** @param list<array{0:string, 1:string, 2:list<string>, 3:string, 4:int}> $members Members to verify. */
	public function __construct(private array $members = self::MEMBERS) {
	}

	/** @return bool True only when every native News service method, entity base, and exception exists with expected shape. */
	public function supported(): bool {
		if (!defined(ListType::class . '::ALL_ITEMS') || !is_int(ListType::ALL_ITEMS)
			|| !defined(ListType::class . '::UNREAD') || !is_int(ListType::UNREAD)
			|| !defined(ListType::class . '::STARRED') || !is_int(ListType::STARRED)
			|| !class_exists(self::NOT_FOUND) || !class_exists(self::CONFLICT)) {
			return false;
		}
		foreach ([self::FOLDER, self::FEED, self::ITEM] as $entity) {
			if (!class_exists($entity) || !is_subclass_of($entity, Entity::class)) {
				return false;
			}
		}
		foreach ($this->members as [$class, $method, $parameters, $return, $required]) {
			if (!$this->matches($class, $method, $parameters, $return, $required)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $class Native class FQCN.
	 * @param string $method Expected public non-static method name.
	 * @param list<string> $parameters Expected parameter type names in order (`?` prefix for nullable).
	 * @param string $return Expected return type (`?` prefix for nullable).
	 * @param int $required Expected required parameter count.
	 * @return bool Whether the reflected signature matches.
	 */
	private function matches(string $class, string $method, array $parameters, string $return, int $required): bool {
		if (!class_exists($class) || !method_exists($class, $method)) {
			return false;
		}
		try {
			$reflection = new ReflectionMethod($class, $method);
		} catch (ReflectionException) {
			return false;
		}
		$actual = $reflection->getParameters();
		if (!$reflection->isPublic() || $reflection->isStatic() || $reflection->returnsReference()
			|| count($actual) !== count($parameters) || $reflection->getNumberOfRequiredParameters() !== $required
			|| !self::typeIs($reflection->getReturnType(), $return)) {
			return false;
		}
		foreach ($actual as $index => $parameter) {
			if (!self::typeIs($parameter->getType(), $parameters[$index])) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param ReflectionType|null $type Reflected parameter or return type.
	 * @param string $expected Expected type name (`?` prefix for nullable).
	 * @return bool Whether the declared named type matches nullability and FQCN/scalar name.
	 */
	private static function typeIs(?ReflectionType $type, string $expected): bool {
		$nullable = str_starts_with($expected, '?');
		return $type instanceof ReflectionNamedType && $type->allowsNull() === $nullable
			&& ltrim($type->getName(), '\\') === ltrim($expected, '?');
	}
}
