<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Checkout;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Checkout\CheckoutRefusals;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Checkout\CheckoutToken;
use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;

/** Real checkout flow and NodeAccessInfo distinguish a spent link's effect from its unreadable receipt. */
final class CheckoutReceiptTest extends FilesToolsTestCase {
	private const MESSAGE = 'The file was written, but its current state could not be confirmed. Check Files before trying again; nothing was retried or rolled back.';

	public function testReceiptEscapesHiddenControlsWithoutChangingThePath(): void {
		$path = "/Documentos/name\u{E0041}\u{202E}.txt";
		$receipt = new CheckoutRefusals($this->createMock(LoggerInterface::class));
		$text = $receipt->json(200, ['path' => $path])->render();

		self::assertStringContainsString('name\udb40\udc41\u202e.txt', $text);
		self::assertSame($path, json_decode($text, true, flags: JSON_THROW_ON_ERROR)['path']);
	}

	/** @return iterable<string,array{bool,string,bool}> Create or replace, failing metadata accessor, NotFound control. */
	public static function failures(): iterable {
		foreach ([false, true] as $create) {
			foreach (['getOwner', 'getStorage'] as $method) {
				foreach ([false, true] as $missing) {
					yield sprintf('%s %s missing=%s', $create ? 'create' : 'replace', $method, $missing ? 'yes' : 'no') => [$create, $method, $missing];
				}
			}
			yield ($create ? 'create' : 'replace') . ' JSON encoding' => [$create, 'json', false];
		}
		yield 'replace lock' => [false, 'lock', false];
	}

	/**
	 * The file has the uploaded bytes, the link stays spent and native metadata errors do not become failed writes.
	 * @param bool $create Use a creation capability instead of replacement.
	 * @param string $method Native accessor, JSON encoding or ownership lock that fails after the bytes are stored.
	 * @param bool $missing Native NotFound keeps its separate client-safe refusal.
	 * @return void
	 */
	#[DataProvider('failures')]
	public function testUnreadableReceiptDoesNotMisreportOrRepeatTheUpload(bool $create, string $method, bool $missing): void {
		$path = $create ? '/Documentos/new.txt' : '/Documentos/ata.md';
		$absolute = '/alice/files' . $path;
		$kind = $create ? CheckoutToken::KIND_CREATE : CheckoutToken::KIND_UPLOAD;
		$token = ($create ? 'ncmcp_co_c_' : 'ncmcp_co_u_') . str_repeat('A', 43);
		$this->user->method('isEnabled')->willReturn(true);
		if ($method === 'json') {
			$this->tree->afterWrite = function (string $path) use ($absolute): void {
				if ($path === $absolute) {
					// A native ETag is an opaque value, kept exact until the checkout receipt is encoded.
					$this->tree->nodes[$path]['etag'] = "\xFF";
				}
			};
		}
		$this->tree->beforeMetadata = function (string $node, string $accessor) use ($absolute, $method, $missing): void {
			if ($node === $absolute && $accessor === ($method === 'lock' ? 'getOwner' : $method) && ($this->tree->nodes[$node]['content'] ?? '') === 'after') {
				if ($method === 'lock') {
					throw new LockedException('private receipt data');
				}
				throw $missing ? new NotFoundException('private receipt data', 17) : new RuntimeException('private receipt data', 17);
			}
		};
		$config = $this->config->mock($this);
		$hasher = new TokenHasher($config);
		$store = new InMemoryCheckoutTokenStore();
		$store->insert(['token_hash' => $hasher->hash($token), 'kind' => $kind, 'user_id' => 'alice',
			'file_id' => $create ? 0 : $this->tree->nodes[$absolute]['id'], 'path' => $path,
			'etag' => $create ? CheckoutToken::NO_ETAG : $this->tree->nodes[$absolute]['etag'], 'scope' => 'personal',
			'shared_confirmed' => 0, 'created_at' => 1790000000, 'expires_at' => 1790000900], 1790000000);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturnCallback(fn () => $this->tree->rootFolder());
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new \OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore());
		$policy->setGlobalEnabled(true);
		$policy->setEligible('alice', true);
		$policy->setConnected('alice', true);
		$policy->setGrant('alice', 'files', $create ? 'create' : 'edit', true);
		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$shared = new SharedWriteGuard($access);
		$visibility = $this->createMock(FilesAccessGuard::class);
		$visibility->method('isVisible')->willReturn(true);
		$logger = $this->createMock(LoggerInterface::class);
		$errors = [];
		$logger->method('error')->willReturnCallback(static function (string $message, array $context) use (&$errors): void { $errors[] = $context; });
		$types = \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this);
		$checkout = new CheckoutService($this->createMock(IURLGenerator::class), $config, $this->time, $hasher, $store, $this->apps, $this->users);
		$creation = new FileCreation($access, $shared, $checkout, $this->filenames, $visibility, $logger, $this->locks->service($this), $types,
			new \OCA\Mcp\Platform\Backups\BackupLocation($this->createMock(\OCA\Mcp\Platform\Backups\BackupSettingsDocument::class)), $this->tree->exclusiveCreation());
		$flow = CheckoutFlowFixture::build($root, $session, $this->temp, $this->time, $policy, $store, $hasher, $checkout,
			new FileBackup($this->apps, $this->users, $this->time, $config), $shared, $access, $logger, $this->tree->unchangedWrite(),
			userManager: $this->users, visibilityGuard: $visibility, creation: $creation, fileTypes: $types);
		$upload = static fn () => $flow->upload(static fn (string $name): string => $name === 'Content-Type' ? 'application/octet-stream' : '5',
			static fn () => $token, static function () {
				$stream = fopen('php://memory', 'w+');
				fwrite($stream, 'after');
				rewind($stream);
				return $stream;
			});
		$response = $upload();
		self::assertSame($missing ? 404 : 500, $response->getStatus());
		$message = (string)$response->render();
		self::assertSame('after', $this->tree->nodes[$absolute]['content']);
		self::assertTrue($store->ofKind($kind)->used);
		if ($missing) {
			self::assertStringStartsWith(CommonMessages::notFound(), $message);
		} else {
			self::assertStringStartsWith(self::MESSAGE, $message);
		}
		if (!$create) {
			self::assertStringContainsString('The original is kept in /MCP backups/', $message);
		} else {
			self::assertStringNotContainsString('MCP backups', $message);
		}
		self::assertStringNotContainsString('private receipt data', $message);
		self::assertSame($missing || $method === 'lock' ? [] : [['app' => 'mcp',
			'exception_class' => $method === 'json' ? \JsonException::class : RuntimeException::class,
			'exception_code' => $method === 'json' ? JSON_ERROR_UTF8 : 17]], $errors);
		self::assertSame(1, count(array_keys($this->tree->ops, 'write ' . $absolute, true)));
		self::assertStringNotContainsString('delete', implode(' ', $this->tree->ops));
		self::assertSame(410, $upload()->getStatus());
		self::assertSame(1, count(array_keys($this->tree->ops, 'write ' . $absolute, true)));
	}
}
