<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use OCA\Mcp\Access\References\{ReadableCalendarEvent, ReadableDeckCard};
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\{PlanCard, WriteReceiptLinks};
use OCA\Mcp\Mcp\Resources\NoteResource;
use OCA\Mcp\Mcp\Tools\{PreviewsWrites, ToolModule, ToolRegistry};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\References\ReferenceRead;
use OCA\Mcp\Tests\Unit\{InMemoryConfig, OAuth\Storage\InMemoryOAuthStore};
use OCP\App\IAppManager;
use OCP\Files\{File, Folder};
use OCP\{IURLGenerator, IUser, IUserManager};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WriteReceiptLinksContractTest extends TestCase {
	/** @return iterable<string, array{string,string,array<string,mixed>,string,array<string,mixed>}> app, tool, readback, route and route parameters */
	public static function items(): iterable {
		$dav = '/cloud/remote.php/dav/calendars/alice/personal/calendar-object.ics';
		yield 'Files readback id' => ['files', 'files_create', ['path' => '/Example.txt', 'fileId' => 42], 'files.viewcontroller.showFile', ['fileid' => 42]];
		yield 'Files readback etag' => ['files', 'files_edit', ['path' => '/Example.txt', 'etag' => 'current'], 'files.viewcontroller.showFile', ['fileid' => 42]];
		yield 'Calendar actual object uri' => ['calendar', 'calendar_create_event', ['summary' => 'Example', 'calendar' => '/remote.php/dav/calendars/alice/personal/', 'uid' => 'different-from-uri'],
			'calendar.view.indexdirect.edit', ['objectId' => base64_encode($dav)]];
		yield 'Deck board from scoped card' => ['deck', 'deck_create_card', ['title' => 'Example', 'id' => 12], 'deck.page.indexCard', ['boardId' => 3, 'cardId' => 12]];
		yield 'Notes by note id' => ['notes', 'notes_create', ['title' => 'Example', 'id' => 8], 'notes.page.indexnote', ['id' => 8]];
	}

	/**
	 * @param string $app module id
	 * @param string $tool confirmed write
	 * @param array<string,mixed> $data server's textual receipt
	 * @param string $route native route name
	 * @param array<string,mixed> $params verified route arguments
	 * @return void
	 */
	#[DataProvider('items')]
	public function testOnlyTheChatReceiptCarriesAnAbsoluteNativeLink(string $app, string $tool, array $data, string $route, array $params): void {
		$url = 'https://cloud.example/cloud/index.php/apps/' . $app . '/example';
		$generator = $this->createMock(IURLGenerator::class);
		$generator->method('getAbsoluteURL')->with('/')->willReturn('https://cloud.example/cloud/');
		$generator->method('getWebroot')->willReturn('/cloud');
		$generator->expects(self::once())->method('linkToRouteAbsolute')->with($route, $params)->willReturn($url);
		$registry = $this->registry($app, $tool, $data, $generator);
		$plan = $registry->call($tool, [], 'alice', true)['structuredContent'][PlanCard::KEY];
		self::assertSame('plan', $plan['mode']);
		self::assertArrayNotHasKey('openUrl', $plan);
		self::assertSame(ToolResult::json($data), $registry->call($tool, ['confirm' => true], 'alice'));
		$result = $registry->call($tool, ['confirm' => true], 'alice', true);
		$receipt = $result['structuredContent'][PlanCard::KEY];
		self::assertSame('receipt', $receipt['mode']);
		self::assertSame($url, $receipt['openUrl']);
		self::assertSame(ToolResult::json($data)['content'], $result['content']);
		self::assertArrayNotHasKey('openUrl', $result['structuredContent']);
	}

	/** @return void refuse unavailable routes, inaccessible items and destinations outside the instance */
	public function testDestinationMustBeCurrentReadableAndOnTheInstance(): void {
		$destinations = [
			'external' => 'https://outside.example/cloud/f/42',
			'other webroot' => 'https://cloud.example/another-app/f/42',
			'missing route in webroot' => 'https://cloud.example/cloud/',
			'missing route at root' => 'https://cloud.example/',
		];
		foreach ([...array_keys($destinations), 'denied', 'hidden', 'changed', 'uncertain', 'unsupported'] as $reason) {
			$generator = $this->createMock(IURLGenerator::class);
			$generator->method('getAbsoluteURL')->willReturn($reason === 'missing route at root' ? 'https://cloud.example/' : 'https://cloud.example/cloud/');
			$generator->expects(isset($destinations[$reason]) ? self::once() : self::never())->method('linkToRouteAbsolute')
				->willReturn($destinations[$reason] ?? '');
			$data = ['path' => '/Example.txt', 'etag' => $reason === 'changed' ? 'old' : 'current',
				'verified' => $reason !== 'uncertain', 'url' => 'https://outside.example/open'];
			$tool = $reason === 'unsupported' ? 'files_delete' : 'files_edit';
			$registry = $this->registry('files', $tool, $data, $generator, $reason !== 'denied', $reason !== 'hidden');
			$result = $registry->call($tool, ['confirm' => true], 'alice', true);
			self::assertArrayNotHasKey('openUrl', $result['structuredContent'][PlanCard::KEY], $reason);
		}
	}

	/**
	 * @param string $app module that supplies the receipt
	 * @param string $tool published write
	 * @param array<string,mixed> $data synthetic native receipt
	 * @param IURLGenerator $urls controlled absolute route resolver
	 * @param bool $allowRead whether the app's read grant was given
	 * @param bool $visible whether a current Files alias is visible
	 * @return ToolRegistry real registry containing a deterministic write tool
	 */
	private function registry(string $app, string $tool, array $data, IURLGenerator $urls, bool $allowRead = true, bool $visible = true): ToolRegistry {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getEtag')->willReturn('current');
		$file->method('isReadable')->willReturn(true);
		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/alice/files');
		$folder->method('get')->with('Example.txt')->willReturn($file);
		$folder->method('getById')->with(42)->willReturn([$file]);
		$guard = $this->createMock(FilesAccessGuard::class);
		$guard->method('isVisible')->with($file)->willReturn($visible);
		$events = $this->createMock(ReadableCalendarEvent::class);
		$events->method('read')->with('alice', '/remote.php/dav/calendars/alice/personal/', 'different-from-uri')
			->willReturn(new ReferenceRead(['path' => '/remote.php/dav/calendars/alice/personal/', 'uri' => 'calendar-object.ics', 'title' => 'Example']));
		$cards = $this->createMock(ReadableDeckCard::class);
		$cards->method('read')->with('alice', 12, null)
			->willReturn(new ReferenceRead(['title' => 'Example', 'boardId' => 3]));
		$notes = $this->createMock(NoteResource::class);
		$notes->expects(self::never())->method('read');
		$notes->method('assertReadable')->with('alice', 8);
		$links = new WriteReceiptLinks($urls, FilesActorRootFixture::create($this, $folder), $guard, $events, $cards, $notes);
		$module = $this->createMockForIntersectionOfInterfaces([ToolModule::class, PreviewsWrites::class]);
		$module->method('definitions')->willReturn([['name' => $tool, 'module' => $app, 'operation' => 'edit', 'description' => 'Test write',
			'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]]]);
		$module->method('preview')->willReturn(['path' => '/Example.txt']);
		$module->method('call')->willReturn(ToolResult::json($data));
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', $app, 'edit', true);
		$policy->setGrant('alice', $app, 'read', $allowRead);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($this->createStub(IUser::class));
		return new ToolRegistry([$module], $policy, $apps, $users, $this->createMock(LoggerInterface::class), receiptLinks: $links);
	}
}
