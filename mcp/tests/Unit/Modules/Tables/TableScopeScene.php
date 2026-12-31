<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences, TableScope};
use PHPUnit\Framework\TestCase;

/** Policy and parent boundaries used by the scope tests; never a native app service. */
final class TableScopeScene {
	/** @param TestCase $test Running test. @param list<string>|null|\Throwable $items Policy answer. @param string $uid The account asked about. */
	public static function scope(TestCase $test, array|null|\Throwable $items, string $uid = 'alice'): TableScope {
		$policy = (\Closure::bind(fn () => $this->createMock(GrantPolicy::class), $test, TestCase::class))();
		$answer = $policy->method('scopeItems')->with($uid, 'tables');
		$items instanceof \Throwable ? $answer->willThrowException($items) : $answer->willReturn($items);
		return new TableScope($policy);
	}
	/** @param TableScope $scope Policy. @param array<string,int> $parents kind:id to table. */
	public static function references(TableScope $scope, array $parents = []): TableReferences {
		return new TableReferences($scope, new class($parents) implements TableParents {
			public function __construct(private array $parents) {}
			public function tableOf(string $uid, string $kind, int $id): ?int { return $this->parents[$kind . ':' . $id] ?? null; }
		});
	}
	/** @param int $id Table ID. @return object Minimal metadata object. */
	public static function table(int $id): object {
		return new class($id) {
			public function __construct(private int $id) {}
			public function getId(): int { return $this->id; }
		};
	}
	/** @param array<string,mixed> $data Serialized column. @return object Metadata only. */
	public static function column(array $data): object {
		return new class($data) implements \JsonSerializable {
			public function __construct(private array $data) {}
			public function jsonSerialize(): array { return $this->data; }
		};
	}
}
