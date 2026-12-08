<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Modules\Calendar\Locating\CalendarAccess;
use OCA\Mcp\Modules\Calendar\Locating\CalendarStore;
use OCA\Mcp\Modules\Calendar\Locating\Classification;
use OCA\Mcp\Modules\Calendar\Locating\EventRepository;
use OCA\Mcp\Modules\Calendar\Locating\ScopedCalendarAccess;
use OCA\Mcp\Access\Visibility\OutputReferenceFilter;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Talk\Presentation\ActorNames;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentAccess;
use OCA\Mcp\Modules\Talk\Attachments\AttachmentMessage;
use OCA\Mcp\Modules\Talk\Reading\ConversationReader;
use OCA\Mcp\Modules\Talk\Locating\ConversationResolver;
use OCA\Mcp\Modules\Talk\Writing\ConversationWriter;
use OCA\Mcp\Modules\Talk\Attachments\FileSharer;
use OCA\Mcp\Modules\Talk\Attachments\AttachedFile;
use OCA\Mcp\Modules\Talk\Groups\GroupCreator;
use OCA\Mcp\Modules\Talk\ReferenceLinker;
use OCA\Mcp\Modules\Talk\TalkModule;
use OCA\Mcp\Modules\Talk\TalkArguments;
use OCA\Mcp\Modules\Talk\TalkMeetingSteps;
use OCA\Mcp\Modules\Talk\Failures\TalkErrors;
use OCA\Mcp\Modules\Talk\Groups\CreateGroupHandler;
use OCA\Mcp\Modules\Talk\Groups\CreateGroupPreview;
use OCA\Mcp\Modules\Talk\Replying\ReplyDraft;
use OCA\Mcp\Modules\Talk\Replying\ReplyHandler;
use OCA\Mcp\Modules\Talk\Replying\ReplyPreview;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Modules\Talk\Integration\TalkServices;
use OCA\Mcp\Modules\Talk\Integration\UnreadCounter;
use OCA\Mcp\Modules\Talk\Integration\UnreadRoomView;
use OCA\Mcp\Modules\Talk\Locating\UserConversationResolver;
use OCA\Mcp\Modules\Talk\Locating\UserFileResolver;
use OCA\Mcp\Modules\Talk\Writing\WritePreview;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomInitializer;
use OCA\Mcp\Modules\Talk\Initializing\FileRoomPrecondition;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationHandler;
use OCA\Mcp\Modules\Talk\Initializing\InitializeFileConversationPreview;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRooms;
use OCA\Mcp\Modules\Talk\Locating\FileAdmission;
use OCA\Mcp\Modules\Talk\Locating\FileAliases;
use OCA\Mcp\Modules\Talk\Tools\InitializeFileConversation;
use OCA\Mcp\Modules\Talk\Tools\JoinFileConversation;
use OCA\Mcp\Modules\Talk\Integration\TalkFileRoomSessions;
use OCA\Mcp\Modules\Talk\Joining\FileRoomJoiner;
use OCA\Mcp\Modules\Talk\Joining\FileRoomJoinPrecondition;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationHandler;
use OCA\Mcp\Modules\Talk\Joining\JoinFileConversationPreview;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserSession;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Share\IManager;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/TalkFakes.php';

/** Talk's real module over native room creation, participants, messages and shares with observable state. */
final class TalkWritesWiring {
	public TalkChat $chat;
	/** @var list<array{level:string,message:string,context:array}> observed module logs */
	public array $logged = [];
	public HiddenTagFiles $files;
	public RecordingShares $shares;
	public TalkCreationNative $creation;
	private IManager $shareManager;
	private IUserManager $users;

	/**
	 * @param TestCase $test owner of mocks
	 * @param EffectsGate $gate endpoint
	 */
	public function __construct(private TestCase $test, private EffectsGate $gate) {
		TalkChat::install();
		$this->chat = new TalkChat(['abcd1234' => 'Project']);
		$this->files = new HiddenTagFiles($test, $gate);
		$this->files->tree->addFile('/alice/files/report.pdf', 'report', 'application/pdf');
		$this->shares = new RecordingShares($test);
		$this->shareManager = $this->shares->manager();
		$this->shareManager->method('currentUserCanEnumerateTargetUser')->willReturn(true);
		$this->shareManager->method('getShareById')->willReturnCallback(function (string $id): IShare {
			foreach ($this->shares->shares(IShare::TYPE_ROOM) as $share) {
				if ($id === 'ocRoomShare:' . $share->getId()) {
					return $share;
				}
			}
			throw new \RuntimeException('Unknown share');
		});
		$this->users = FakeUsers::manager($test, FakeUsers::DEFAULTS);
		$this->creation = new TalkCreationNative($this->chat);
	}

