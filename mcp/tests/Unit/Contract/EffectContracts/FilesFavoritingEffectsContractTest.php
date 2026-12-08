<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Tools\SetFavorite;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Files\FavoriteWriteWorld;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Endpoint contract for the personal favorite write: strict confirmation, fresh state, revocation and hidden target. */
final class FilesFavoritingEffectsContractTest extends TestCase {
	/** @return void the real endpoint and policy over observable personal favorites, with the owner untouched */
	public function testPersonalFavoriteFlow(): void {
		$gate = new EffectsGate($this);
		$world = new FavoriteWriteWorld(fn (string $class): object => $this->createMock($class), $gate->policy());
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $id === SetFavorite::class ? $world->tool
			: throw new \LogicException('Only the personal favorite tool is served: ' . $id));
		$gate->serve(static fn (): array => [new FilesModule($container)]);
		$flow = (new CriticalFlow('set-favorite', 'files_set_favorite', 'files', 'favorites',
			['path' => '/shared.txt', 'favorite' => true], static fn (): array => ['favorites' => $world->ids, 'attempts' => $world->writes]))
			->changing(static function () use ($world): void { $world->fileId = 43; })
			->hiding(static function () use ($world): void { $world->visible = false; }, static function () use ($world): void { $world->visible = true; });
		(new FlowRunner($this, $gate, 'files'))->run($flow);
		self::assertSame([43], $world->ids['alice']);
		self::assertSame([42], $world->ids['bob']);
		self::assertSame([['alice', 43, true]], $world->writes, 'one effect, guest confirmation is a no-op');
	}
}
