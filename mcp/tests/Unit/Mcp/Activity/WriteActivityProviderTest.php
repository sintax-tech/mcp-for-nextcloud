<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Activity\WriteActivityFilter;
use OCA\Mcp\Mcp\Activity\WriteActivityProvider;
use OCA\Mcp\Mcp\Activity\WriteActivityType;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the reader sees in the feed, in the settings and in the filter. */
final class WriteActivityProviderTest extends TestCase {
	protected function tearDown(): void {
		Translator::reset();
	}

	#[DataProvider('sentences')]
	public function testTheSentenceIsInTheLanguageOfTheReader(string $language, string $outcome, array $parameters, string $expected): void {
		// The request of the reader may run in another language, and must keep it afterwards.
		$request = new JsonL10n('de');
		Translator::use($request);
		$event = $this->event($outcome, $parameters);
		$event->expects($this->once())->method('setParsedSubject')->with($expected)->willReturnSelf();
		$event->expects($this->once())->method('setIcon')->with('https://cloud.test/app-dark.svg')->willReturnSelf();

		self::assertSame($event, $this->provider()->parse($language, $event));
		self::assertSame('Aktivität', Translator::t('Activity'));
	}

	/** @return iterable<string, array{string, string, array<string, mixed>, string}> */
	public static function sentences(): iterable {
		$card = ['tool' => 'deck_edit_card', 'module' => 'deck'];
		yield 'pt_BR written' => ['pt_BR', 'written', $card, 'Você usou o MCP for Cloud: Editar cartão do Deck'];
		yield 'pt_BR incomplete' => ['pt_BR', 'incomplete', $card, 'Você usou o MCP for Cloud: Editar cartão do Deck, mas o resultado ficou incompleto. Confira.'];
		yield 'es written' => ['es', 'written', $card, 'Usaste MCP for Cloud: Editar tarjeta de Deck'];
		yield 'title without the app' => ['pt_BR', 'written', ['tool' => 'files_move', 'module' => 'files'], 'Você usou o MCP for Cloud: Mover arquivo (Arquivos)'];
		yield 'tool that no longer exists' => ['pt_BR', 'written', ['tool' => 'gone_tool', 'module' => 'gone'], 'Você alterou algo com o MCP for Cloud'];
		yield 'incomplete, tool that no longer exists' => ['pt_BR', 'incomplete', ['tool' => 'gone_tool', 'module' => 'gone'], 'Você tentou alterar algo com o MCP for Cloud, mas o resultado ficou incompleto. Confira.'];
		yield 'unreadable parameters' => ['es', 'written', ['tool' => 7], 'Cambiaste algo con MCP for Cloud'];
	}

	#[DataProvider('foreign')]
	public function testAnotherEventIsLeftToItsOwnProvider(string $app, string $type, string $subject): void {
		$this->expectException(UnknownActivityException::class);
		$this->provider()->parse('en', $this->event($subject, [], $app, $type));
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function foreign(): iterable {
		yield 'app' => ['deck', 'mcp_write', 'written'];
		yield 'type' => ['mcp', 'other', 'written'];
		yield 'subject' => ['mcp', 'mcp_write', 'nothing'];
		yield 'unknown subject' => ['mcp', 'mcp_write', 'later'];
	}

	/** No email and no push notification, and nobody can turn them on; the event stays in the feed. */
	public function testTheTypeNeverSendsEmailOrNotifications(): void {
		$type = new WriteActivityType(new JsonL10n('pt_BR'));
		self::assertSame(['mcp_write', 'Ações pelo MCP for Cloud', 'mcp', 'MCP for Cloud'],
			[$type->getIdentifier(), $type->getName(), $type->getGroupIdentifier(), $type->getGroupName()]);
		self::assertSame([false, false, false, false],
			[$type->canChangeMail(), $type->isDefaultEnabledMail(), $type->canChangeNotification(), $type->isDefaultEnabledNotification()]);
		self::assertTrue($type->isDefaultEnabledStream());
	}

	public function testTheFilterShowsOnlyTheMcpWritesTheAccountKeepsInItsFeed(): void {
		$filter = new WriteActivityFilter(new JsonL10n('es'), $this->urls());
		self::assertSame('Acciones con MCP for Cloud', $filter->getName());
		self::assertSame(['mcp'], $filter->allowedApps());
		self::assertSame(['mcp_write'], $filter->filterTypes(['deck', 'mcp_write']));
		self::assertSame([], $filter->filterTypes(['deck']));
		self::assertSame('https://cloud.test/app-dark.svg', $filter->getIcon());
	}

	private function provider(): WriteActivityProvider {
		$languages = $this->createMock(IFactory::class);
		$languages->method('get')->willReturnCallback(static fn (string $app, string $language): JsonL10n => new JsonL10n($language));
		return new WriteActivityProvider($languages, $this->urls());
	}

	private function urls(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('imagePath')->willReturnCallback(static fn (string $app, string $file): string => '/' . $file);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.test' . $path);
		return $urls;
	}

	private function event(string $subject, array $parameters, string $app = 'mcp', string $type = 'mcp_write'): IEvent&\PHPUnit\Framework\MockObject\MockObject {
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn($app);
		$event->method('getType')->willReturn($type);
		$event->method('getSubject')->willReturn($subject);
		$event->method('getSubjectParameters')->willReturn($parameters);
		return $event;
	}
}