	/** @return TalkModule the module of one request, built as the container autowires it */
	public function module(): TalkModule {
		$parts = $this->parts();
		return \OCA\Mcp\Tests\Unit\Tools\Talk\TalkTestModule::build($parts['talk'], new ConversationReader($parts['talk'], $parts['resolver'], $parts['names'], $parts['references'], new UnreadCounter($this->users), new UnreadRoomView($this->users, 1), \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomReferences::inactive($this->test), new \OCA\Mcp\Modules\Talk\Integration\NativeRoomCandidates($parts['talk'])), $parts['resolver'], $parts['writer'], $parts['sharer'],
			$parts['preview'], $parts['userConversations'], $parts['groups'], $parts['linker'], $parts['logger'],
			[InitializeFileConversation::class => $this->fileRooms($parts['talk'], $parts['logger']),
				JoinFileConversation::class => $this->fileJoins($parts['talk'], $parts['logger'])]);
	}

	/**
	 * talk_initialize_file_conversation over the real Files gate of the fake tree and the native file room doubles.
	 *
	 * @param TalkServices $talk Talk of the request
	 * @param LoggerInterface $logger module log
	 * @return InitializeFileConversation the tool, built as the container autowires it
	 */
	private function fileRooms(TalkServices $talk, LoggerInterface $logger): InitializeFileConversation {
		$alice = $this->mock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$session = $this->mock(IUserSession::class);
		$session->method('getUser')->willReturn($alice);
		$guests = $this->mock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturn(true);
		$switch = $this->mock(IAppConfig::class);
		$switch->method('getValueBool')->willReturn(true);
		$rooms = new TalkFileRooms($talk, $switch);
		$precondition = new FileRoomPrecondition(new FileAdmission($this->gate->policy(), $guests, $this->files->access()),
			new FileAliases(new ActorRoot($this->files->root(), $session), $this->files->access()), $rooms);
		$arguments = new TalkArguments();
		$errors = new TalkErrors($logger);
		return new InitializeFileConversation(new InitializeFileConversationHandler($arguments, new FileRoomInitializer($precondition, $rooms, $logger), $errors),
			new InitializeFileConversationPreview($arguments, $precondition, $errors));
	}

	/**
	 * The Talk steps of a meeting over the same native doubles, through the work classes of talk_create_group and
	 * talk_reply, as the container autowires TalkMeetingSteps.
	 *
	 * @param ToolAccess $access the gate's own grant, Guests and app decision
	 * @return TalkMeetingSteps the Talk port of one request
	 */
	public function meetingSteps(ToolAccess $access): TalkMeetingSteps {
		$parts = $this->parts();
		$arguments = new TalkArguments();
		$errors = new TalkErrors($parts['logger']);
		$draft = new ReplyDraft($arguments, $parts['resolver'], $parts['linker'], \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomGates::binding($this->test, $parts['resolver']));
		$urls = $this->mock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud.example/index.php/call/' . $parameters['token']);
		return new TalkMeetingSteps($access,
			new CreateGroupPreview($arguments, $parts['userConversations'], $parts['preview'], $errors),
			new CreateGroupHandler($arguments, $parts['groups'], $errors),
			new ReplyPreview($draft, $parts['preview'], $errors),
			new ReplyHandler($draft, $parts['writer'], $parts['resolver'], $errors),
			$urls, $parts['logger']);
	}

	/**
	 * talk_join_file_conversation over the real Files gate of the fake tree and the native join doubles.
	 *
	 * @param TalkServices $talk Talk of the request
	 * @param LoggerInterface $logger module log
	 * @return JoinFileConversation the tool, built as the container autowires it
	 */
	private function fileJoins(TalkServices $talk, LoggerInterface $logger): JoinFileConversation {
		$alice = $this->mock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$session = $this->mock(IUserSession::class);
		$session->method('getUser')->willReturn($alice);
		$guests = $this->mock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturn(true);
		$sessions = new TalkFileRoomSessions($talk, $this->users);
		$precondition = new FileRoomJoinPrecondition(new FileAdmission($this->gate->policy(), $guests, $this->files->access()),
			new FileAliases(new ActorRoot($this->files->root(), $session), $this->files->access()), new TalkFileRooms($talk, $this->mock(IAppConfig::class)), $sessions,
			new \OCA\Mcp\Modules\Talk\Joining\FileRoomJoinScope(new \OCA\Mcp\Modules\Talk\Checking\ConversationScope($this->gate->policy())));
		$arguments = new TalkArguments();
		$errors = new TalkErrors($logger);
		return new JoinFileConversation(new JoinFileConversationHandler($arguments, new FileRoomJoiner($precondition, $sessions, $logger), $errors),
			new JoinFileConversationPreview($arguments, $precondition, $errors));
	}

