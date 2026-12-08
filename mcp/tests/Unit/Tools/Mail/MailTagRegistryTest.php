<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\{ArgumentGrants, ToolRegistry, UnknownToolException};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\{IUser, IUserManager};
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;

/** Both tag grants are enforced at the real protocol boundary, before validation and again on confirmation. */
final class MailTagRegistryTest extends TestCase {
	/** @return void A broken catalogue is an error, never an empty success or an unguarded search. */
	public function testCatalogueFailurePropagatesWithoutNativeSearchOrResults(): void {
		[$registry, $policy, $app] = $this->scene();
		$policy->setGrant('alice', 'mail', 'messages', true);
		$failure = new \RuntimeException('tag catalogue unavailable');
		$app->tags()->lookupFailure = $failure;
		try {
			\OCA\Mcp\Modules\Mail\Integration\MailTagGateway::ownsSearchTag($app, 'alice', 1);
			self::fail('catalogue failure must propagate');
		} catch (\RuntimeException $error) { self::assertSame($failure, $error); }
		$result = $registry->call('mail_search_messages', ['account_id' => 11, 'tag' => 1], 'alice');
		self::assertTrue($result['isError']);
		self::assertArrayNotHasKey('messages', $result);
		self::assertStringNotContainsString('tag catalogue unavailable', $result['content'][0]['text']);
		self::assertNotContains('MessageMapper::findIdsByQuery', $app->journal->getArrayCopy());
	}

	/** @return void A colleague's tag on the same Message-ID cannot filter the actor's messages. */
	public function testForeignAndMissingSearchTagsHaveTheSameEmptyEnvelopeWithoutQueries(): void {
		[$registry, $policy, $app] = $this->scene();
		$policy->setGrant('alice', 'mail', 'messages', true);
		$app->tags()->links['bob:<m7@example.com>'] = [9];
		$answers = [];
		foreach ([9, 999] as $tag) {
			$app->journal->exchangeArray([]);
			$answers[] = $registry->call('mail_search_messages', ['account_id' => 11, 'tag' => $tag], 'alice');
			self::assertNotContains('MessageMapper::findIdsByQuery', $app->journal->getArrayCopy());
			self::assertSame([], json_decode($answers[array_key_last($answers)]['content'][0]['text'], true)['messages']);
		}
		self::assertSame($answers[0], $answers[1]);
	}

	/** @return void A tag grant alone cannot read a message through the preview, even with malformed arguments. */
	public function testMessagesGrantIsRequiredBeforeValidationInBothPhases(): void {
		[$registry, $policy, $app] = $this->scene();
		$policy->setGrant('alice', 'mail', 'tags', true);
		foreach ([false, true] as $confirm) {
			$result = $registry->call('mail_set_tags', ['message_id' => 'invalid', 'add' => [], 'confirm' => $confirm], 'alice');
			self::assertTrue($result['isError']);
			self::assertSame(ArgumentGrants::message('message_id', 'mail.messages'), $result['content'][0]['text']);
		}
		self::assertSame([], $app->tags()->attempts);
	}

	/** @return void Reading alone cannot preview or execute a tag write. */
	public function testMessagesGrantAloneNeverWritesTags(): void {
		[$registry, $policy] = $this->scene();
		$policy->setGrant('alice', 'mail', 'messages', true);
		$this->expectException(UnknownToolException::class);
		$registry->call('mail_set_tags', ['message_id' => 7, 'add' => [1]], 'alice');
	}

	/** @return void The plan has no effects; a revoked read grant blocks the confirmed write. */
	public function testRevocationAfterThePlanPreventsTheNativeEffect(): void {
		[$registry, $policy, $app] = $this->scene();
		$policy->setGrant('alice', 'mail', 'messages', true);
		$policy->setGrant('alice', 'mail', 'tags', true);
		$args = ['message_id' => 7, 'add' => [1]];
		$plan = $registry->call('mail_set_tags', $args, 'alice')['structuredContent'];
		self::assertTrue($plan['requiresConfirmation']);
		self::assertSame([], $app->tags()->attempts);
		$policy->setGrant('alice', 'mail', 'messages', false);
		$result = $registry->call('mail_set_tags', $args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice');
		self::assertTrue($result['isError']);
		self::assertSame([], $app->tags()->attempts);
	}

	/** @return array{ToolRegistry,GrantPolicy,FakeMailMessageApp} Real registry with strict native doubles. */
	private function scene(): array {
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Work', 'alice@example.com')->withFolder(11, ['id' => 1, 'name' => 'INBOX'])->withMessage(1, ['id' => 7]);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$apps->method('getAppVersion')->willReturn('5.12.5');
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		$module = MailMessageToolsRegistryTest::module($this, $app, '5.12.5', $policy);
		return [new ToolRegistry([$module], $policy, $apps, $users, new NullLogger()), $policy, $app];
	}
}
