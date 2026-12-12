<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Platform\FileAccess\AttachmentFiles;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailMessageApp, FakeMailLinks, MailTestModule};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Files identity, ETag and size participate in the same confirmation as the draft body and recipients. */
final class MailDraftFilesPlanTest extends TestCase {
	/** @return iterable<string,array{array<string,int|string>}> State changes requiring a fresh preview. */
	public static function changes(): iterable {
		yield 'etag' => [['etag' => 'v2']];
		yield 'file identity' => [['fileId' => 99]];
		yield 'size' => [['size' => 4]];
		yield 'raw file name with same display' => [['name' => "proof\u{202E}.pdf"]];
	}
	/** @param array<string,int|string> $change Changed Files metadata. @return void Stale approval never reads bytes or reaches a native save. */
	#[DataProvider('changes')]
	public function testChangedFileRequiresANewPlan(array $change): void {
		$hidden = \OCA\Mcp\Tests\Unit\Support\HiddenText::controls();
		$metadata = ['path' => '/proof.pdf', 'name' => 'proof' . $hidden . '.pdf', 'fileId' => 42, 'etag' => 'v1', 'size' => 3, 'mime' => 'application/pdf'];
		$display = array_replace($metadata, ['name' => 'proof�.pdf']);
		$source = $this->createMock(AttachmentFiles::class);
		$source->expects(self::exactly(2))->method('inspect')->with('alice', ['/proof.pdf'])->willReturnOnConsecutiveCalls([$metadata], [array_replace($metadata, $change)]);
		$source->expects(self::never())->method('contents');
		$grants = $this->createMock(GrantPolicy::class); $grants->method('granted')->willReturn(true);
		$app = (new FakeMailMessageApp())->withAccount(1, 'alice', 'Work', 'alice@example.com')->withFolder(1, ['id' => 5, 'name' => 'Drafts']);
		$app->accountSettings[1] = ['drafts' => 5];
		$config = $this->createStub(\OCP\IConfig::class); $config->method('getUserValue')->willReturn('UTC');
		$apps = $this->createStub(\OCP\App\IAppManager::class); $apps->method('getAppVersion')->willReturn('5.12.5');
		$module = MailTestModule::build($app, new UserTimezone($config), FakeMailLinks::create($this), new PlanState($config), $grants, $apps,
			$this->createStub(\OCP\ITempManager::class), $this->createStub(\OCP\EventDispatcher\IEventDispatcher::class), $source);
		$args = ['account_id' => 1, 'subject' => 'Proof', 'attachments' => ['/proof.pdf']];
		$plan = $module->preview('mail_create_draft', $args, 'alice');
		self::assertSame([$display], $plan['draft']['attachments']);
		try {
			$module->call('mail_create_draft', $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
			self::fail('Changed file was saved using a stale plan');
		} catch (PlanChanged $changed) {
			self::assertSame([array_replace($display, array_diff_key($change, ['name' => true]))], $changed->plan['draft']['attachments']);
		}
		self::assertSame([], $app->drafts); self::assertSame([], $app->outbox);
	}
}
