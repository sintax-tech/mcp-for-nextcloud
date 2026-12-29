<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use DateTime;
use OCA\Deck\Db\{Acl, Board, BoardMapper};
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\{BoardService, CommentService};
use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement};
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Deck\Checking\BoardScope;
use OCA\Mcp\Modules\Deck\Creation\{CommentPreparation, CreateCommentHandler, CreateCommentPreview};
use OCA\Mcp\Modules\Deck\{DeckExecutionContext, DeckModule};
use OCA\Mcp\Modules\Deck\Integration\{DeckCapabilities, DeckCommentAudience, DeckCommentChanges, DeckComments, DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes;
use OCA\Mcp\Modules\Deck\Reading\ListCommentsHandler;
use OCA\Mcp\Modules\Deck\Tools\{CreateComment, DeleteComment, EditComment, ListComments};
use OCA\Mcp\Modules\Deck\Deletion\{DeleteCommentHandler, DeleteCommentPreview};
use OCA\Mcp\Modules\Deck\Editing\{EditCommentHandler, EditCommentPreview};
use OCA\Mcp\Modules\Deck\Writing\{CommentChange, CommentChangePreparation};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Comments\{IComment, ICommentsManager};
use OCP\{IAppConfig, ISession, IURLGenerator, IUserManager};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';
require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_comments.php';

/** Exercises Deck comment tools through the real registry and scoped card door, with a native storage ledger. */
final class DeckCommentEffectsContractTest extends TestCase {
	use ReadsWriteOutcome;

	private const ACTOR = EffectsGate::USER;
	private const ARGS = ['card_id' => 70, 'message' => 'Hello @bob', 'reply_to' => 11];

	private EffectsGate $gate;
	/** @var array<int,array{card:int,message:string,parent:int}> Native stored rows, including a foreign parent. */
	private array $rows = [
		11 => ['card' => 70, 'message' => "Unsafe\u{202E} text", 'parent' => 0],
		18 => ['card' => 80, 'message' => 'Foreign parent', 'parent' => 0],
		12 => ['card' => 70, 'message' => 'Existing reply', 'parent' => 18],
	];
	private bool $protected = false;
	/** @var list<string> Scope of available board IDs. */
	private array $scope = ['7'];
	private string $member = 'bob';
	private string $boardOwner = self::ACTOR;
	private int $otherAuthorId = 0;
	private string $boardTitle = 'Board';
	private bool $failReadback = false;
	private int $writes = 0;
	private bool $failBeforeChange = false;
	private bool $failAfterChange = false;
	private bool $leaveDeletedComment = false;

	/** @return void Assemble the real MCP path around a native comment ledger. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('1.19.0');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$apps->method('isEnabledForUser')->willReturn(true);
		$capability = new DeckCapabilities($apps, 35, static fn (): bool => true);
		$this->gate->serve(fn (): array => [$this->module($apps, $capability)],
			static fn (): CapabilityRegistry => new CapabilityRegistry([$capability], new NullLogger()));
	}

	/** @return void Preview is read-only, ACL changes invalidate it, and every denial preserves the native ledger. */
	public function testCreateCommentFlow(): void {
		$flow = (new CriticalFlow(
			'create-comment', 'deck_create_comment', 'deck', 'comments.write', self::ARGS,
			fn (): array => ['rows' => $this->rows, 'writes' => $this->writes],
		))->changing(function (): void {
			$this->member = 'carol';
		})->hiding(function (): void {
			$this->protected = true;
		}, function (): void {
			$this->protected = false;
		});
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		self::assertSame(1, $this->writes);
		self::assertSame(['card' => 70, 'message' => 'Hello @bob', 'parent' => 11], $this->rows[19]);
	}

	/** @return void Stable pages, neutralized text, and no parent identifiers outside the admitted card. */
	public function testListsPagesAndHidesForeignParents(): void {
		$first = $this->payload('deck_list_comments', ['card_id' => 70, 'limit' => 1]);
		self::assertTrue($first['untrusted_content']);
		self::assertSame('created_at desc, id desc', $first['order']);
		self::assertSame(1, $first['next_offset']);
		self::assertSame(12, $first['comments'][0]['id']);
		self::assertTrue($first['comments'][0]['is_reply']);
		self::assertNull($first['comments'][0]['reply_to']);
		$second = $this->payload('deck_list_comments', ['card_id' => 70, 'limit' => 1, 'offset' => 1]);
		self::assertSame('Unsafe� text', $second['comments'][0]['message']);
		self::assertNull($second['next_offset']);
		self::assertSame([], $this->payload('deck_list_comments', ['card_id' => 70, 'offset' => 200])['comments']);
	}

	public function testMarkedBoardTitleStillConfirmsTheOriginalPlan(): void {
		$this->boardTitle = "Road\u{200B}\u{E0041}map\u{202E} title\u{2028}";
		$plan = $this->gate->call('deck_create_comment', self::ARGS)['body']->result;
		self::assertSame('Road�map� title�', $plan->structuredContent->board->title);
		self::assertStringContainsString('Road�map� title�', $plan->content[0]->text);
		$written = $this->payload('deck_create_comment', self::ARGS + ['plan_state' => $plan->structuredContent->plan_state, 'confirm' => true]);
		self::assertTrue($written['confirmed']);
		self::assertSame(['card' => 70, 'message' => 'Hello @bob', 'parent' => 11], $this->rows[19]);
	}

	/** @return void Scope, protection and missing-card refusals answer identically across read and preview. */
	public function testScopeAndProtectionHideCommentsFromAllTools(): void {
		$target = ['card_id' => 70, 'comment_id' => 11];
		foreach ([
			'deck_list_comments' => ['card_id' => 70],
			'deck_create_comment' => self::ARGS,
			'deck_edit_comment' => $target + ['message' => 'New text'],
			'deck_delete_comment' => $target,
		] as $tool => $args) {
			$this->scope = ['7'];
			$this->protected = true;
			$protected = $this->gate->call($tool, $args)['body'];
			self::assertTrue($protected->result->isError ?? false);
			$this->protected = false;
			$this->scope = ['8'];
			$outside = $this->gate->call($tool, $args)['body'];
			$missing = $this->gate->call($tool, ['card_id' => 99] + $args)['body'];
			self::assertEquals($missing->result, $outside->result);
			self::assertEquals($missing->result, $protected->result);
		}
		self::assertSame(0, $this->writes);
	}

	/** @return void The preview exposes parsed mentions, rejects a foreign reply, and a failed verification remains uncertain. */
	public function testNativeMentionPlanAndUncertainReadback(): void {
		$plan = $this->gate->call('deck_create_comment', self::ARGS)['body']->result->structuredContent;
		self::assertEquals([(object)['type' => 'user', 'id' => 'bob']], $plan->mentions);
		self::assertEquals([(object)['type' => 'user', 'id' => self::ACTOR], (object)['type' => 'user', 'id' => 'bob']], $plan->board->members);
		$foreign = $this->gate->call('deck_create_comment', ['reply_to' => 18] + self::ARGS)['body']->result;
		$missing = $this->gate->call('deck_create_comment', ['reply_to' => 99] + self::ARGS)['body']->result;
		self::assertTrue($foreign->isError);
		self::assertEquals($foreign, $missing);
		self::assertSame(0, $this->writes);
		$this->failReadback = true;
		$this->gate->grant('deck', 'comments.read', false);
		$result = $this->payload('deck_create_comment', self::ARGS + ['plan_state' => $plan->plan_state, 'confirm' => true]);
		self::assertFalse($result['confirmed']);
		self::assertSame("Could not confirm whether Deck saved this change; check the card's comments in Deck before trying again.", $result['message']);
		self::assertSame(1, $this->writes);
		self::assertArrayNotHasKey('comment', $result);
	}

	/** @return void Freeze edit, confirmation and access refusals. */
	public function testEditCommentFlow(): void {
		$this->runChangeFlow('edit', static fn (): array => ['card_id' => 70, 'comment_id' => 11, 'message' => 'Now mentions @bob']);
		self::assertSame('Now mentions @bob', $this->rows[11]['message']);
	}

	/** @return void Freeze deletion and exercise denial using another valid target afterwards. */
	public function testDeleteCommentFlow(): void {
		$this->runChangeFlow('delete', fn (): array => ['card_id' => 70, 'comment_id' => isset($this->rows[11]) ? 11 : 12]);
		self::assertArrayNotHasKey(11, $this->rows);
		self::assertArrayHasKey(12, $this->rows);
	}

	/** @param string $verb Tool and transcript verb.
	 * @param \Closure(): array<string,mixed> $arguments Current valid target.
	 * @return void Checks the native ledger across all confirmation and denial steps. */
	private function runChangeFlow(string $verb, \Closure $arguments): void {
		$flow = (new CriticalFlow(
			$verb . '-comment', 'deck_' . $verb . '_comment', 'deck', 'comments.write', $arguments,
			fn (): array => ['rows' => $this->rows, 'writes' => $this->writes],
		))->changing(function (): void {
			$this->rows[11]['message'] = 'Updated in Deck';
		})->hiding(function (): void {
			$this->protected = true;
		}, function (): void {
			$this->protected = false;
		});
		(new FlowRunner($this, $this->gate, 'deck'))->run($flow);
		self::assertSame(1, $this->writes);
	}

	/** @return void Nextcloud refuses to edit an orphaned reply before writing. */
	public function testEditingReplyWithDeletedParentReportsUnchangedText(): void {
		$this->rows[12]['parent'] = 404;
		$this->failBeforeChange = true;
		$result = $this->confirmedChange('deck_edit_comment', ['comment_id' => 12, 'message' => 'Edited']);
		self::assertFalse($result['confirmed']);
		self::assertFalse($result['changed']);
		self::assertSame('Nothing was changed. Nextcloud cannot edit a reply after its parent comment was deleted.', $result['message']);
		self::assertSame('Existing reply', $this->rows[12]['message']);
		self::assertSame(0, $this->writes);
	}

	/** @return void The verified edit and deletion are reported with warnings when Deck throws after saving. */
	public function testNativeExceptionsAfterSaveStillReturnVerifiedEffects(): void {
		$this->failAfterChange = true;
		$warning = ['The comment change was saved, but Deck reported an error.'];
		$edit = $this->confirmedChange('deck_edit_comment', ['message' => 'Edited']);
		self::assertTrue($edit['confirmed']);
		self::assertSame('Edited', $edit['comment']['message']);
		self::assertSame($warning, $edit['warnings']);
		$delete = $this->confirmedChange('deck_delete_comment');
		self::assertTrue($delete['confirmed']);
		self::assertTrue($delete['deleted']);
		self::assertSame($warning, $delete['warnings']);
		self::assertSame(2, $this->writes);
	}

	/** @return void A native exception and an unverifiable read-back cannot claim a saved change. */
	public function testNativeExceptionsBeforeSaveDoNotConfirmTheChange(): void {
		$this->failBeforeChange = true;
		$expected = ['confirmed' => false, 'changed' => false, 'message' => 'Nothing was changed. Deck reported an error.'];
		self::assertSame($expected, $this->confirmedChange('deck_edit_comment', ['message' => 'Edited']));
		self::assertSame($expected, $this->confirmedChange('deck_delete_comment'));
		$this->failReadback = true;
		$uncertain = $this->confirmedChange('deck_delete_comment');
		self::assertFalse($uncertain['confirmed']);
		self::assertArrayNotHasKey('changed', $uncertain);
		self::assertStringContainsString('Could not confirm', $uncertain['message']);
		self::assertSame(0, $this->writes);
	}

	/** @return void An edit that cannot be read back is unconfirmed and does not claim that nothing changed. */
	public function testAnEditThatCannotBeReadBackIsUnconfirmed(): void {
		$args = ['card_id' => 70, 'comment_id' => 11, 'message' => 'Edited'];
		$plan = $this->gate->call('deck_edit_comment', $args)['body']->result->structuredContent;
		$this->failReadback = true;
		$receipt = self::incompleteAnswer(fn (): array => $this->payload('deck_edit_comment', $args + ['confirm' => true, 'plan_state' => $plan->plan_state]));
		self::assertFalse($receipt['confirmed']);
		self::assertArrayNotHasKey('changed', $receipt);
	}

	/** @return void A nominally successful delete still needs the comment to disappear. */
	public function testDeleteIsUnconfirmedWhileTheCommentRemains(): void {
		$this->leaveDeletedComment = true;
		$result = $this->confirmedChange('deck_delete_comment');
		self::assertFalse($result['confirmed']);
		self::assertStringContainsString('Could not confirm', $result['message']);
		self::assertArrayHasKey(11, $this->rows);
	}

	/** @param string $tool Comment mutation.
	 * @param array<string,mixed> $fields Argument overrides.
	 * @return array<string,mixed> Result of confirming the latest plan. */
	private function confirmedChange(string $tool, array $fields = []): array {
		$args = $fields + ['card_id' => 70, 'comment_id' => 11];
		$plan = $this->gate->call($tool, $args)['body']->result->structuredContent;
		return $this->payload($tool, $args + ['confirm' => true, 'plan_state' => $plan->plan_state]);
	}

	/** @return void Edit and delete require the exact approved plan and verify native effects. */
	public function testOwnCommentChangeOnSharedBoard(): void {
		$this->boardOwner = 'board-owner';
		$this->gate->grant('deck', 'comments.read', false);
		$target = ['card_id' => 70, 'comment_id' => 11];
		$edit = $target + ['message' => "New\u{200B} wording @bob"];
		$plan = $this->gate->call('deck_edit_comment', $edit)['body']->result->structuredContent;
		self::assertTrue($plan->requiresSharedConfirmation);
		self::assertSame('Unsafe� text', $plan->before_message);
		self::assertSame('New� wording @bob', $plan->message);
		self::assertEquals([(object)['type' => 'user', 'id' => 'bob']], $plan->mentions);
		self::assertSame([], $plan->notified_mentions);
		$approval = ['confirm' => true, 'plan_state' => $plan->plan_state];
		$this->gate->call('deck_edit_comment', $edit + $approval);
		self::assertSame(0, $this->writes);
		$this->rows[11]['message'] = 'Changed elsewhere';
		$this->gate->call('deck_edit_comment', $edit + $approval + ['confirm_shared' => true]);
		self::assertSame(0, $this->writes);
		$plan = $this->gate->call('deck_edit_comment', $edit)['body']->result->structuredContent;
		$done = $this->payload('deck_edit_comment', $edit + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan->plan_state]);
		self::assertTrue($done['confirmed']);
		self::assertSame($edit['message'], $this->rows[11]['message']);
		self::assertSame('New� wording @bob', $done['comment']['message']);

		$this->rows[12]['parent'] = 11;
		$preview = $this->gate->call('deck_delete_comment', $target)['body']->result;
		self::assertStringContainsString('Replies remain on the card.', $preview->content[0]->text);
		$deleted = $this->payload('deck_delete_comment', $target + [
			'confirm' => true, 'confirm_shared' => true, 'plan_state' => $preview->structuredContent->plan_state,
		]);
		self::assertSame(['confirmed' => true, 'card_id' => 70, 'comment_id' => 11, 'deleted' => true], $deleted);
		self::assertArrayNotHasKey(11, $this->rows);
		self::assertSame(11, $this->rows[12]['parent']);
		self::assertSame(2, $this->writes);
	}

	/** @return void Missing, foreign and other-author comments share a refusal without writes. */
	public function testChangesRefuseMissingForeignAndOtherAuthorComments(): void {
		$this->otherAuthorId = 11;
		foreach (['deck_edit_comment' => ['message' => 'Edited'], 'deck_delete_comment' => []] as $tool => $fields) {
			$arguments = ['card_id' => 70] + $fields;
			$missing = $this->gate->call($tool, $arguments + ['comment_id' => 99])['body']->result;
			self::assertTrue($missing->isError);
			foreach ([11, 18] as $id) {
				self::assertEquals($missing, $this->gate->call($tool, $arguments + ['comment_id' => $id])['body']->result);
			}
		}
		self::assertSame(0, $this->writes);
	}

	/** @param string $tool Published tool. @param array<string,mixed> $arguments MCP arguments.
	 * @return array<string,mixed> JSON payload of a read or completed call. */
	private function payload(string $tool, array $arguments): array {
		$reply = $this->gate->call($tool, $arguments)['body'];
		return json_decode($reply->result->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
	}

	/** @param IAppManager $apps App admission.
	 * @param DeckCapabilities $capability Lazy native API capability.
	 * @return DeckModule Real application module with per-operation wiring. */
	private function module(IAppManager $apps, DeckCapabilities $capability): DeckModule {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn($this->scope);
		$rules = $this->createMock(IAppConfig::class);
		$rules->method('hasKey')->willReturn(true);
		$rules->method('getValueString')->willReturn((new CardRuleCodec())->encode(new CardRuleDocument([], $this->protected
			? [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)] : [])));
		$inner = $this->createMock(DeckGatewayInterface::class);
		$inner->method('cardBoardId')->willReturnCallback(static fn (string $actor, int $id): int =>
			$id === 99 ? throw new NoPermissionException() : intdiv($id, 10));
		$scope = new BoardScope($policy, new NoCollectionExclusions(), new CardRuleEnforcement(new CardRuleConfig($rules)));
		$gateway = new ScopedDeckGateway($inner, $scope, $this->createMock(ParentBoards::class));
		$session = $this->createMock(ISession::class);
		$session->method('get')->with('user_id')->willReturn(self::ACTOR);
		$native = $this->container($this->nativeServices());
		$comments = new DeckComments($native, $session);
		$logger = new NullLogger();
		$config = $this->gate->config();
		$execution = new DeckExecutionContext($native, $apps, $logger, $this->createMock(IURLGenerator::class),
			$this->createMock(ITimeFactory::class), config: $config, session: $session, capabilities: $capability);
		$prepare = new CommentPreparation($gateway, $comments, new DeckCommentAudience($native, $session), new PlanState($config));
		$changes = new DeckCommentChanges($native, $session);
		$changePlans = new CommentChangePreparation($gateway, $changes, $comments, new DeckCommentAudience($native, $session), new PlanState($config));
		$change = new CommentChange($changePlans, $gateway, $changes, $comments, $logger);
		return new DeckModule($this->container([
			EditComment::class => new EditComment(new EditCommentHandler($gateway, $logger, $change), new EditCommentPreview($execution, $changePlans)),
			DeleteComment::class => new DeleteComment(new DeleteCommentHandler($gateway, $logger, $change), new DeleteCommentPreview($execution, $changePlans)),
			ListComments::class => new ListComments(new ListCommentsHandler($gateway, $logger, $comments)),
			CreateComment::class => new CreateComment(new CreateCommentHandler($gateway, $logger, $comments, $prepare),
				new CreateCommentPreview($execution, $prepare)),
		]), new DeckGuideNotes($capability));
	}

	/** @param array<class-string,object> $services Exact services used by the request.
	 * @return ContainerInterface Throws if any other service, including Notifications, is used. */
	private function container(array $services): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id] ?? throw new RuntimeException($id));
		return $container;
	}

	/** @return array<class-string,object> Only the native APIs the feature is allowed to call. */
	private function nativeServices(): array {
		$boards = $this->createMock(BoardMapper::class);
		$boards->method('find')->with(7, false, true)->willReturn(new Board(['id' => 7, 'owner' => $this->boardOwner,
			'title' => $this->boardTitle, 'acl' => [new Acl(['participant' => $this->member])]]));
		$native = $this->createMock(CommentService::class);
		$native->method('getFormatted')->willReturnCallback(function (int $card, int $id): array {
			if (($this->rows[$id]['card'] ?? null) !== $card) {
				throw new \OCA\Deck\NotFoundException();
			}
			return ['actorDisplayName' => 'Alice', 'mentions' => $this->nativeMentions($this->rows[$id]['message'], true)];
		});
		$native->method('create')->willReturnCallback(function (int $card, string $message, int $parent): DataResponse {
			$id = max(array_keys($this->rows)) + 1;
			$this->rows[$id] = ['card' => $card, 'message' => $message, 'parent' => $parent];
			$this->writes++;
			return new DataResponse(['id' => $id]);
		});
		$native->method('update')->willReturnCallback(function (int $card, int $id, string $message): DataResponse {
			self::assertSame($card, $this->rows[$id]['card']);
			if ($this->failBeforeChange) {
				throw new \OCP\Comments\NotFoundException();
			}
			$this->rows[$id]['message'] = $message;
			$this->writes++;
			if ($this->failAfterChange) {
				throw new RuntimeException('Update listener failed');
			}
			return new DataResponse(['id' => $id]);
		});
		$native->method('delete')->willReturnCallback(function (int $card, int $id): DataResponse {
			self::assertSame($card, $this->rows[$id]['card']);
			if ($this->failBeforeChange) {
				throw new RuntimeException('Native delete failed');
			}
			if (!$this->leaveDeletedComment) {
				unset($this->rows[$id]);
				$this->writes++;
			}
			if ($this->failAfterChange) {
				throw new RuntimeException('Delete listener failed');
			}
			return new DataResponse([]);
		});
		$manager = $this->createMock(ICommentsManager::class);
		$manager->method('create')->willReturnCallback(fn (): IComment => $this->comment(0, ['card' => 70, 'message' => self::ARGS['message'], 'parent' => 0]));
		$manager->method('get')->willReturnCallback(fn (string $id): IComment => $this->comment((int)$id, $this->rows[(int)$id] ?? throw new \OCP\Comments\NotFoundException()));
		$manager->method('getCommentsWithVerbForObjectSinceComment')->willReturnCallback(
			function (string $type, string $card, array $verbs, int $cursor, string $order, int $limit, bool $inclusive): array {
				self::assertSame(['deckCard', '70', ['comment'], 'desc'], [$type, $card, $verbs, $order]);
				if ($inclusive && $this->failReadback) {
					throw new RuntimeException('read-back failed after the write');
				}
				$rows = array_filter($this->rows, static fn (array $row, int $id): bool =>
					$row['card'] === (int)$card && ($cursor === 0 || $id < $cursor || ($inclusive && $id === $cursor)), ARRAY_FILTER_USE_BOTH);
				krsort($rows);
				$rows = array_slice($rows, 0, $limit, true);
				return array_map($this->comment(...), array_keys($rows), array_values($rows));
			});
		return [BoardMapper::class => $boards, CommentService::class => $native, ICommentsManager::class => $manager,
			BoardService::class => $this->createMock(BoardService::class), IUserManager::class => $this->createMock(IUserManager::class)];
	}

	/** @param int $id Native row ID.
	 * @param array{card:int,message:string,parent:int} $row Stored data.
	 * @return IComment Native comment double. */
	private function comment(int $id, array $row): IComment {
		$comment = $this->createMock(IComment::class);
		$comment->method('setMessage')->willReturnSelf();
		$comment->method('getId')->willReturn((string)$id);
		$comment->method('getObjectId')->willReturn((string)$row['card']);
		$comment->method('getObjectType')->willReturn('deckCard');
		$comment->method('getVerb')->willReturn('comment');
		$comment->method('getParentId')->willReturn((string)$row['parent']);
		$comment->method('getActorId')->willReturn($id === $this->otherAuthorId ? 'other-author' : self::ACTOR);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getCreationDateTime')->willReturn(new DateTime('@100'));
		$comment->method('getMessage')->willReturn($row['message']);
		$comment->method('getMentions')->willReturn($this->nativeMentions($row['message'], false));
		return $comment;
	}

	/** @param string $message Comment text.
	 * @param bool $formatted Whether to return the Deck receipt format.
	 * @return list<array<string,string>> One account mention as exposed by native APIs. */
	private function nativeMentions(string $message, bool $formatted): array {
		if (!str_contains($message, '@bob')) {
			return [];
		}
		return $formatted ? [['mentionType' => 'user', 'mentionId' => 'bob', 'mentionDisplayName' => 'Bob']]
			: [['type' => 'user', 'id' => 'bob']];
	}
}
