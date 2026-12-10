<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Notifications\Integration\McpNotifier;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsDelivery;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\Presentation\NotificationsPlanRenderer;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;
use OCA\Mcp\Modules\Notifications\Sending\InstanceLink;
use OCA\Mcp\Modules\Notifications\Sending\SendAdmission;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationHandler;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * notifications_send: the plan is inert, the confirmed call sends one notification to the actor only and reads it back,
 * plain text and instance links only, every refusal before any effect, and an unconfirmed result is never retried.
 */
final class SendNotificationTest extends TestCase {
	private SendInbox $inbox;
	private bool $appEnabled = true;
	private ?string $impersonator = null;
	private string $signedIn = 'alice';
	private bool $granted = true;
	/** @var array<string,mixed> system configuration */
	private array $system = ['trusted_domains' => ['cloud.example.com', 'cloud.example.com:8443', '*.example.org'], 'overwrite.cli.url' => 'https://cloud.example.com/nc'];
	/** @var \Closure(INotification):void|null replaces the native dispatch */
	private ?\Closure $dispatch = null;
	private bool $readBackFails = false;

	protected function setUp(): void {
		if (!class_exists(\OC\Notification\Notification::class, false)) {
			require __DIR__ . '/../../../fixtures/notifications-native/35/Notification.php';
			require __DIR__ . '/../../../fixtures/notifications-native/35/Action.php';
		}
		$this->inbox = new SendInbox();
	}

	/** The plan names the actor as the only recipient and the exact text, and sends nothing. */
	public function testPlanIsInertAndNamesOnlyTheActor(): void {
		$plan = $this->tool()->preview(['subject' => 'Nightly batch done', 'message' => "3 items\nneed review", 'link' => '/apps/files/'], new ToolContext('alice'));
		self::assertSame('alice', $plan['recipient']);
		self::assertSame('Nightly batch done', $plan['subject']);
		self::assertSame("3 items\nneed review", $plan['body']);
		self::assertSame(SendingMessages::planMessage(), $plan['message']);
		self::assertSame('https://cloud.example.com/nc/apps/files/', $plan['link']);
		self::assertSame('MCP for Cloud', $plan['from']);
		self::assertSame([], $this->inbox->rows);
		self::assertSame(0, $this->inbox->dispatches);
		$body = (new NotificationsPlanRenderer())->render('notifications_send', $plan);
		self::assertStringContainsString('MCP for Cloud: Nightly batch done', (string)$body);
		self::assertStringContainsString('**alice**', (string)$body);
		self::assertStringContainsString('Dismissing this notification from your list later cannot recall what was already delivered.', (string)$body);
		self::assertStringContainsString('Push delivery depends on the device and Nextcloud push settings.', (string)$body);
	}

	/** The plan keeps model text inert as Markdown. */
	public function testPlanEscapesTheSubject(): void {
		$plan = $this->tool()->preview(['subject' => '**[click](https://evil.example)** # done'], new ToolContext('alice'));
		$body = (string)(new NotificationsPlanRenderer())->render('notifications_send', $plan);
		self::assertStringNotContainsString('[click](', $body);
		self::assertStringContainsString('\\*\\*\\[click\\]', $body);
	}

	/** The confirmed call stores one notification of the app mcp for the actor and reads it back. */
	public function testConfirmedSendStoresOneNotificationForTheActorAndReadsItBack(): void {
		$receipt = $this->receipt(['subject' => 'Done', 'message' => 'All good', 'link' => 'https://cloud.example.com/nc/apps/files/?dir=/x', 'confirm' => true]);
		self::assertSame('sent', $receipt['outcome']);
		self::assertSame(1, $receipt['id']);
		self::assertSame(1, $this->inbox->dispatches);
		$row = $this->inbox->rows[1];
		self::assertSame(['mcp', 'alice', 'agent_message', ['subject' => 'Done'], 'agent_message', ['message' => 'All good'], 'https://cloud.example.com/nc/apps/files/?dir=/x', 'agent_message'],
			[$row->getApp(), $row->getUser(), $row->getSubject(), $row->getSubjectParameters(), $row->getMessage(), $row->getMessageParameters(), $row->getLink(), $row->getObjectType()]);
		self::assertSame(32, strlen($row->getObjectId()));
	}

