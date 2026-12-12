<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Compat;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Mcp\Apps\ChatAppResources;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCA\Mcp\Modules\Routines\Presentation\MyDaySchema;
use OCA\Mcp\Modules\Routines\RoutinesToolCatalog;
use OCA\Mcp\Modules\Routines\Tools\MyDay;
use PHPUnit\Framework\TestCase;

/** UP-7 adds read-only routines_my_day with zero new grants and a closed empty input schema. */
final class MyDayCatalogTest extends TestCase {
	/** @return void Zero new grants, closed schema, read-only annotations, and model-only chat view. */
	public function testMyDayCatalogContractAndNoNewGrants(): void {
		self::assertSame(['prepare', 'meeting', 'mailtask'], GrantCatalog::CATALOG['routines']);
		self::assertNotContains('read', GrantCatalog::CATALOG['routines']);
		self::assertContains(MyDay::class, RoutinesToolCatalog::TOOLS);

		$definition = MyDay::definition();
		self::assertSame(MyDaySchema::TOOL, $definition->name);
		self::assertSame('routines', $definition->module);
		self::assertSame('read', $definition->operation);
		self::assertNull($definition->app);
		self::assertSame([
			'calendar' => 'read',
			'tasks' => 'read',
			'mail' => 'read',
			'talk' => 'read',
		], $definition->moduleGrantsAnyOf);
		$array = $definition->toArray();
		self::assertFalse(WriteGate::isWrite($array));
		$annotations = ToolPresentation::annotations($definition->name, $definition->operation, $definition->destructiveHint);
		self::assertTrue($annotations['readOnlyHint']);
		self::assertFalse($annotations['destructiveHint']);
		self::assertTrue($annotations['idempotentHint']);
		self::assertFalse($annotations['openWorldHint']);

		$schema = $definition->inputSchema;
		self::assertSame('object', $schema['type']);
		self::assertSame([], array_keys((array)$schema['properties']));
		self::assertFalse($schema['additionalProperties']);

		self::assertNotNull($definition->ui);
		self::assertSame(ChatAppResources::MY_DAY_URI, $definition->ui->resourceUri);
		self::assertSame(['model'], $definition->ui->visibility);
		$presented = ToolUi::presentResult($array, [
			'content' => [['type' => 'text', 'text' => '{"date":"2026-12-12"}']],
			'structuredContent' => [MyDaySchema::VIEW_KEY => ['date' => '2026-12-12']],
		], true);
		self::assertSame('2026-12-12', $presented['structuredContent']['date']);
		self::assertSame(['date' => '2026-12-12'], $presented['structuredContent'][MyDaySchema::VIEW_KEY]);
		$stripped = ToolUi::presentResult($array, $presented, false);
		self::assertArrayNotHasKey(MyDaySchema::VIEW_KEY, $stripped['structuredContent'] ?? []);
	}
}
