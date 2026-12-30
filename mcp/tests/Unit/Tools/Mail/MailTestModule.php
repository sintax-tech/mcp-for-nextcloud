<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Modules\Mail\{Creation, Editing, Moving, Sending, Reading, Replying, Integration, Extraction, Tagging, Tools, MailModule, MailLinks};
use OCA\Mcp\Access\Grants\{GrantPolicy, RenewedAdmission};
use OCA\Mcp\Mcp\Batch\BatchClock;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCP\App\IAppManager;
use OCP\ITempManager;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Db/TagMapper.php';

/** Adapts the existing Mail fixtures to the real catalog with their original collaborators. */
final class MailTestModule {
	public static function build(Integration\MailServices $services, UserTimezone $timezones, MailLinks $links, PlanState $states, GrantPolicy $grants, IAppManager $apps, ITempManager $temp, IEventDispatcher $events, ?\OCA\Mcp\Platform\FileAccess\AttachmentFiles $fileSource = null, ?Sending\MailDraftSnapshot $draftSnapshot = null): MailModule {
		$accounts = new Integration\MailGateway($services);
		$messages = new Integration\MailMessageGateway($services);
		$locator = new \OCA\Mcp\Modules\Mail\Locating\MailMessageLocator($accounts, $messages);
		$reads = new Reading\MailMessageReading($services, $accounts, $messages, $timezones, $links);
		$flags = new Editing\FlagMessageContext($services, $accounts, $messages, $timezones, $links, $states, $grants, $events);
		$moves = new Moving\MoveMessageContext($services, $accounts, $messages, $timezones, $links, $states, $grants, $events);
		$draftAccount = new Creation\MailDraftAccount($accounts, new Creation\MailDraftFolder($messages), $services->versionProfile());
		$stub = \Closure::bind(static fn (string $type): object => \PHPUnit\Framework\TestCase::createStub($type), null, \PHPUnit\Framework\TestCase::class);
		$source = $fileSource ?? new class implements \OCA\Mcp\Platform\FileAccess\AttachmentFiles {
			public function inspect(string $userId, array $paths): array { throw new \LogicException('Configure the Files fixture before attaching files'); }
			public function contents(string $userId, array $snapshots, int $limit): array { throw new \LogicException('Configure the Files fixture before reading files'); }
		};
		$draftFiles = new \OCA\Mcp\Modules\Mail\Attaching\MailDraftFiles($grants, $source,
			new Integration\MailLocalAttachmentCopies($services), new \OCA\Mcp\Modules\Mail\Writing\MailSaveBudget($stub(\OCP\IConfig::class)), $apps);
		$draftPlan = new Creation\MailDraftPlan($states, $grants, $draftFiles);
		$draftHtml = new Creation\MailDraftHtml(new Integration\MailDraftHtmlEngine());
		$sendAccount = new Sending\MailSendAccount($accounts, $messages);
		$sendPlan = new Sending\MailSendPlan($states, $grants, $apps);
		$replySource = new Replying\MailReplySource($grants, $locator, $sendAccount, new Integration\MailBodyReader($services));
		$draftReply = new Creation\MailDraftReply($services->versionProfile(), $replySource);
		$replyPlan = new Replying\MailReplyPlan($states, $grants, $apps);
		$save = new \OCA\Mcp\Modules\Mail\Writing\MailSaveContext($grants, $services, $apps, $locator,
			new Integration\MailSaveReader($services, new \OCA\Mcp\Modules\Mail\Writing\MailSavePreflight()),
			new \OCA\Mcp\Modules\Mail\Writing\MailSaveBudget($stub(\OCP\IConfig::class)), new MailSaveDestinationFixture(), new MailReplacementFixture());
		$tagContainer = new class($services) implements ContainerInterface {
			public function __construct(private Integration\MailServices $services) {}
			public function get(string $id): mixed { return $this->services->tagMapper('fixture'); }
			public function has(string $id): bool { return $id === 'OCA\\Mail\\Db\\TagMapper'; }
		};
		$tagGateway = new Integration\MailTagGateway($services, $tagContainer, new Integration\MailTagSession($services));
		$tagSelection = new Tagging\MailTagSelection($locator, $tagGateway);
		$tagPlans = new Tagging\MailTagPlan($states);
		$tools = [
			Tools\ListTags::class => new Tools\ListTags(new Reading\ListTagsHandler($accounts, $tagGateway)),
			Tools\SetTags::class => new Tools\SetTags(new Tagging\SetTagsHandler($tagSelection, $tagPlans, $tagGateway), new Tagging\SetTagsPreview($tagSelection, $tagPlans)),
			Tools\SaveAttachment::class => new Tools\SaveAttachment(new \OCA\Mcp\Modules\Mail\Writing\SaveAttachmentHandler($save), new \OCA\Mcp\Modules\Mail\Writing\SaveAttachmentPreview($save)),
			Tools\ListAccounts::class => new Tools\ListAccounts(new Reading\ListAccountsHandler($accounts)),
			Tools\ListMailboxes::class => new Tools\ListMailboxes(new Reading\ListMailboxesHandler($accounts, $links)),
			Tools\ListMessages::class => new Tools\ListMessages($reads),
			Tools\SearchMessages::class => new Tools\SearchMessages($reads),
			Tools\ReadMessage::class => new Tools\ReadMessage($reads),
			Tools\ReadThread::class => new Tools\ReadThread($reads),
			Tools\ReadAttachment::class => new Tools\ReadAttachment(new Reading\ReadAttachmentHandler($locator, new Integration\MailAttachmentReader($services), new Extraction\MailAttachmentText(new Extraction\MailAttachmentDocument($temp)))),
			Tools\SetFlags::class => new Tools\SetFlags(new Editing\SetFlagsHandler($flags), new Editing\SetFlagsPreview($flags)),
			Tools\MoveMessage::class => new Tools\MoveMessage(new Moving\MoveMessageHandler($moves), new Moving\MoveMessagePreview($moves)),
			Tools\CreateDraft::class => new Tools\CreateDraft(new Creation\CreateDraftHandler($draftAccount, $draftPlan, new Integration\MailDraftStore($services), $links, $apps, $draftHtml, new Integration\MailAttachedDraftStore($services, $draftFiles, new Integration\MailDraftAttachmentReceipt($services)), $draftReply), new Creation\CreateDraftPreview($draftAccount, $draftPlan, $apps, $draftHtml, $draftReply)),
			Tools\SendMessage::class => new Tools\SendMessage(new Sending\SendMessageHandler($sendAccount, $sendPlan, new Integration\MailSendOutbox($services), $services), new Sending\SendMessagePreview($sendAccount, $sendPlan)),
			Tools\ReplyMessage::class => new Tools\ReplyMessage(new Replying\ReplyMessageHandler($replySource, $replyPlan, new Integration\MailSendOutbox($services), $services), new Replying\ReplyMessagePreview($replySource, $replyPlan)),
			Tools\SetFlagsBatch::class => new Tools\SetFlagsBatch(new Editing\SetFlagsBatchHandler($flags, new RenewedAdmission($grants), new BatchClock(), new NullLogger()), new Editing\SetFlagsBatchPreview($flags)),
		];
		if ($draftSnapshot !== null) {
			$plans = new Sending\SendDraftPlan($grants, $locator, $sendAccount, $draftSnapshot, $states, $apps);
			$locks = $stub(\OCP\Lock\ILockingProvider::class);
			$locks->method('isLocked')->willReturn(true);
			$delivery = new Integration\MailDraftDelivery($services, new Integration\MailSendOutbox($services), new Integration\MailLocalAttachmentCopies($services));
			$tools[Tools\SendDraft::class] = new Tools\SendDraft(new Sending\SendDraftHandler($plans, $delivery, $locks), new Sending\SendDraftPreview($plans));
		}
		return new MailModule(new class($tools) implements ContainerInterface {
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id] ?? throw new \LogicException('No Mail test tool: ' . $id); }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		});
	}

	public static function capabilities(IAppManager $apps): CapabilityRegistry {
		return new CapabilityRegistry([new Integration\MailAttachmentProbe($apps), new \OCA\Mcp\Tests\Unit\Modules\Mail\MailReplyDiscoveryProbe(), new \OCA\Mcp\Tests\Unit\Modules\Mail\MailFlagBatchDiscoveryProbe()], new NullLogger());
	}
}
