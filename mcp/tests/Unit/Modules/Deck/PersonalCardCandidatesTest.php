<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardQuery;
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use OCA\Mcp\Modules\Deck\Integration\{DeckServiceContext, PersonalCardCandidatesAdapter};
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Native picker admission happens before cards or content services can be called. */
final class PersonalCardCandidatesTest extends TestCase {
	/** @return void A forged actor cannot resolve any native Deck service, even for an existing card. */
	public function testForeignSessionCannotReadPersonalCandidates(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$source = new PersonalCardCandidatesAdapter(new DeckServiceContext($container),
			$this->createMock(IUserSession::class), $this->createMock(DeckScopeResources::class));
		$this->expectException(InvalidArgumentException::class);
		$source->page('alice', new PersonalCardQuery('7'));
	}

	/** @return void More than fifty owner marks must be paged before any native detail is requested. */
	public function testDescribeRejectsOversizedInputBeforeNativeReads(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		$source = new PersonalCardCandidatesAdapter(new DeckServiceContext($container),
			$this->createMock(IUserSession::class), $this->createMock(DeckScopeResources::class));
		$this->expectException(InvalidArgumentException::class);
		$source->describe('alice', array_map(strval(...), range(1, 51)));
	}
}
