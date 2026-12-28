<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\FileTypes\FileWritePolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Creation\CopyFileHandler;
use OCA\Mcp\Modules\Notes\Creation\CreateNoteHandler;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Server;

/** A separate WebDAV request wins the name just before the native View of the MCP write takes its lock. */
final class DestinationConcurrencyTest extends OAuthAccountTestCase {
	/** The generic node preCreate event precedes the View lock, unlike the legacy View create signal. */
	public function testNoteCreationPreservesAConcurrentWebDavPut(): void {
		$this->withinActor(function (): void {
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$root->newFolder('Notes');
			$this->assertPreservesPeer('preCreate', '/Notes/Concurrent.md',
				fn () => Server::get(CreateNoteHandler::class)->handle($this->uid, ['title' => 'Concurrent', 'content' => 'MCP note']));
			$created = Server::get(CreateNoteHandler::class)->handle($this->uid, ['title' => 'Unique', 'content' => 'MCP note']);
			self::assertSame('Unique', $created['title']);
			self::assertSame('MCP note', $root->get('Notes/Unique.md')->getContent());
		});
	}

	/** The generic node preCopy event precedes the View lock, unlike the legacy View copy signal. */
	public function testCopyPreservesAConcurrentWebDavPut(): void {
		$this->withinActor(function (): void {
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$root->newFile('source.txt', 'MCP source');
			$copy = Server::get(CopyFileHandler::class);
			$this->assertPreservesPeer('preCopy', '/target.txt', fn () => $copy->handle(['from' => '/source.txt', 'to' => '/target.txt'], $this->uid));
			self::assertSame('MCP source', $root->get('source.txt')->getContent());
			$copy->handle(['from' => '/source.txt', 'to' => '/unique.txt'], $this->uid);
			self::assertSame('MCP source', $root->get('unique.txt')->getContent());
		});
	}

	/** Shared locks on listed directories allow their children to finish over a real Bearer request. */
	public function testListedFolderCopyCompletesOverAuthenticatedHttp(): void {
		$this->withinActor(function (): void {
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$source = $root->newFolder('source');
			$source->newFile('a.txt', 'alpha');
			$source->newFolder('nested')->newFile('b.txt', 'beta');
		});
		$config = Server::get(\OCP\IAppConfig::class);
		$previous = $config->getValueString('mcp', FileWritePolicy::KEY, '');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			Server::get(FileWritePolicy::class)->save('allowlist', ['txt'], false);
			$client = $session->mcp($session->authorize());
			$result = $client->write('files_copy', ['from' => '/source', 'to' => '/listed']);
			self::assertFalse($result->isError(), $result->describe());
			$receipt = $result->json();
			self::assertFalse($receipt['partial']);
			self::assertEqualsCanonicalizing(['/listed', '/listed/a.txt', '/listed/nested', '/listed/nested/b.txt'], $receipt['created']);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			self::assertSame('alpha', $root->get('listed/a.txt')->getContent());
			self::assertSame('beta', $root->get('listed/nested/b.txt')->getContent());
		} catch (\Throwable $e) {
			$failure = $e;
			throw $e;
		} finally {
			try {
				if ($previous === '') {
					$config->deleteKey('mcp', FileWritePolicy::KEY);
				} else {
					$config->setValueString('mcp', FileWritePolicy::KEY, $previous);
				}
			} finally {
				$session->close($failure);
			}
		}
	}


	/**
	 * @param string $hook Generic Node event that runs just before the View.
	 * @param string $path Actor-relative destination.
	 * @param callable(): mixed $operation The actual MCP tool handler.
	 */
	private function assertPreservesPeer(string $hook, string $path, callable $operation): void {
		$dav = LoginFactory::basic($this->uid);
		$url = Http::BASE . '/remote.php/dav/files/' . rawurlencode($this->uid) . $path;
		$headers = ['Authorization: ' . $dav->authorization(), 'Content-Type: application/octet-stream'];
		$put = null;
		$absolute = '/' . $this->uid . '/files' . $path;
		$listener = static function (GenericEvent $event) use ($absolute, $url, $headers, &$put): void {
			$subject = $event->getSubject();
			$target = is_array($subject) ? ($subject[1] ?? null) : $subject;
			if ($put === null && $target instanceof Node && $target->getPath() === $absolute) {
				$put = Http::request('PUT', $url, $headers, 'peer bytes');
			}
		};
		$dispatcher = Server::get(IEventDispatcher::class);
		$eventName = '\\OCP\\Files::' . $hook;
		$dispatcher->addListener($eventName, $listener);
		try {
			try {
				$operation();
				self::fail('The occupied destination was accepted');
			} catch (ToolFailure $e) {
				self::assertStringContainsString('already exists', $e->getMessage());
			}
		} finally {
			$dispatcher->removeListener($eventName, $listener);
		}
		self::assertNotNull($put, 'The other client must attempt its PUT during the native Node call');
		self::assertContains($put['status'], [201, 204], $put['body']);
		$node = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(ltrim($path, '/'));
		self::assertInstanceOf(File::class, $node);
		self::assertSame('peer bytes', $node->getContent());
	}

	/** @param callable(): void $work Real operation with the same actor and policy context as MCP. */
	private function withinActor(callable $work): void {
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant($this->uid, 'files', 'create', true);
		$policy->setGrant($this->uid, 'notes', 'create', true);
		NativeActorContext::run($this->uid, fn () => $policy->within($this->uid, $work));
	}
}
