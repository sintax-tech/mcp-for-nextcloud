<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Modules\Mail\Tagging\{MailTagSelection, MailTagPlan, SetTagsPreview, SetTagsHandler};
use OCA\Mcp\Modules\Mail\Integration\{MailServices, MailTagGateway, MailGateway, MailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\MailTagMessages;
use OCA\Mcp\Modules\Mail\Reading\ListTagsHandler;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Db/TagMapper.php';

/** Native tag effects, state binding and failure receipts, without an IMAP implementation in MCP. */
final class MailTagFlowTest extends TestCase {
	/** The already tested message/account boundary. */
	private FakeMailMessageApp $app;
	/** @var array<int,object> Actor's native tags. */
	private array $catalog = [];
	/** @var list<int> Current native Message-ID links. */
	private array $linked = [];
	/** @var list<array{int,bool}> Native attempts. */
	private array $attempts = [];
	/** Simulates a transport failure after the native mutation. */
	private bool $fail = false;
	/** Native read failure after an attempt. */
	private bool $readFails = false;
	/** Scoped selection shared by preview and confirmation. */
	private MailTagSelection $selection;
	/** Bound approval. */
	private MailTagPlan $plans;
	/** Native gateway. */
	private MailTagGateway $gateway;

	/** @return void Two own tags, one own message, another actor's message. */
	protected function setUp(): void {
		$this->app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')->withAccount(22, 'bob', 'Bob', 'bob@example.com');
		$this->app->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withFolder(22, ['id' => 9, 'name' => 'INBOX']);
		$this->app->withMessage(1, ['id' => 7, 'subject' => 'Budget'])->withMessage(9, ['id' => 99]);
		foreach ([1 => 'Work', 2 => 'Later'] as $id => $name) {
			$this->catalog[$id] = new RecordingDouble('Tag', ['getId' => static fn () => $id, 'getDisplayName' => static fn () => $name, 'getImapLabel' => static fn () => '$label' . $id, 'getColor' => static fn () => '#aabbcc'], $this->app->journal);
		}
		$mapper = new RecordingDouble('TagMapper', [
			'getAllTagsForUser' => fn (string $uid) => $uid === 'alice' ? array_values($this->catalog) : [],
			'getTagForUser' => fn (int $id, string $uid) => $this->catalog[$id],
			'getAllTagsForMessages' => function (array $messages, string $uid): array {
				if ($this->readFails && $this->attempts !== []) { throw new \RuntimeException('private read error'); }
				return [(string)$messages[0]->getMessageId() => array_map(fn (int $id) => $this->catalog[$id], $this->linked)];
			},
		], $this->app->journal);
		$manager = new RecordingDouble('MailManager', ['isPermflagsEnabled' => static fn (): bool => false, 'tagMessagesWithClient' => function (object $client, object $account, object $folder, array $messages, object $tag, bool $add): void {
			$mailbox = $folder->getName(); $message = $messages[0];
			self::assertSame([11, 'INBOX', 7], [(int)$account->getId(), $mailbox, (int)$message->getId()]);
			$id = $tag->getId();
			$this->attempts[] = [$id, $add];
			$this->linked = $add ? array_values(array_unique([...$this->linked, $id])) : array_values(array_diff($this->linked, [$id]));
			if ($this->fail) { throw new \RuntimeException('secret server text'); }
		}], $this->app->journal);
		$services = $this->createStub(MailServices::class);
		$services->method('versionProfile')->willReturn($this->app->versionProfile());
		$services->method('isEnabledFor')->willReturn(true);
		$container = $this->createStub(\Psr\Container\ContainerInterface::class);
		$container->method('get')->willReturn($mapper);
		$services->method('mailManager')->willReturn($manager);
		$services->method('clientFactory')->willReturn($this->app->clientFactory('alice'));
		$this->gateway = new MailTagGateway($services, $container, new \OCA\Mcp\Modules\Mail\Integration\MailTagSession($services));
		$this->selection = new MailTagSelection(new MailMessageLocator(new MailGateway($this->app), new MailMessageGateway($this->app)), $this->gateway);
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$this->plans = new MailTagPlan(new PlanState($config));
	}

	/** @return void Preview has no writes; read-back receipt contains the native state and both limitations. */
	public function testPreviewAndNativeReadBackWithExplicitAddAndRemove(): void {
		$this->linked = [1];
		$args = ['message_id' => 7, 'add' => [2], 'remove' => [1]];
		$plan = $this->preview($args);
		self::assertSame([1], array_column($plan['before'], 'id'));
		self::assertSame([2], array_column($plan['after'], 'id'));
		self::assertSame([], $this->attempts);
		self::assertSame(MailTagMessages::copies(), $plan['warnings'][0]['message']);
		$done = $this->confirm($args, $plan);
		self::assertSame([[1, false], [2, true]], $this->attempts);
		self::assertSame('verified', $done['outcome']);
		self::assertTrue($done['untrustedMailData']);
		self::assertSame([2], array_column($done['tags'], 'id'));
		self::assertContains(MailTagMessages::localOnly(), $done['notes']);
		self::assertSame('unsupported', $done['imapKeywords']);
		self::assertContains(MailTagMessages::copies(), $done['notes']);
		self::assertSame(['imap:status', 'imap:select', 'imap:status(selected)', 'imap:fetch:envelope', 'imap:logout'], $this->app->imapCommands(), 'one checked native selection; this native double applies only local tags, so the receipt never claims keyword visibility');
	}

	/** @return iterable<string,array{string}> Server and cache identities that cannot admit a tag mutation. */
	public static function changedIdentities(): iterable {
		foreach (['server generation', 'selected generation', 'envelope', 'vanished', 'cache generation'] as $case) { yield $case => [$case]; }
	}

	/** @param string $case Changed identity. @return void Every preflight refusal happens before the native tag writer. */
	#[DataProvider('changedIdentities')]
	public function testChangedServerIdentityRefusesBeforeAnyNativeTagAttempt(string $case): void {
		$args = ['message_id' => 7, 'add' => [1]];
		match ($case) {
			'server generation' => $this->app->uidValidity['INBOX'] = '8',
			'selected generation' => $this->app->uidValidityOnOpen['INBOX'] = '8',
			'envelope' => $this->app->messages[7]['serverMessageId'] = '<other@example.com>',
			'vanished' => $this->app->messages[7]['onServer'] = false,
			'cache generation' => $this->app->folders[1]['newToken'] = null,
		};
		$plan = $this->preview($args);
		try { $this->confirm($args, $plan); self::fail('identity must be checked'); }
		catch (ToolFailure $error) { self::assertSame([], $this->attempts); }
	}

	/** @return void Idempotent requested state avoids a native mutation. */
	public function testAlreadyAppliedTagsDoNotWriteAgain(): void {
		$this->linked = [1];
		$args = ['message_id' => 7, 'add' => [1], 'remove' => [2]];
		$answer = $this->confirm($args, $this->preview($args));
		self::assertSame(['verified', false], [$answer['outcome'], $answer['changed']]);
		self::assertSame([], $this->attempts);
	}

	/** @return void Native partial failure is read back once and never retried, even if state matches. */
	public function testUncertainMutationDoesNotRetryAndReadsBack(): void {
		$this->fail = true;
		$args = ['message_id' => 7, 'add' => [1, 2]];
		$done = $this->confirm($args, $this->preview($args));
		self::assertSame([[1, true]], $this->attempts);
		self::assertSame('uncertain', $done['outcome']);
		self::assertSame([1], array_column($done['tags'], 'id'));
		self::assertStringNotContainsString('secret', json_encode($done));
		self::assertContains(MailTagMessages::uncertain(), $done['notes']);
		self::assertNotContains(MailTagMessages::local(), $done['notes'], 'an uncertain result never claims tags were applied');
	}

	/** @return void Unavailable read-back never claims success. */
	public function testReadBackFailureReturnsAnUncertainReceipt(): void {
		$args = ['message_id' => 7, 'add' => [1]];
		$plan = $this->preview($args);
		$this->readFails = true;
		$done = $this->confirm($args, $plan);
		self::assertNull($done['tags']);
		self::assertSame('uncertain', $done['outcome']);
		self::assertSame([[1, true]], $this->attempts);
	}

	/** @return void Concurrent links or tag catalogue changes require a new plan. */
	public function testChangedTagsInvalidateThePlanBeforeAnyWrite(): void {
		$args = ['message_id' => 7, 'add' => [2]];
		$plan = $this->preview($args);
		$this->linked = [1];
		try { $this->confirm($args, $plan); self::fail('changed plan'); }
		catch (PlanChanged $changed) { self::assertSame([1], array_column($changed->plan['before'], 'id')); }
		self::assertSame([], $this->attempts);
	}

	/** @return void Missing Message-ID and tags outside the catalogue are rejected before preview. */
	public function testNoMessageIdRefusesBeforeThePlan(): void {
		$this->app->withMessage(1, ['id' => 7, 'messageId' => null]);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailTagMessages::missingId());
		$this->preview(['message_id' => 7, 'add' => [1]]);
	}

	/** @return void Another actor's tag cannot be assigned or removed. */
	public function testUnknownTagNeverCreatesOne(): void {
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(MailTagMessages::notFound());
		$this->preview(['message_id' => 7, 'add' => [999]]);
	}

	/** @return void Foreign and absent messages have the same envelope before any catalogue access. */
	public function testForeignAndMissingMessagesAreIndistinguishable(): void {
		$failures = [];
		foreach ([99, 999] as $id) {
			try { $this->preview(['message_id' => $id, 'add' => [1]]); self::fail('missing'); }
			catch (ToolFailure $e) { $failures[] = $e->getMessage(); }
		}
		self::assertSame($failures[0], $failures[1]);
		self::assertSame([], $this->attempts);
	}

	/** @return void Account admission happens before the user-wide tag read. */
	public function testListTagsAdmitsTheAccountAndUsesTheUserCatalogue(): void {
		$reader = new ListTagsHandler(new MailGateway($this->app), $this->gateway);
		$list = json_decode($reader->handle(['account_id' => 11], 'alice')['content'][0]['text'], true);
		self::assertSame([1, 2], array_column($list['tags'], 'id'));
		$failures = [];
		foreach ([22, 999] as $id) {
			try { $reader->handle(['account_id' => $id], 'alice'); self::fail('missing'); }
			catch (ToolFailure $e) { $failures[] = $e->getMessage(); }
		}
		self::assertSame($failures[0], $failures[1]);
	}

	/** @param array<string,mixed> $args Request. @return array<string,mixed> Preview. */
	private function preview(array $args): array { return (new SetTagsPreview($this->selection, $this->plans))->plan($args, 'alice'); }
	/** @param array<string,mixed> $args Request. @param array<string,mixed> $plan Approved preview. @return array<string,mixed> Decoded receipt. */
	private function confirm(array $args, array $plan): array {
		$result = (new SetTagsHandler($this->selection, $this->plans, $this->gateway))->handle($args + [PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
		return json_decode($result['content'][0]['text'], true);
	}
}
