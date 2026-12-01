<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Discovery\{CapabilityRegistry, ToolAccess};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Routines\Meetings\{CreateMeetingHandler, CreateMeetingPreview, MeetingPlans};
use OCA\Mcp\Modules\Routines\Tools\CreateMeeting;
use OCA\Mcp\Modules\Talk\Attachments\{AttachmentAccess, AttachmentMessage, FileSharer};
use OCA\Mcp\Modules\Talk\Checking\ConversationAdmission;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Groups\{CreateGroupHandler, CreateGroupPreview, GroupCreator, ScopedGroupCreator};
use OCA\Mcp\Modules\Talk\Integration\{NativeDirectRoomLookup, TalkServices, UnreadRoomView};
use OCA\Mcp\Modules\Talk\Locating\{ConversationResolver, ScopedConversationResolver, ScopedUserConversationResolver, UserConversationResolver};
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\ReferenceLinker;
use OCA\Mcp\Modules\Talk\Replying\{ReplyDraft, ReplyHandler, ReplyPreview};
use OCA\Mcp\Modules\Talk\{TalkArguments, TalkMeetingSteps};
use OCA\Mcp\Modules\Talk\Writing\{ScopedConversationWriter, ScopedWritePreview, WritePreview};
use OCA\Mcp\Platform\Meetings\MeetingCalendar;
use OCA\Mcp\Platform\Workflows\WorkflowStep;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IURLGenerator, IUser, IUserManager};
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Actual routine, Talk steps and scope decorators; Calendar and every native Talk effect are forbidden spies. */
final class ScopedMeetingScopesTest extends TestCase {
	/** @return void A restricted meeting fails in its room plan before Calendar is planned or any effect runs. */
	public function testRestrictedMeetingRefusesItsPlanAndConfirmationBeforeAnyCalendarOrTalkEffect(): void {
		foreach ([[], ['room1']] as $items) {
			$steps = $this->steps($items);
			$calendar = $this->createMock(MeetingCalendar::class);
			$calendar->expects($this->never())->method('planEvent');
			$calendar->expects($this->never())->method('createEvent');
			$plans = new MeetingPlans($steps, $calendar);
			$tool = new CreateMeeting(new CreateMeetingHandler($plans, $steps, $calendar, new NullLogger()), new CreateMeetingPreview($plans));
			$args = ['title' => 'Scope meeting', 'participants' => ['bob'], 'agenda' => 'Agenda',
				'calendar' => '/remote.php/dav/calendars/alice/personal/', 'start' => '2026-12-02T10:00:00Z', 'end' => '2026-12-02T11:00:00Z'];
			try { $tool->preview($args, new ToolContext('alice')); $this->fail('Restricted room preview was accepted'); }
			catch (ToolFailure $refused) { $this->assertSame(\OCA\Mcp\Modules\Talk\Presentation\Messages::conversationNotFound(), $refused->getMessage()); }
			$result = $tool->execute($args + ['confirm' => true], new ToolContext('alice'));
			$this->assertTrue($result['isError']);
			$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
			$this->assertSame('refused', $receipt['status']);
			$this->assertSame(['room', 'agenda', 'event'], $receipt['not_done']);
			$this->assertSame(WorkflowStep::FAILED, $steps->createRoom('alice', 'Scope meeting', ['bob'])->status);
		}
	}
	/** @return void An internal postAgenda cannot bypass the selected-token check and never reaches native sending. */
	public function testPostAgendaRefusesAnUnselectedTokenWithTheSameGenericMessage(): void {
		foreach ([[], ['room1']] as $items) {
			$step = $this->steps($items)->postAgenda('alice', 'hidden1', 'No hidden agenda');
			$this->assertSame(WorkflowStep::FAILED, $step->status);
			$this->assertSame(\OCA\Mcp\Modules\Talk\Presentation\Messages::conversationNotFound(), $step->message);
		}
	}
	/** @param list<string> $items Restricted selection @return TalkMeetingSteps The same composed boundaries as TalkRegistration. */
	private function steps(array $items): TalkMeetingSteps {
		$scope = ConversationScopeScene::scope($this, $items);
		$talk = $this->createMock(TalkServices::class);
		foreach (['manager', 'participantService', 'roomService', 'chatManager'] as $method) $talk->expects($this->never())->method($method);
		$users = $this->createMock(IUserManager::class);
		$user = $this->createStub(IUser::class); $user->method('getUID')->willReturn('alice'); $users->method('get')->willReturn($user);
		$nativeRooms = $this->createMock(ConversationResolver::class);
		$nativeRooms->expects($this->never())->method('resolveForWriting');
		$rooms = new ScopedConversationResolver($nativeRooms, $scope);
		$admission = new ConversationAdmission($scope, $rooms);
		$contacts = new ScopedUserConversationResolver(new UserConversationResolver($talk, $users, $this->createMock(IManager::class), new UnreadRoomView($users, 1)),
			new NativeDirectRoomLookup($talk), $rooms, $scope);
		$attachments = $this->createMock(AttachmentAccess::class);
		$writer = new ScopedConversationWriter($talk, $this->createMock(ITimeFactory::class), new AttachmentMessage(), $attachments, $scope, $admission);
		$preview = new ScopedWritePreview(new WritePreview($writer, $this->createMock(FileSharer::class), $attachments, new ActorNames($users)), $scope, $admission, $contacts);
		$args = new TalkArguments(); $logger = new NullLogger(); $errors = new TalkErrors($logger);
		$draft = new ReplyDraft($args, $rooms, $this->createMock(ReferenceLinker::class), FileRoomGates::binding($this, $rooms));
		$policy = $this->createMock(GrantPolicy::class); $policy->method('grantedAny')->willReturn(true);
		$apps = $this->createMock(IAppManager::class); $apps->method('isEnabledForUser')->willReturn(true); $apps->method('getAppVersion')->willReturn('25.0.6');
		$access = new ToolAccess($policy, $apps, $users, null, new CapabilityRegistry([], $logger));
		return new TalkMeetingSteps($access, new CreateGroupPreview($args, $contacts, $preview, $errors),
			new CreateGroupHandler($args, new ScopedGroupCreator(new GroupCreator($talk, $users, $contacts, $logger), $scope), $errors),
			new ReplyPreview($draft, $preview, $errors), new ReplyHandler($draft, $writer, $rooms, $errors), $this->createMock(IURLGenerator::class), $logger);
	}
}
