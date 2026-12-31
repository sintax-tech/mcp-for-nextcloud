<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Presentation\MailTagMessages;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Existing tags through the real registry, native Mail services and the local IMAP fixture. */
#[Group('mail')]
final class McpMailTagsTest extends IntegrationTestCase {
	use MailCellRows;

	/** @return void Only the pinned Mail cells provision the IMAP/SMTP fixture. */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') { $this->markTestSkipped('Mail cell only'); }
	}

	/** @return void Restore fixture grants and scope; do not affect other projects or the shared runtime. */
	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			$this->scope(null);
			foreach (['tags', 'read'] as $operation) { Server::get(GrantPolicy::class)->setGrant(MailActor::ALICE, 'mail', $operation, false); }
		}
		parent::tearDown();
	}

	/** @return void A native keyword changes only the selected message; native Message-ID links reach its other copies, without disclosing them. */
	public function testExistingTagsArePlannedAppliedSearchedAndRemovedNatively(): void {
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(MailActor::ALICE, 'mail', 'read', true);
		$fixture = MailActor::run(MailActor::ALICE, 'reply-fixture', []);
		$tag = MailActor::run(MailActor::ALICE, 'tag-fixture', []);
		$source = $fixture['messages'][$fixture['source']];
		$outside = $fixture['messages'][$fixture['outside']];
		$this->scope(['mailbox:' . $fixture['accountId'] . ':' . $source['mailboxId']]);
		$catalog = $this->decoded($this->call('mail_list_tags', ['account_id' => $fixture['accountId']]));
		self::assertContains($tag['id'], array_column($catalog['tags'], 'id'));
		$args = ['message_id' => $source['id'], 'add' => [$tag['id']]];
		self::assertSame(['refused' => true], $this->call('mail_set_tags', $args), 'tag write starts denied');
		$policy->setGrant(MailActor::ALICE, 'mail', 'tags', true);
		$imap = $this->imap();
		try {
			$before = $imap->state();
			$plan = $this->call('mail_set_tags', $args)['structuredContent'];
			self::assertSame([], array_values(array_filter($plan['before'], static fn (array $t): bool => $t['id'] === $tag['id'])));
			self::assertContains(MailTagMessages::copies(), array_column($plan['warnings'], 'message'));
			self::assertContains(MailTagMessages::keywordPlan(), array_column($plan['warnings'], 'message'));
			self::assertSame($before, $imap->state(), 'preview sends no STORE');
			$confirmed = $args + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]];
			$modern = getenv('MCP_IT_MAIL_VERSION') === '6.0.1';
			if ($modern) {
				$readOnly = new ImapProxy($fixture['accountId'], readOnly: true);
				try {
					$refused = $this->call('mail_set_tags', $confirmed);
					self::assertTrue($refused['isError'] ?? false);
					self::assertStringContainsString(MailTagMessages::readOnly(), $refused['content'][0]['text']);
					self::assertSame(0, $readOnly->count('store'));
				} finally { $readOnly->close(); }
			}
			$proxy = new ImapProxy($fixture['accountId']);
			try {
				$done = $this->decoded($this->call('mail_set_tags', $confirmed));
				self::assertSame(1, $proxy->count('connect'));
				self::assertSame(1, $proxy->count('store'));
			} finally { $proxy->close(); }
			self::assertSame('verified', $done['outcome']);
			self::assertContains($tag['id'], array_column($done['tags'], 'id'));
			self::assertSame($modern ? 'verified' : 'unverified', $done['imapKeywords']);
			self::assertContains($modern ? MailTagMessages::keywordsVerified() : MailTagMessages::local(), $done['notes']);
			$after = $imap->state();
			self::assertContains(strtolower($tag['imapLabel']), array_map('strtolower', $after[$fixture['source']]['flags'][$source['uid']]));
			self::assertSame($before[$fixture['outside']], $after[$fixture['outside']], 'no keyword is written on another copy');
			$copy = MailActor::run(MailActor::ALICE, 'tag-read', ['messageId' => $outside['id']]);
			self::assertContains($tag['id'], array_column($copy['tags'], 'id'), 'native user-wide Message-ID association, even outside selection');
			$search = $this->decoded($this->call('mail_search_messages', ['account_id' => $fixture['accountId'], 'tag' => $tag['id']]));
			self::assertContains($source['id'], array_column($search['messages'], 'id'));
			self::assertNotContains($outside['id'], array_column($search['messages'], 'id'), 'search never expands the selected folder');
			$bobTag = MailActor::run(MailActor::BOB, 'tag-fixture', []);
			MailActor::run(MailActor::BOB, 'tag-link-fixture', ['messageIdHeader' => $fixture['parent'], 'tagId' => $bobTag['id']]);
			$foreignSearch = $this->call('mail_search_messages', ['account_id' => $fixture['accountId'], 'tag' => $bobTag['id']]);
			$missingSearch = $this->call('mail_search_messages', ['account_id' => $fixture['accountId'], 'tag' => 2147483647]);
			self::assertSame([], $this->decoded($foreignSearch)['messages']);
			self::assertSame($missingSearch, $foreignSearch, 'another user tag on the same Message-ID is indistinguishable from missing');
			$hidden = $this->call('mail_set_tags', ['message_id' => $outside['id'], 'add' => [$tag['id']]]);
			$missing = $this->call('mail_set_tags', ['message_id' => 2147483647, 'add' => [$tag['id']]]);
			self::assertSame($missing, $hidden, 'outside selection and nonexistent are identical');
			$remove = ['message_id' => $source['id'], 'remove' => [$tag['id']]];
			$plan = $this->call('mail_set_tags', $remove)['structuredContent'];
			$done = $this->decoded($this->call('mail_set_tags', $remove + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]));
			self::assertSame('verified', $done['outcome']);
			self::assertNotContains($tag['id'], array_column($done['tags'], 'id'));
			self::assertNotContains(strtolower($tag['imapLabel']), array_map('strtolower', $imap->state()[$fixture['source']]['flags'][$source['uid']]));
		} finally { $imap->close(); }
	}

	/** @param string $tool Published name. @param array<string,mixed> $args Request. @return array<string,mixed> Registry envelope. */
	private function call(string $tool, array $args): array { return MailActor::run(MailActor::ALICE, 'calls', ['calls' => [[$tool, $args]]])[0]['result']; }
	/** @param list<string>|null $items Selected native identities. @return void */
	private function scope(?array $items): void { Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', MailActor::ALICE, 'mail', $items); }
}