	/** Without message and link the notification carries the subject only. */
	public function testSubjectOnly(): void {
		$receipt = $this->receipt(['subject' => 'Ping', 'confirm' => true]);
		self::assertSame('sent', $receipt['outcome']);
		self::assertSame(['', '', null, null], [$this->inbox->rows[1]->getMessage(), $this->inbox->rows[1]->getLink(), $receipt['message'], $receipt['link']]);
	}

	/** There is no recipient parameter: any other argument is refused, and the schema offers none. */
	public function testNoRecipientCanBeChosen(): void {
		$schema = SendNotification::definition()->toArray()['inputSchema'];
		self::assertSame(['subject', 'message', 'link'], array_keys($schema['properties']));
		self::assertFalse($schema['additionalProperties']);
		foreach (['user', 'to', 'recipient', 'uid'] as $key) {
			$out = $this->tool()->execute(['subject' => 'x', $key => 'bob', 'confirm' => true], new ToolContext('alice'));
			self::assertTrue($out['isError'] ?? false, $key);
		}
		self::assertSame(0, $this->inbox->dispatches);
	}

	/** @return iterable<string,array{array<string,mixed>,string}> refused arguments and their refusal */
	public static function refusedArguments(): iterable {
		yield 'empty subject' => [['subject' => '  '], SendingMessages::badSubject(255)];
		yield 'long subject' => [['subject' => str_repeat('a', 256)], SendingMessages::badSubject(255)];
		yield 'two-line subject' => [['subject' => "a\nb"], SendingMessages::badSubject(255)];
		yield 'html subject' => [['subject' => '<b>x</b>'], SendingMessages::notPlainText()];
		yield 'entity subject' => [['subject' => 'a &amp; b'], SendingMessages::notPlainText()];
		yield 'bidi override' => [['subject' => "abc\u{202E}def"], SendingMessages::notPlainText()];
		yield 'long message' => [['subject' => 'x', 'message' => str_repeat('a', 4001)], SendingMessages::badMessage(4000)];
		yield 'script message' => [['subject' => 'x', 'message' => '<script>alert(1)</script>'], SendingMessages::notPlainText()];
		yield 'control message' => [['subject' => 'x', 'message' => "a\x07b"], SendingMessages::notPlainText()];
		foreach (self::unicodeControlArguments() as $name => [$arguments]) {
			yield $name => [$arguments, SendingMessages::notPlainText()];
		}
		yield 'invalid utf8' => [['subject' => "a\xC3"], SendingMessages::notPlainText()];
		yield 'foreign link' => [['subject' => 'x', 'link' => 'https://evil.example/'], SendingMessages::foreignLink()];
		yield 'protocol relative' => [['subject' => 'x', 'link' => '//evil.example/'], SendingMessages::foreignLink()];
		yield 'javascript' => [['subject' => 'x', 'link' => 'javascript:alert(1)'], SendingMessages::foreignLink()];
		yield 'user info' => [['subject' => 'x', 'link' => 'https://cloud.example.com@evil.example/nc/'], SendingMessages::foreignLink()];
		yield 'userinfo own host' => [['subject' => 'x', 'link' => 'https://u:p@cloud.example.com/nc/'], SendingMessages::foreignLink()];
		yield 'wildcard domain' => [['subject' => 'x', 'link' => 'https://a.example.org/nc/'], SendingMessages::foreignLink()];
		yield 'other port' => [['subject' => 'x', 'link' => 'https://cloud.example.com:9000/nc/'], SendingMessages::foreignLink()];
		yield 'outside webroot' => [['subject' => 'x', 'link' => 'https://cloud.example.com/other/'], SendingMessages::foreignLink()];
		yield 'ftp' => [['subject' => 'x', 'link' => 'ftp://cloud.example.com/nc/'], SendingMessages::foreignLink()];
		yield 'space' => [['subject' => 'x', 'link' => 'https://cloud.example.com/nc/a b'], SendingMessages::foreignLink()];
		yield 'not a string' => [['subject' => 'x', 'link' => 5], SendingMessages::foreignLink()];
		foreach (['dot-dot' => '/nc/../outside', 'encoded dot-dot' => '/nc/%2e%2e/outside', 'upper encoded dot-dot' => '/nc/%2E%2E/outside',
			'double encoded dot-dot' => '/nc/%252e%252e/outside', 'mixed dot-dot' => '/nc/.%2e/outside', 'single dot' => '/nc/./x',
			'encoded single dot' => '/nc/%2e/x', 'backslash' => '/nc/..\\outside', 'encoded backslash' => '/nc/%5c..%5coutside',
			'encoded slash' => '/nc/a%2f..%2f..%2foutside', 'double encoded slash' => '/nc/a%252f..', 'encoded control' => '/nc/a%0ab',
			'sibling webroot' => '/nc2/apps/files/', 'trailing dot-dot' => '/nc/apps/..', 'webroot dot-dot' => '/nc/..'] as $name => $path) {
			yield 'absolute ' . $name => [['subject' => 'x', 'link' => 'https://cloud.example.com' . $path], SendingMessages::foreignLink()];
		}
		foreach (['dot-dot' => '/../outside', 'encoded dot-dot' => '/%2e%2e/outside', 'backslash' => '/..\\outside',
			'encoded slash' => '/a%2f..%2f..%2foutside', 'nested dot-dot' => '/apps/../../outside'] as $name => $path) {
			yield 'relative ' . $name => [['subject' => 'x', 'link' => $path], SendingMessages::foreignLink()];
		}
	}

