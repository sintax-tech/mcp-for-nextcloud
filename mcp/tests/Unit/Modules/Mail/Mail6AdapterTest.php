<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mail\Events\MessageFlaggedEvent;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Mail\Editing\{FlagMessageContext, SetFlagsHandler, SetFlagsPreview};
use OCA\Mcp\Modules\Mail\Integration\{MailBodyReader, MailGateway, MailMessageGateway, MailMoveCache, MailMoveStore, MailVersionProfile};
use OCA\Mcp\Modules\Mail\Moving\{MoveMessageContext, MoveMessageHandler, MoveMessagePreview};
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagMessages, MailMessages, MailMoveMessages};
use OCA\Mcp\Modules\Mail\Reading\{MailBodyPreflight, MailMessageReading};
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailLinks, FakeMailMessageApp, RecordingDouble};
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageFlaggedEvent.php';
require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageDeletedEvent.php';

/** Exercises the Mail 6 IMAP and cache paths without a Nextcloud installation. */
final class Mail6AdapterTest extends TestCase {
	private FakeMailMessageApp $mail;

	/** @return void Create an IMAP account and a source message with a verified generation. */
	protected function setUp(): void {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->with('mail')->willReturn('6.0.1');
		$this->mail = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com');
		$this->mail->profile = new MailVersionProfile($apps, static fn (): bool => true);
		$this->mail->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(11, ['id' => 2, 'name' => 'Archive']);
		$this->mail->withMessage(1, ['id' => 7, 'uid' => 17, 'body' => 'Hello']);
		$this->mail->flagEvent = MessageFlaggedEvent::class;
	}

	/** @return void Only the exact UID is read using the native mapper on the explicitly examined client. */
	public function testBodyUsesTheUncachedSelectedMapper(): void {
		[$account, $source, $message] = $this->objects();
		self::assertSame('Hello', (new MailBodyReader($this->mail))->read('alice', $account, $source, $message)->getPlainBody());
		self::assertSame([false], $this->mail->cachedClients);
		self::assertContains('imap:examine', $this->mail->imapCommands());
		self::assertContains('ImapMessageMapper::find', $this->mail->journal->getArrayCopy());
		self::assertNotContains('MailManager::getImapMessage', $this->mail->journal->getArrayCopy());
		self::assertContains('FetchResults::offsetGet', $this->mail->journal->getArrayCopy());
	}

	/** @return iterable<string,array{string}> Cases where the body or resulting selection cannot be used. */
	public static function bodyFailures(): iterable {
		yield 'oversized' => ['oversized'];
		yield 'selection lost after body' => ['lost'];
		yield 'JMAP' => ['jmap'];
	}

	/** @param string $failure Fault to simulate. @return void Refuse without fetching unbounded or unsupported content. */
	#[DataProvider('bodyFailures')]
	public function testBodyRefusesUnsafeRead(string $failure): void {
		if ($failure === 'oversized') {
			$this->mail->messages[7]['size'] = MailBodyPreflight::MAX_MESSAGE_BYTES + 1;
		} elseif ($failure === 'lost') {
			$this->mail->loseSelectionAfterBody = true;
		} else {
			$this->mail->accountSettings[11]['imap'] = false;
		}
		[$account, $source, $message] = $this->objects();
		try {
			(new MailBodyReader($this->mail))->read('alice', $account, $source, $message);
			self::fail('Expected a body refusal');
		} catch (ToolFailure $error) {
			match ($failure) {
				'oversized' => self::assertStringContainsString('KiB allowed', $error->getMessage()),
				'lost' => self::assertSame(MailMessages::messageChanged(), $error->getMessage()),
				'jmap' => self::assertSame(MailMessages::jmapUnsupported(), $error->getMessage()),
			};
		}
		if ($failure !== 'lost') {
			self::assertNotContains('ImapMessageMapper::find', $this->mail->journal->getArrayCopy());
		}
		if ($failure === 'jmap') {
			self::assertSame([], $this->mail->cachedClients);
		}
	}

	/** @return void MOVE uses the exact UID and the native UID-list contract. */
	public function testMoveUsesUidListAndUncachedExactSelection(): void {
		[$account, $source, $message, $destination] = $this->objects();
		self::assertSame(1000, (new MailMoveStore($this->mail))->move('alice', $account, $source, $message, $destination));
		self::assertSame([false], $this->mail->cachedClients);
		self::assertContains('FetchResults::offsetGet', $this->mail->journal->getArrayCopy());
		self::assertSame([['id' => 7, 'mailbox' => 'Archive', 'uid' => 1000]], $this->mail->moved);
	}

