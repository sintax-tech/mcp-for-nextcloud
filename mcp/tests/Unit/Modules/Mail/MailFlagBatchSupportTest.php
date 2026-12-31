<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Integration\{MailFlagBatchSupport, MailFlagEvent};
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/** The tool of a list of messages is there only while the installed Mail app has every call it makes; the inspector says why it is not. */
final class MailFlagBatchSupportTest extends TestCase {
	private const REASON = ['code' => 'mail_flags_batch_api', 'operations' => [], 'tools' => ['mail_set_flags_batch']];

	/** @return void any missing class or call closes the tool and gives the reason */
	public function testEveryNativeCallIsNeeded(): void {
		$asked = [];
		$all = new MailFlagBatchSupport($this->apps(true), static function (string $class, ?string $method) use (&$asked): bool {
			$asked[] = $class . '::' . $method;
			return true;
		});
		$this->assertSame([MailFlagBatchSupport::KEY], $all->keys());
		$this->assertTrue($all->supports(MailFlagBatchSupport::KEY));
		$this->assertFalse($all->supports('mail.other'));
		$this->assertContains('OCA\\Mail\\IMAP\\MessageMapper::removeFlag', $asked);
		$this->assertContains('Horde_Imap_Client_Fetch_Query::flags', $asked);
		$this->assertContains('Horde_Imap_Client_Socket::search', $asked);
		$this->assertContains('Horde_Imap_Client_Search_Query::ids', $asked);
		$this->assertContains('OCA\\Mail\\Events\\MessageFlaggedEvent::__construct', $asked);
		$this->assertCount(18, $asked);
		foreach ($asked as $missing) {
			$support = new MailFlagBatchSupport($this->apps(true), static fn (string $class, ?string $method): bool => $class . '::' . $method !== $missing);
			$this->assertFalse($support->supports(MailFlagBatchSupport::KEY), $missing);
			$this->assertSame(self::REASON, $support->capabilityReason());
		}
		$this->assertNull($all->capabilityReason());
	}

	/** @return void without the Mail app the tool is off, and the app itself is the reason */
	public function testAMailAppThatIsOffIsNotAMissingCall(): void {
		$support = new MailFlagBatchSupport($this->apps(false), static fn (): bool => true);
		$this->assertFalse($support->supports(MailFlagBatchSupport::KEY));
		$this->assertNull($support->capabilityReason());
	}

	/** @return void the real lookup needs the class, a public method and the parameters in order, without required extras */
	public function testTheRealLookupChecksTheShape(): void {
		$has = (new \ReflectionClass(MailFlagBatchSupport::class))->getMethod('has');
		$sample = new class {
			public function fits(int $uid, int $id, bool $extra = false): void {}
			public function needsMore(int $uid, int $id, bool $extra): void {}
			private function hidden(int $uid, int $id): void {}
		};
		$this->assertTrue($has->invoke(null, $sample::class, null, []));
		$this->assertFalse($has->invoke(null, 'OCA\\Mail\\Nowhere', null, []));
		$this->assertFalse($has->invoke(null, 'OCA\\Mail\\Nowhere', 'fits', []));
		$this->assertTrue($has->invoke(null, $sample::class, 'fits', ['uid', 'id']));
		foreach (['needsMore', 'hidden', 'missing'] as $method) {
			$this->assertFalse($has->invoke(null, $sample::class, $method, ['uid', 'id']), $method);
		}
		$this->assertFalse($has->invoke(null, $sample::class, 'fits', ['id', 'uid']));
	}

	/**
	 * The event's constructor is compared whole, by its code and never by the version of Mail: both recorded shapes keep the tool, any other closes it.
	 *
	 * @return void
	 */
	public function testOnlyTheRecordedEventConstructorsFit(): void {
		$build = static function (string $name, string $parameters): string {
			eval('namespace OCA\Mcp\Tests\Unit\Modules\Mail\Shapes; final class ' . $name . ' { public function __construct(' . $parameters . ') {} }');
			return 'OCA\\Mcp\\Tests\\Unit\\Modules\\Mail\\Shapes\\' . $name;
		};
		$has = (new \ReflectionClass(MailFlagBatchSupport::class))->getMethod('has');
		$head = '\OCA\Mail\Account $account, \OCA\Mail\Db\Mailbox $mailbox, ';
		foreach (['Uid' => 'int $uid', 'Message' => '\OCA\Mail\Db\Message $message'] as $name => $third) {
			$this->assertTrue($has->invoke(null, $build($name, $head . $third . ', string $flag, bool $set'), '__construct', []), $name);
		}
		$others = ['Text' => $head . 'string $uid, string $flag, bool $set', 'More' => $head . 'int $uid, string $flag, bool $set, int $actor',
			'Renamed' => $head . 'int $id, string $flag, bool $set', 'Swapped' => $head . 'int $uid, bool $set, string $flag', 'None' => ''];
		foreach ($others as $name => $parameters) {
			$this->assertFalse($has->invoke(null, $build($name, $parameters), '__construct', []), $name);
		}
		$this->assertFalse(MailFlagEvent::fits('OCA\\Mail\\Nowhere'));
		$parameters = $head . 'int $uid, string $flag, bool $set';
		foreach (['Hidden' => 'final class Hidden { private', 'Inherited' => 'class Inherited { protected', 'Unfinished' => 'abstract class Unfinished { public'] as $name => $start) {
			eval('namespace OCA\Mcp\Tests\Unit\Modules\Mail\Shapes; ' . $start . ' function __construct(' . $parameters . ') {} }');
			$this->assertFalse($has->invoke(null, 'OCA\\Mcp\\Tests\\Unit\\Modules\\Mail\\Shapes\\' . $name, '__construct', []), $name . ': the right parameters, but nobody else can build it');
		}
	}

	/** @param bool $enabled whether Mail is enabled @return IAppManager the installed apps */
	private function apps(bool $enabled): IAppManager {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForAnyone')->willReturn($enabled);
		$apps->method('isEnabledForUser')->willReturn($enabled);
		$apps->method('getAppVersion')->willReturn('5.12.5');
		return $apps;
	}
}
