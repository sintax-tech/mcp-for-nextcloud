<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk;

use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Talk\Locating as Locate;
use OCA\Mcp\Modules\Talk\Reading as Read;
use OCA\Mcp\Modules\Talk\Writing as Write;
use OCA\Mcp\Modules\Talk\Attachments as Attach;
use OCA\Mcp\Modules\Talk\Groups as Group;
use OCA\Mcp\Modules\Talk\Initializing as Init;
use OCA\Mcp\Modules\Talk\Integration as Native;
use OCA\Mcp\Modules\Talk\Checking\{ConversationScope, ConversationAdmission};
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Platform\MyDay\MyDayTalkRead;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/** Constructs the lazy Talk resolver with the app container and binds the Talk steps of meetings and My Day; no native Talk service is loaded at registration. */
final class TalkRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(TalkServices::class, static fn (ContainerInterface $c): TalkServices => new TalkServices(
			$c->get(IAppManager::class), $c, $c->get(IUserManager::class),
		));
		$context->registerService(Locate\DirectRoomLookup::class, static fn (ContainerInterface $c): Locate\DirectRoomLookup => $c->get(Native\NativeDirectRoomLookup::class));
		$context->registerService(Read\RoomCandidates::class, static fn (ContainerInterface $c): Read\RoomCandidates => new Read\ScopedRoomCandidates($c->get(Native\NativeRoomCandidates::class), $c->get(ConversationScope::class)));
		$context->registerService(\OCA\Mcp\Access\ResourceScope\NativeTalkConversations::class, static fn (ContainerInterface $c): \OCA\Mcp\Access\ResourceScope\NativeTalkConversations => new Native\TalkScopeResources(
			$c->get(Native\NativeRoomCandidates::class), $c->get(TalkServices::class), $c->get(Native\UnreadRoomView::class)));
		$context->registerService(\OCA\Mcp\Access\ResourceScope\TalkObjectScope::class, static fn (ContainerInterface $c): \OCA\Mcp\Access\ResourceScope\TalkObjectScope => $c->get(Native\TalkObjects::class));
		$context->registerService(Locate\ConversationResolver::class, static fn (ContainerInterface $c): Locate\ConversationResolver => new Locate\ScopedConversationResolver(
			new Locate\ConversationResolver($c->get(TalkServices::class), $c->get(Native\UnreadRoomView::class), $c->get(Locate\FileRoomGate::class)), $c->get(ConversationScope::class)));
		$context->registerService(Locate\UserConversationResolver::class, static fn (ContainerInterface $c): Locate\UserConversationResolver => new Locate\ScopedUserConversationResolver(
			new Locate\UserConversationResolver($c->get(TalkServices::class), $c->get(IUserManager::class), $c->get(\OCP\Share\IManager::class), $c->get(Native\UnreadRoomView::class)),
			$c->get(Locate\DirectRoomLookup::class), $c->get(Locate\ConversationResolver::class), $c->get(ConversationScope::class)));
		$context->registerService(Attach\AttachmentAccess::class, static fn (ContainerInterface $c): Attach\AttachmentAccess => new Attach\ScopedAttachmentAccess(
			new Attach\AttachmentAccess($c->get(\OCP\Share\IManager::class), $c->get(\OCA\Mcp\Access\Visibility\VisibilityGuard::class), $c->get(\OCA\Mcp\Access\Visibility\OutputReferenceFilter::class)), $c->get(ConversationAdmission::class)));
		$context->registerService(Write\ConversationWriter::class, static fn (ContainerInterface $c): Write\ConversationWriter => new Write\ScopedConversationWriter(
			$c->get(TalkServices::class), $c->get(\OCP\AppFramework\Utility\ITimeFactory::class), $c->get(Attach\AttachmentMessage::class), $c->get(Attach\AttachmentAccess::class), $c->get(ConversationAdmission::class)));
		$context->registerService(Attach\FileSharer::class, static fn (ContainerInterface $c): Attach\FileSharer => new Attach\ScopedFileSharer(
			new Attach\FileSharer($c->get(\OCP\Share\IManager::class), $c->get(Locate\UserFileResolver::class), $c->get(Write\ConversationWriter::class), $c->get(Attach\AttachedFile::class)), $c->get(ConversationAdmission::class)));
		$context->registerService(Write\WritePreview::class, static fn (ContainerInterface $c): Write\WritePreview => new Write\ScopedWritePreview(
			new Write\WritePreview($c->get(Write\ConversationWriter::class), $c->get(Attach\FileSharer::class), $c->get(Attach\AttachmentAccess::class), $c->get(ActorNames::class)),
			$c->get(ConversationScope::class), $c->get(ConversationAdmission::class), $c->get(Locate\UserConversationResolver::class)));
		$context->registerService(Group\GroupCreator::class, static fn (ContainerInterface $c): Group\GroupCreator => new Group\ScopedGroupCreator(
			new Group\GroupCreator($c->get(TalkServices::class), $c->get(IUserManager::class), $c->get(Locate\UserConversationResolver::class), $c->get(\Psr\Log\LoggerInterface::class)), $c->get(ConversationScope::class)));
		$context->registerService(Init\FileRoomChecks::class, static fn (ContainerInterface $c): Init\FileRoomChecks => new Init\ScopedFileRoomChecks($c->get(Init\FileRoomPrecondition::class), $c->get(ConversationScope::class)));
		$context->registerService(Read\ConversationReader::class, static fn (ContainerInterface $c): Read\ConversationReader => new Read\ScopedConversationReader(
			new Read\ConversationReader($c->get(TalkServices::class), $c->get(Locate\ConversationResolver::class), $c->get(ActorNames::class), $c->get(\OCA\Mcp\Access\Visibility\OutputReferenceFilter::class),
				$c->get(Native\UnreadCounter::class), $c->get(Native\UnreadRoomView::class), $c->get(Locate\FileRoomReference::class), $c->get(Read\RoomCandidates::class)), $c->get(ConversationScope::class)));
		$context->registerService(Read\UnreadConversations::class, static fn (ContainerInterface $c): Read\UnreadConversations => new Read\UnreadConversations(
			$c->get(TalkServices::class), $c->get(Native\UnreadRoomView::class), $c->get(Native\UnreadCounter::class), $c->get(Read\UnreadCursor::class), $c->get(Locate\FileRoomReference::class), $c->get(Read\RoomCandidates::class)));

		$context->registerService(\OCA\Mcp\Platform\Meetings\MeetingTalk::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\Meetings\MeetingTalk => $c->get(TalkMeetingSteps::class));
		$context->registerService(MyDayTalkRead::class, static fn (ContainerInterface $c): MyDayTalkRead => $c->get(TalkMyDay::class));
	}

	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> none: the existing per-user app gate is sufficient */
	public function probes(): array {
		return [];
	}
}