	/** @param array<string,mixed> $arguments refused arguments @param string $refusal the expected text */
	#[DataProvider('refusedArguments')]
	public function testRefusedArgumentsAnswerBeforeAnyEffect(array $arguments, string $refusal): void {
		foreach ([false, true] as $confirm) {
			$tool = $this->tool();
			$out = $confirm ? $tool->execute($arguments + ['confirm' => true], new ToolContext('alice')) : $tool->preview($arguments, new ToolContext('alice'));
			self::assertSame(['content' => [['type' => 'text', 'text' => $refusal]], 'isError' => true], $out);
		}
		self::assertSame(0, $this->inbox->dispatches);
	}

	/** @return iterable<string,array{array{subject:string,message:string}}> C1 and directional marks in both fields */
	public static function unicodeControlArguments(): iterable {
		foreach ([...range(0x80, 0x9F), 0x061C, 0x200E, 0x200F] as $codePoint) {
			$name = sprintf('U+%04X', $codePoint);
			$text = 'before' . mb_chr($codePoint, 'UTF-8') . 'after';
			yield $name . ' in subject' => [['subject' => $text, 'message' => 'Body']];
			yield $name . ' in message' => [['subject' => 'Title', 'message' => $text]];
		}
	}

	/** @param array{subject:string,message:string} $arguments text injected into a stored notification */
	#[DataProvider('unicodeControlArguments')]
	public function testNotifierRefusesStoredUnicodeControls(array $arguments): void {
		$notification = $this->notification();
		$notification->setApp(McpNotifier::APP)
			->setSubject(McpNotifier::SUBJECT, ['subject' => $arguments['subject']])
			->setMessage(McpNotifier::SUBJECT, ['message' => $arguments['message']]);
		$this->expectException(\OCP\Notification\UnknownNotificationException::class);
		$this->notifier()->prepare($notification, 'en');
	}