	/** @return iterable<string,array{string}> Preflight and transport failures. */
	public static function moveFailures(): iterable {
		yield 'read-only' => ['readonly'];
		yield 'UID has no envelope' => ['no-envelope'];
		yield 'lost response' => ['lost'];
	}

	/** @param string $failure Fault to simulate. @return void Refuse before MOVE or mark the outcome uncertain once sent. */
	#[DataProvider('moveFailures')]
	public function testMoveRefusals(string $failure): void {
		match ($failure) {
			'readonly' => $this->mail->openMode = \Horde_Imap_Client::OPEN_READONLY,
			'no-envelope' => $this->mail->omittedItems = [\Horde_Imap_Client::FETCH_ENVELOPE],
			'lost' => $this->mail->loseMoveReply = true,
		};
		[$account, $source, $message, $destination] = $this->objects();
		try {
			(new MailMoveStore($this->mail))->move('alice', $account, $source, $message, $destination);
			self::fail('Expected a move refusal');
		} catch (ToolFailure $error) {
			if ($failure === 'lost') {
				self::assertInstanceOf(UncertainWriteFailure::class, $error);
				self::assertCount(1, $this->mail->moved);
			}
			self::assertSame(match ($failure) {
				'readonly' => MailMoveMessages::sourceReadOnly(),
				'no-envelope' => MailMoveMessages::notMoved(),
				'lost' => MailMoveMessages::uncertain(),
			}, $error->getMessage());
		}
		self::assertSame($failure === 'lost' ? 1 : 0, count(array_keys($this->mail->journal->getArrayCopy(), 'ImapMessageMapper::move')));
	}

	/** @return void An exact envelope is insufficient when the selected generation changes during FETCH. */
	public function testMoveRechecksGenerationAfterFetch(): void {
		$this->mail->uidValidityAfterFetch['INBOX'] = '8';
		[$account, $source, $message, $destination] = $this->objects();
		try {
			(new MailMoveStore($this->mail))->move('alice', $account, $source, $message, $destination);
			self::fail('Expected a move refusal after the generation changed');
		} catch (ToolFailure $error) {
			self::assertSame(MailMessages::messageChanged(), $error->getMessage());
		}
		self::assertContains('FetchResults::offsetGet', $this->mail->journal->getArrayCopy());
		self::assertNotContains('ImapMessageMapper::move', $this->mail->journal->getArrayCopy());
	}

