<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\{NativeViewCandidates, TableMetadataServices};
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesScene;
use PHPUnit\Framework\TestCase;

/** Native candidates never use the shared-view enhancement that would count rows before applying the scope. */
final class NativeViewCandidatesTest extends TestCase {
	public function testSharedViewReadsOnlyMetadataAndPassesTheExplicitTargetUid(): void {
		$app = TablesScene::app();
		$view = new class {
			public function getId(): int { return 21; }
			public function getTableId(): int { return 1; }
		};
		$shares = new class($view) {
			public function __construct(private object $view) {}
			public function findViewsSharedWithMe(string $uid): array {
				if ($uid !== 'bob') throw new \LogicException('Session user used instead of target');
				return [$this->view];
			}
		};
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->willReturnMap([['view', 'bob', new \stdClass()], ['shares', 'bob', $shares]]);
		$this->assertSame([['view' => $view, 'via' => ['shared']]], (new NativeViewCandidates($app, $native))->views('bob', []));
		$this->assertSame([], $app->callsOf('ViewService', 'findSharedViewsWithMe'));
		$this->assertSame([], $app->callsOf('ViewService', 'findAll'));
		$this->assertSame([], $app->writes);
	}
	public function testContextViewUsesTheRawMapperAndKeepsItsActualParent(): void {
		$app = TablesScene::app();
		$view = new class {
			public function getId(): int { return 22; }
			public function getTableId(): int { return 1; }
		};
		$mapper = new class($view) {
			public function __construct(private object $view) {}
			public function find(int $id): object { if ($id !== 22) throw new \LogicException('Wrong node'); return $this->view; }
		};
		$shares = new class { public function findViewsSharedWithMe(string $uid): array { return []; } };
		$native = $this->createMock(TableMetadataServices::class);
		$native->method('get')->willReturnMap([['view', 'erin', $mapper], ['shares', 'erin', $shares]]);
		$this->assertSame([['view' => $view, 'via' => ['context']]], (new NativeViewCandidates($app, $native))->views('erin', []));
		$this->assertSame([], $app->callsOf('ViewService', 'find'));
	}
}