	/** @return iterable<string,array{string,string}> accepted links and the URL stored */
	public static function acceptedLinks(): iterable {
		yield 'absolute' => ['https://cloud.example.com/nc/apps/deck/', 'https://cloud.example.com/nc/apps/deck/'];
		yield 'configured port' => ['https://cloud.example.com:8443/nc/x', 'https://cloud.example.com:8443/nc/x'];
		yield 'path' => ['/apps/files/?dir=/a', 'https://cloud.example.com/nc/apps/files/?dir=/a'];
		yield 'path with webroot' => ['/nc/apps/files/', 'https://cloud.example.com/nc/apps/files/'];
		yield 'upper-case host' => ['https://CLOUD.example.com/nc/', 'https://cloud.example.com/nc/'];
		yield 'explicit default port' => ['https://cloud.example.com:443/nc/', 'https://cloud.example.com:443/nc/'];
		yield 'upper-case scheme and host' => ['HTTPS://CLOUD.Example.COM/nc/apps/files/?dir=/A', 'https://cloud.example.com/nc/apps/files/?dir=/A'];
		yield 'webroot itself' => ['https://cloud.example.com/nc', 'https://cloud.example.com/nc'];
		yield 'encoded name' => ['https://cloud.example.com/nc/apps/files/?dir=%2Fa%20b#f', 'https://cloud.example.com/nc/apps/files/?dir=%2Fa%20b#f'];
		yield 'dots inside a name' => ['https://cloud.example.com/nc/remote.php/dav/files/a..b.txt', 'https://cloud.example.com/nc/remote.php/dav/files/a..b.txt'];
	}

	/** @param string $link given link @param string $stored the absolute URL kept */
	#[DataProvider('acceptedLinks')]
	public function testInstanceLinksAreAccepted(string $link, string $stored): void {
		self::assertSame($stored, $this->receipt(['subject' => 'x', 'link' => $link, 'confirm' => true])['link']);
	}

	/** Without overwrite.cli.url the URL generator makes a path absolute, and the result is still checked. */
	public function testPathWithoutCliUrlUsesTheGenerator(): void {
		$this->system = ['trusted_domains' => ['cloud.example.com']];
		self::assertSame('https://cloud.example.com/apps/files/', $this->receipt(['subject' => 'x', 'link' => '/apps/files/', 'confirm' => true])['link']);
		$this->system = ['trusted_domains' => ['other.example.com']];
		$out = $this->tool()->execute(['subject' => 'x', 'link' => '/apps/files/', 'confirm' => true], new ToolContext('alice'));
		self::assertSame(SendingMessages::foreignLink(), $out['content'][0]['text']);
	}

	/** @return iterable<string,array{string,string}> admission state and its refusal */
	public static function refusedSessions(): iterable {
		$unavailable = 'Sending notifications requires an enabled Notifications app with a compatible native API.';
		yield 'app disabled' => ['app', $unavailable];
		yield 'incompatible native API' => ['incompatible', $unavailable];
		yield 'impersonating' => ['impersonating', SendingMessages::impersonating()];
		yield 'other account' => ['other', SendingMessages::otherAccount()];
		yield 'no grant' => ['grant', SendingMessages::notGranted()];
	}

	/** @param string $state what refuses @param string $refusal the expected text */
	#[DataProvider('refusedSessions')]
	public function testAdmissionRefusesBeforeThePlanAndTheEffect(string $state, string $refusal): void {
		$incompatible = new class {
			/** @return array{} an incompatible signature without the required notification argument */
			public function get(): array {
				return [];
			}
		};
		match ($state) {
			'app' => $this->appEnabled = false,
			'incompatible' => null,
			'impersonating' => $this->impersonator = 'admin',
			'other' => $this->signedIn = 'bob',
			'grant' => $this->granted = false,
		};
		$tool = $this->tool($state === 'incompatible' ? $incompatible::class : SendHandlerStub::class);
		foreach (['preview', 'execute'] as $method) {
			try {
				$tool->$method(['subject' => 'x', 'confirm' => true], new ToolContext('alice'));
				self::fail($method . ' was admitted');
			} catch (ToolFailure $failure) {
				self::assertSame($refusal, $failure->getMessage());
			}
		}
		self::assertSame(0, $this->inbox->dispatches);
	}

