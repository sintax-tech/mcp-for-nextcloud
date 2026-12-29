<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\References\{ReadableCalendarEvent, ReadableDeckCard};
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Activity\{ActivityEventLink, ActivityReference, FormsActivityLink, TablesActivityLink, WriteActivityProvider};
use OCA\Mcp\Mcp\Confirmation\WriteReceiptLinks;
use OCA\Mcp\Mcp\Resources\NoteResource;
use OCA\Mcp\Mcp\Tools\Discovery\{CapabilityRegistry, ToolAccess};
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Tests\Unit\L10n\JsonL10n;
use OCP\Activity\IEvent;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCP\{IURLGenerator, IUser, IUserManager, IUserSession};
use OCP\L10N\IFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The provider keeps the same sentence when the optional reference cannot safely be resolved. */
final class ActivityEventLinkTest extends TestCase {
	#[DataProvider('situations')]
	public function testTheLinkRequiresAnOpenReferenceAndCurrentAccess(string $situation, string $storedLink, ?string $expected): void {
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn($situation === 'wrong viewer' ? 'bob' : 'alice');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($user);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturn('5.5.2');

		$policy = $this->createMock(GrantPolicy::class);
		$inOperation = false;
		$checksAccess = in_array($situation, ['readable', 'revoked grant', 'revoked native access', 'wrong origin'], true);
		$policy->expects($checksAccess ? $this->once() : $this->never())->method('within')->with('alice')->willReturnCallback(static function (string $actor, \Closure $work) use (&$inOperation): ?string {
			$inOperation = true;
			try { return $work(); }
			finally { $inOperation = false; }
		});
		$policy->method('grantedAny')->with('alice', 'forms', ['read'])
			->willReturnCallback(static function () use (&$inOperation, $situation): bool {
				self::assertTrue($inOperation);
				return $situation !== 'revoked grant';
			});
		$access = new ToolAccess($policy, $apps, $users, null, new CapabilityRegistry([], new NullLogger()));
		$forms = $this->createMock(FormsActivityLink::class);
		$forms->expects(in_array($situation, ['readable', 'revoked native access', 'wrong origin'], true) ? $this->once() : $this->never())
			->method('url')->with('alice', 7)->willReturn(match ($situation) {
				'readable' => 'https://cloud.test/apps/forms/edit',
				'wrong origin' => 'https://elsewhere.test/apps/forms/edit',
				default => null,
			});

		$crypto = $this->createMock(ICrypto::class);
		$open = $crypto->method('decrypt')->with('sealed');
		if ($situation === 'old key') $open->willThrowException(new \RuntimeException('Cannot decrypt'));
		else $open->willReturn(json_encode(['mcp_activity_v1', 'alice',
			$situation === 'wrong tool' ? 'forms_clone_form' : 'forms_create_form', 'form', 7, null], JSON_THROW_ON_ERROR));

		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.test' . $path);
		$languages = $this->createStub(IFactory::class);
		$languages->method('get')->willReturn(new JsonL10n('en'));
		$routes = new WriteReceiptLinks($urls, new ActorRoot($this->createStub(IRootFolder::class), $session), $this->createStub(FilesAccessGuard::class),
			$this->createStub(ReadableCalendarEvent::class), $this->createStub(ReadableDeckCard::class), $this->createStub(NoteResource::class));
		$links = new ActivityEventLink($session, new ActivityReference($crypto), $policy, $access, $routes, $forms, $this->createStub(TablesActivityLink::class));

		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('mcp');
		$event->method('getType')->willReturn('mcp_write');
		$event->method('getAuthor')->willReturn('alice');
		$event->method('getAffectedUser')->willReturn($situation === 'wrong owner' ? 'bob' : 'alice');
		$event->method('getSubject')->willReturn($situation === 'incomplete' ? 'incomplete' : 'written');
		$event->method('getLink')->willReturn($storedLink);
		$event->method('getSubjectParameters')->willReturn(['tool' => 'forms_create_form', 'module' => 'forms',
			ActivityReference::PARAMETER => 'sealed']);
		$event->expects($this->never())->method('setObject');
		$event->expects($this->once())->method('setParsedSubject')->with($this->stringContains('You used MCP for Cloud: Create a form'))->willReturnSelf();
		$event->method('setIcon')->willReturnSelf();
		$set = $event->expects($expected === null ? $this->never() : $this->once())->method('setLink');
		if ($expected !== null) $set->with($expected)->willReturnSelf();

		self::assertSame($event, (new WriteActivityProvider($languages, $urls, $links))->parse('en', $event));
	}

	/** @return iterable<string,array{string,string,?string}> A visible link, or redacted legacy metadata. */
	public static function situations(): iterable {
		yield 'native read succeeds' => ['readable', '', 'https://cloud.test/apps/forms/edit'];
		yield 'lost native access' => ['revoked native access', '', null];
		yield 'lost grant' => ['revoked grant', '', null];
		yield 'invalid ciphertext' => ['old key', '', null];
		yield 'token belongs to a different tool' => ['wrong tool', '', null];
		yield 'reader does not own the event' => ['wrong viewer', '', null];
		yield 'event is not addressed to the owner' => ['wrong owner', '', null];
		yield 'incomplete write' => ['incomplete', '', null];
		yield 'stale stored link is removed' => ['wrong origin', 'https://elsewhere.test/old', ''];
	}
}