	/** @return void A caller that reaches the reading layer directly still cannot search the body on Mail 6. */
	public function testReadingLayerRejectsBodySearch(): void {
		$config = $this->createMock(IConfig::class);
		$config->expects(self::never())->method('getUserValue');
		$reading = new MailMessageReading($this->mail, new MailGateway($this->mail), new MailMessageGateway($this->mail),
			new UserTimezone($config), FakeMailLinks::create($this));
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailMessages::bodySearchUnavailable());
		$reading->searchMessages(['account_id' => 11, 'body' => 'Hello'], 'alice');
	}

	/** @return iterable<string,array{string}> Cache outcomes after a confirmed move. */
	public static function cacheCases(): iterable {
		yield 'mapped' => ['mapped'];
		yield 'cache failure' => ['failure'];
		yield 'uncached destination' => ['uncached'];
		yield 'known destination without COPYUID' => ['known'];
	}

	/** @param string $outcome Cache outcome to simulate. @return void Cache reconciliation never retries the server mutation. */
	#[DataProvider('cacheCases')]
	public function testMoveReceiptsReflectCacheOutcome(string $outcome): void {
		$this->mail->cacheWriteFails = $outcome === 'failure';
		$this->mail->omitMoveUid = in_array($outcome, ['uncached', 'known'], true);
		if ($outcome === 'uncached') {
			$this->mail->folders[2]['newToken'] = null;
		}
		$sync = [];
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn(new RecordingDouble('SyncService', [
			'syncMailbox' => static function (object $account, object $folder, int $criteria) use (&$sync): void {
				$sync[] = [$account->getId(), $folder->getName(), $criteria];
			},
		], $this->mail->journal));
		$context = new MoveMessageContext(...$this->contextArguments());
		$args = ['message_id' => 7, 'mailbox_id' => 2];
		$plan = (new MoveMessagePreview($context))->plan($args, 'alice');
		$result = (new MoveMessageHandler($context, new MailMoveCache($this->mail, $container)))
			->handle($args + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
		$receipt = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertTrue($receipt['moved']);
		self::assertCount(1, $this->mail->moved);
		$cached = $this->mail->messages[7];
		self::assertSame($outcome === 'mapped' ? 1000 : 17, $cached['uid']);
		self::assertSame($outcome === 'mapped' ? 2 : 1, $cached['mailboxId']);
		if (in_array($outcome, ['mapped', 'known'], true)) {
			self::assertArrayNotHasKey('notes', $receipt);
		} else {
			self::assertContains(MailMoveMessages::cacheBehind(), $receipt['notes']);
		}
		if ($this->mail->omitMoveUid) {
			self::assertNull($receipt['newUid']);
		}
		$source = [11, 'INBOX', \Horde_Imap_Client::SYNC_VANISHEDUIDS];
		$destination = [11, 'Archive', \Horde_Imap_Client::SYNC_NEWMSGSUIDS];
		self::assertSame(match ($outcome) {
			'known' => [$source, $destination],
			'uncached' => [$source],
			default => [],
		}, $sync);
	}

	/** @return iterable<string,array{string}> Flag readback outcomes. */
	public static function flagCases(): iterable {
		yield 'verified' => ['verified'];
		yield 'changed again' => ['diverged'];
		yield 'lost connection' => ['lost'];
	}

	/** @param string $outcome Post-STORE response. @return void Only verified flags are written to the Mail cache. */
	#[DataProvider('flagCases')]
	public function testFlagsVerifyAfterStoreBeforePersisting(string $outcome): void {
		$context = new FlagMessageContext(...$this->contextArguments());
		$args = ['message_id' => 7, 'seen' => true];
		$plan = (new SetFlagsPreview($context))->plan($args, 'alice');
		$this->mail->onFetch = function () use ($outcome): bool {
			if (!in_array('imap:store:+\\seen', $this->mail->imapCommands(), true)) {
				return true;
			}
			if ($outcome === 'diverged') {
				$this->mail->messages[7]['serverFlags'] = [];
			}
			return $outcome !== 'lost';
		};
		try {
			(new SetFlagsHandler($context))->handle($args + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
			self::assertSame('verified', $outcome);
		} catch (UncertainWriteFailure $failure) {
			self::assertNotSame('verified', $outcome);
			self::assertSame(MailFlagMessages::unavailable(), $failure->getMessage());
		}
		$journal = $this->mail->journal->getArrayCopy();
		self::assertSame(1, count(array_keys($journal, 'imap:store:+\\seen')));
		self::assertSame($outcome === 'verified' ? 1 : 0, count(array_keys($journal, 'MessageMapper::updateBulk')));
		self::assertSame([false, false], $this->mail->cachedClients);
		self::assertSame($outcome === 'verified', $this->mail->messages[7]['seen']);
		self::assertFalse($this->mail->messages[7]['flagged']);
	}

	/** @return void The native mapper persists a cleared flag as well as a set flag. */
	public function testFlagsPersistClearedFlag(): void {
		$this->mail->messages[7]['seen'] = true;
		$this->mail->messages[7]['serverFlags'] = ['\\seen'];
		$context = new FlagMessageContext(...$this->contextArguments());
		$args = ['message_id' => 7, 'seen' => false];
		$plan = (new SetFlagsPreview($context))->plan($args, 'alice');
		(new SetFlagsHandler($context))->handle($args + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
		self::assertContains('imap:store:-\\seen', $this->mail->imapCommands());
		self::assertFalse($this->mail->messages[7]['seen']);
	}

	/** @return array{object,object,object,object} Native doubles for the account, source, message and destination. */
	private function objects(): array {
		$manager = $this->mail->mailManager('alice');
		return [$this->mail->accountService('alice')->find('alice', 11), $manager->getMailbox('alice', 1),
			$manager->getMessage('alice', 7), $manager->getMailbox('alice', 2)];
	}

	/** @return array Arguments shared by the move and flags contexts. */
	private function contextArguments(): array {
		$config = $this->createStub(IConfig::class);
		$config->method('getUserValue')->willReturn('UTC');
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		return [$this->mail, new MailGateway($this->mail), new MailMessageGateway($this->mail), new UserTimezone($config),
			FakeMailLinks::create($this), new PlanState($config), $policy, $this->createStub(IEventDispatcher::class)];
	}
}