	/** A dispatch that fails and stores nothing is not sent; it is never tried again. */
	public function testFailedDispatchIsNotSentAndNotRetried(): void {
		$this->dispatch = static function (): void {
			throw new \InvalidArgumentException('invalid');
		};
		$receipt = $this->receipt(['subject' => 'x', 'confirm' => true]);
		self::assertSame(['not_sent', null, SendingMessages::notSent()], [$receipt['outcome'], $receipt['id'], $receipt['detail']]);
		self::assertSame(1, $this->inbox->dispatches);
	}

	/** A dispatch that throws after storing is confirmed by the read-back. */
	public function testThrowingDispatchThatStoredIsConfirmedByTheReadBack(): void {
		$this->dispatch = function (INotification $notification): void {
			$this->inbox->store($notification);
			throw new \RuntimeException('push failed');
		};
		self::assertSame('sent', $this->receipt(['subject' => 'x', 'confirm' => true])['outcome']);
		self::assertSame(1, $this->inbox->dispatches);
	}

	/** A dispatch whose row cannot be read back, or a failing read-back, is uncertain and not retried. */
	public function testUnconfirmedDispatchIsUncertain(): void {
		$this->dispatch = static function (): void {
		};
		self::assertSame(['uncertain', SendingMessages::uncertain()], array_values(array_intersect_key($this->receipt(['subject' => 'x', 'confirm' => true]), ['outcome' => 0, 'detail' => 0])));
		$this->dispatch = null;
		$this->readBackFails = true;
		self::assertSame('uncertain', $this->receipt(['subject' => 'y', 'confirm' => true])['outcome']);
		self::assertSame(2, $this->inbox->dispatches);
	}

	/** The notifier shows only our plain text, prefixed with the product, and leaves every other notification alone. */
	public function testNotifierRendersPlainTextAndIgnoresOthers(): void {
		$notifier = $this->notifier();
		self::assertSame(['mcp', 'MCP for Cloud'], [$notifier->getID(), $notifier->getName()]);
		$subject = 'مرحبا שלום 👩‍💻';
		$message = "Línea 1\tمرحبا\r\nשלום 👩‍💻\nLínea 3";
		$this->receipt(['subject' => $subject, 'message' => $message, 'link' => '/apps/files/', 'confirm' => true]);
		$prepared = $notifier->prepare($this->inbox->rows[1], 'pt_BR');
		self::assertSame('MCP for Cloud: ' . $subject, $prepared->getParsedSubject());
		self::assertSame($message, $prepared->getParsedMessage());
		self::assertSame('https://cloud.example.com/nc/apps/mcp/img/app-dark.svg', $prepared->getIcon());
		self::assertSame('', $prepared->getRichSubject());
		$other = $this->notification();
		$other->setApp('files_sharing')->setSubject('agent_message', ['subject' => 'x']);
		$tampered = $this->notification();
		$tampered->setApp('mcp')->setSubject('agent_message', ['subject' => '<img src=x onerror=alert(1)>']);
		$foreignSubject = $this->notification();
		$foreignSubject->setApp('mcp')->setSubject('other', ['subject' => 'x']);
		foreach ([$other, $tampered, $foreignSubject] as $notification) {
			try {
				$notifier->prepare($notification, 'en');
				self::fail('prepared a notification that is not ours or not plain');
			} catch (\OCP\Notification\UnknownNotificationException) {
				self::assertSame('', $notification->getParsedSubject());
			}
		}
	}