	/** @return array<string, object> the collaborators of one request, shared by the module and the meeting port */
	private function parts(): array {
		$apps = $this->mock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$services = $this->chat->services();
		$services['OCA\\Talk\\Service\\RoomService'] = $this->creation;
		$services['OCA\\Talk\\Service\\ParticipantService'] = $this->creation;
		$services['OCA\\Talk\\Files\\Util'] = new TalkFakeFilesUtil($this->files->tree);
		$services['OCA\\Talk\\Config'] = new TalkFakeConfig();
		$container = $this->mock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]
			?? throw new \RuntimeException('Unexpected service ' . $id));
		$talk = new TalkServices($apps, $container, $this->users);
		$time = $this->mock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime('2026-01-02 03:04:05', new \DateTimeZone('UTC')));
		$urls = $this->mock(IURLGenerator::class);
		$visibility = $this->files->visibility();
		$references = new OutputReferenceFilter($this->files->root(), $this->shareManager, $this->gate->config(), $urls,
			$visibility, $this->files->referenceScope());
		$attachments = new AttachmentAccess($this->shareManager, $visibility, $references);
		$writer = new ConversationWriter($talk, $time, new AttachmentMessage(), $attachments);
		$sharer = new FileSharer($this->shareManager, new UserFileResolver($this->files->root(), $visibility, $references), $writer, new AttachedFile($this->files->root()));
		$resolver = new ConversationResolver($talk, new UnreadRoomView($this->users, 1), \OCA\Mcp\Tests\Unit\Modules\Talk\FileRoomGates::inactive($this->test));
		$names = new ActorNames($this->users);
		$logger = $this->mock(LoggerInterface::class);
		foreach (['error', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(function (string|\Stringable $message, array $context = []) use ($level): void {
				$this->logged[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
			});
		}
		$userConversations = new UserConversationResolver($talk, $this->users, $this->shareManager, new UnreadRoomView($this->users, 1));
		$store = $this->mock(CalendarStore::class);
		$classification = new Classification();
		$linker = \OCA\Mcp\Tests\Unit\Tools\Talk\ReferenceLinkers::build($this->mock(DeckGatewayInterface::class),
			new ScopedCalendarAccess($this->mock(CalendarAccess::class), $this->gate->policy(), subscriptions: null, exclusions: new \OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions()), $store,
			new EventRepository($store, $classification, \OCA\Mcp\Tests\Unit\Modules\Calendar\EventRuleDoubles::empty($this->test)), $classification, $apps, $this->users, $this->gate->policy(), $urls);
		return ['talk' => $talk, 'resolver' => $resolver, 'writer' => $writer, 'sharer' => $sharer, 'names' => $names, 'references' => $references,
			'preview' => new WritePreview($writer, $sharer, $attachments, $names), 'userConversations' => $userConversations,
			'groups' => new GroupCreator($talk, $this->users, $userConversations, $logger), 'linker' => $linker, 'logger' => $logger];
	}

	/** @return void an attachment already in the room, so quoting creates only messages */
	public function seedAttachment(): void {
		$share = $this->shareManager->newShare();
		$share->setNode($this->files->tree->node('/alice/files/report.pdf'));
		$share->setShareType(IShare::TYPE_ROOM);
		$share->setSharedWith('abcd1234');
		$share->setSharedBy('alice');
		$share->setPermissions(1);
		$this->shareManager->createShare($share);
	}

	/** @return array<string, mixed> native messages, room creations and invited participants */
	public function state(): array {
		return ['messages' => $this->chat->messages, 'rooms' => array_keys($this->chat->rooms),
			'created' => $this->creation->created, 'invited' => $this->creation->invited, 'shares' => $this->shares->view()];
	}

	/**
	 * @param class-string $class type
	 * @return \PHPUnit\Framework\MockObject\MockObject mock
	 */
	private function mock(string $class): \PHPUnit\Framework\MockObject\MockObject {
		return (new \ReflectionMethod($this->test, 'createMock'))->invoke($this->test, $class);
	}
}