	/**
	 * @param array<string,mixed> $arguments confirmed arguments
	 * @return array<string,mixed> the decoded receipt
	 */
	private function receipt(array $arguments): array {
		$out = $this->tool()->execute($arguments, new ToolContext('alice'));
		self::assertArrayNotHasKey('isError', $out, json_encode($out));
		return json_decode($out['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}

	/**
	 * @param class-string $handler native handler shape to check during admission
	 * @return SendNotification the tool over the fake native side
	 */
	private function tool(string $handler = SendHandlerStub::class): SendNotification {
		$input = new SendNotificationInput(new InstanceLink($this->config(), $this->urls()));
		$admission = new SendAdmission($this->apps(), new NotificationsSurface($handler), $this->session(), $this->policy());
		$delivery = new NotificationsDelivery($this->manager(), $this->time(), $this->container());
		return new SendNotification(new SendNotificationHandler($input, $admission, $delivery), new SendNotificationPreview($input, $admission));
	}

	/** @return McpNotifier the notifier with an English pass-through translator */
	private function notifier(): McpNotifier {
		$l = $this->createMock(\OCP\IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf($text, $params));
		$factory = $this->createMock(\OCP\L10N\IFactory::class);
		$factory->method('get')->willReturn($l);
		return new McpNotifier($factory, $this->urls());
	}

	/** @return IConfig the system values of this test */
	private function config(): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(fn (string $key, mixed $default = '') => $this->system[$key] ?? $default);
		$config->method('getSystemValueString')->willReturnCallback(fn (string $key, string $default = '') => (string)($this->system[$key] ?? $default));
		return $config;
	}

	/** @return IURLGenerator a generator rooted at https://cloud.example.com with the web root of overwrite.cli.url */
	private function urls(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getWebroot')->willReturnCallback(fn (): string => isset($this->system['overwrite.cli.url']) ? '/nc' : '');
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $url): string => 'https://cloud.example.com' . (isset($this->system['overwrite.cli.url']) ? '/nc' : '') . $url);
		$urls->method('imagePath')->willReturnCallback(static fn (string $app, string $file): string => '/apps/' . $app . '/img/' . $file);
		return $urls;
	}

	/** @return IAppManager Notifications enabled or not for the actor */
	private function apps(): IAppManager {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(fn (string $app): bool => $app === 'notifications' && $this->appEnabled);
		return $apps;
	}

	/** @return IUserSession the signed-in account and impersonation of this test */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($this->signedIn);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$session->method('getImpersonatingUserID')->willReturn($this->impersonator);
		return $session;
	}

	/** @return \OCA\Mcp\Access\Grants\GrantPolicy alice holds notifications.send when granted */
	private function policy(): \OCA\Mcp\Access\Grants\GrantPolicy {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'notifications', 'send', $this->granted);
		return $policy;
	}

	/** @return IManager the OCP factory and dispatch over the in-memory inbox */
	private function manager(): IManager {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(fn (): INotification => $this->notification());
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->inbox->dispatches++;
			if ($this->dispatch !== null) {
				($this->dispatch)($notification);
				return;
			}
			if (!$notification->isValid()) {
				throw new \OCP\Notification\IncompleteNotificationException('invalid');
			}
			$this->inbox->store($notification);
		});
		return $manager;
	}

	/** @return ITimeFactory a fixed clock */
	private function time(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime('2027-01-15 08:00:00', new \DateTimeZone('UTC')));
		return $time;
	}

	/** @return ContainerInterface the native Handler stub of the read-back */
	private function container(): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(fn (string $id): object => $id === NotificationsSurface::HANDLER
			? new SendHandlerStub($this->inbox, $this->readBackFails) : throw new \LogicException($id));
		return $container;
	}

	/** @return \OC\Notification\Notification a native notification of the pinned source */
	private function notification(): \OC\Notification\Notification {
		return new \OC\Notification\Notification($this->createMock(\OCP\RichObjectStrings\IValidator::class), $this->createMock(\OCP\RichObjectStrings\IRichTextFormatter::class));
	}
}
