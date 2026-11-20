<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\ToolReply;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * Reply through Basic and Bearer: native threading, SMTP, Sent, cross-folder Answered and revalidated grants.
 * The harness Dovecot has no ACL plugin: the native myAcls-without-w exclusion is not exercised here.
 */
#[Group('mail')]
final class McpMailReplyHttpTest extends ExclusionTestCase {
	use MailCellRows;
	use MailEndpointTools;
	use MailSinkSessions;

	/** Tool under test. */
	private const TOOL = 'mail_reply_message';

	/** @return void enter only the disposable Mail cell */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Opt-in disposable Mail cell only');
		}
	}

	/** @return void leave Mail grants as the other tests expect */
	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			foreach (['reply', 'messages', 'send', 'draft'] as $operation) {
				Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', $operation, false);
			}
		}
		parent::tearDown();
	}

	/** @return void one confirmed call sends one native reply, even though its Answered effect reaches other folders */
	public function testReplyThreadsAndFlagsNativeCopiesThroughBothCredentials(): void {
		$policy = Server::get(GrantPolicy::class);
		$policy->setGrant(self::ALICE, 'mail', 'messages', true);
		$policy->setGrant(self::ALICE, 'mail', 'send', false);
		$policy->setGrant(self::ALICE, 'mail', 'draft', false);
		foreach (['basic', 'bearer'] as $kind) {
			$fixture = MailActor::run(self::ALICE, 'reply-fixture');
			$foreign = MailActor::run(self::BOB, 'reply-fixture', ['parent' => $fixture['parent']]);
			$policy->setGrant(self::ALICE, 'mail', 'reply', true);
			$tool = array_values(array_filter($this->toolsList($kind), static fn (array $t): bool => $t['name'] === self::TOOL));
			$this->assertCount(1, $tool);
			$this->assertFalse($tool[0]['annotations']['readOnlyHint']);
			$client = $this->mcp(self::ALICE, $kind);
			$source = $fixture['messages'][$fixture['source']];
			$arguments = ['message_id' => $source['id'], 'body' => "Approved reply over $kind.", 'reply_all' => true,
				'cc' => ['ALICE@example.com', 'extra@example.com'], 'bcc' => ['team@example.org', 'blind@example.net']];
			$imap = $this->imap();
			$bob = new ImapProbe((string)getenv('MCP_IT_IMAP_HOST'), (int)getenv('MCP_IT_IMAP_PORT'), 'bob', (string)getenv('MCP_IT_IMAP_PASSWORD'));
			try {
				$before = $imap->state();
				$this->assertContains('\\Drafts', $before['Drafts']['attributes'], 'the skipped copy is in a native Drafts folder');
				$this->assertContains('\\Sent', $before['Sent']['attributes'], 'the skipped copy is in a native Sent folder');
				$foreignBefore = $bob->state();
				$cache = $this->cacheHash($fixture['accountId']);
				$foreignCache = $this->cacheHash($foreign['accountId']);
				$outbox = $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id');
				$sessions = count($this->sinkSessions());
				$plan = $client->tool(self::TOOL, $arguments);
				$this->assertTrue($plan->ok(), $plan->describe());
				$p = $plan->structured();
				$this->assertTrue($p['requiresConfirmation']);
				$this->assertSame(['messageId' => $source['id'], 'mailboxId' => $source['mailboxId'], 'subject' => 'Reply native fixture'], $p['answers']);
				$this->assertContains(MailReplyMessages::answeredCopies(), $p['notes']);
				$this->assertStringNotContainsString($fixture['outside'], $plan->fingerprint(), 'the warning never names other folders');
				$this->assertSame(['desk@example.com', 'team@example.org'], $p['mail']['to']);
				$this->assertSame(['carol@example.com', 'copy@example.com', 'extra@example.com'], $p['mail']['cc']);
				$this->assertSame(['blind@example.net'], $p['mail']['bcc']);
				$this->assertSame($before, $imap->state(), 'preview has no IMAP effects');
				$this->assertSame($cache, $this->cacheHash($fixture['accountId']), 'preview changes no cached row');
				$this->assertSame($outbox, $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id'));
				$this->assertSame($sessions, count($this->sinkSessions()), 'preview reaches no SMTP server');

				$done = $client->tool(self::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $p[PlanState::ARGUMENT]]);
				$this->assertTrue($done->ok(), $done->describe());
				$receipt = $done->json();
				$this->assertSame(['sent', true, true, $source['id'], $fixture['accountId']],
					[$receipt['outcome'], $receipt['sent'], $receipt['copiedToSent'], $receipt['answeredMessageId'], $receipt['accountId']]);
				$new = $this->newSinkSessions($sessions, 2);
				$this->assertCount(1, $new, 'one confirmed call, exactly one SMTP session');
				$this->assertSame('alice@example.com', $new[0]['from']);
				$this->assertEqualsCanonicalizing(['desk@example.com', 'team@example.org', 'carol@example.com', 'copy@example.com', 'extra@example.com', 'blind@example.net'], array_column($new[0]['rcpt'], 'address'));
				$this->assertTrue($new[0]['data'] && $new[0]['answered']);
				$raw = (string)$new[0]['message'];
				foreach (['In-Reply-To', 'References'] as $header) {
					$this->assertSame($fixture['parent'], self::header($raw, $header), "$header contains the parent alone");
				}
				$this->assertSame($receipt['messageIdHeader'], self::header($raw, 'Message-ID'));
				$this->assertSame('Re: Reply native fixture', self::header($raw, 'Subject'));
				$this->assertStringContainsString('alice@example.com', (string)self::header($raw, 'From'));
				$this->assertSame(null, self::header($raw, 'Bcc'));
				$this->assertStringNotContainsString('original-hidden@example.org', $raw);
				$this->assertStringNotContainsString('blind@example.net', $raw);
				$this->assertStringNotContainsString('Original unquoted body.', $raw);
				$this->assertStringContainsString($arguments['body'], (string)\Horde_Mime_Part::parseMessage($raw)->getContents());

				$after = $imap->state();
				$this->assertSame($before['Sent']['exists'] + 1, $after['Sent']['exists']);
				$copies = array_values(array_diff(array_keys($after['Sent']['flags']), array_keys($before['Sent']['flags'])));
				$this->assertCount(1, $copies, 'exactly one new UID in Sent');
				$sent = $imap->raw('Sent', (int)$copies[0]);
				$this->assertSame($receipt['messageIdHeader'], self::header($sent, 'Message-ID'));
				$this->assertSame($fixture['parent'], self::header($sent, 'In-Reply-To'));
				$this->assertSame($fixture['parent'], self::header($sent, 'References'));
				$this->assertSame('blind@example.net', self::header($sent, 'Bcc'));
				foreach ($fixture['messages'] as $folder => $message) {
					$answered = !in_array($folder, ['Sent', 'Drafts'], true);
					$this->assertNotContains('\\Answered', $before[$folder]['flags'][$message['uid']]);
					$this->assertSame($answered, in_array('\\Answered', $after[$folder]['flags'][$message['uid']], true), "$folder: native Answered rule");
					$this->assertSame($answered, (bool)$this->select('mail_messages', 'id', $message['id'], 'id')[0]['flag_answered']);
				}
				$this->assertSame(array_diff_key($before, array_flip(['Sent', $fixture['source'], $fixture['outside']])),
					array_diff_key($after, array_flip(['Sent', $fixture['source'], $fixture['outside']])), 'unrelated folders and Drafts stay unchanged');
				$this->assertSame($outbox, $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id'));
				$this->assertSame($foreignBefore, $bob->state(), 'the same Message-ID in another account is untouched');
				$this->assertSame($foreignCache, $this->cacheHash($foreign['accountId']));
			} finally {
				$imap->close();
				$bob->close();
			}
		}
	}

	/** @return void neither the old send grant nor a grant revoked after preview can authorize a reply */
	public function testEndpointRechecksBothReplyAndMessagesGrants(): void {
		$policy = Server::get(GrantPolicy::class);
		foreach (['basic', 'bearer'] as $kind) {
			$fixture = MailActor::run(self::ALICE, 'reply-fixture');
			$args = ['message_id' => $fixture['messages'][$fixture['source']]['id'], 'body' => 'Never sent.'];
			$client = $this->mcp(self::ALICE, $kind);
			$policy->setGrant(self::ALICE, 'mail', 'send', false);
			$policy->setGrant(self::ALICE, 'mail', 'messages', true);
			$policy->setGrant(self::ALICE, 'mail', 'reply', false);
			$withoutReply = $client->tool(self::TOOL, $args);
			$this->assertUnknownTool($withoutReply);
			$policy->setGrant(self::ALICE, 'mail', 'send', true);
			$this->assertNotContains(self::TOOL, array_column($this->toolsList($kind), 'name'));
			$this->assertUnknownTool($client->tool(self::TOOL, $args));
			foreach (['reply', 'messages'] as $revoked) {
				$policy->setGrant(self::ALICE, 'mail', 'reply', true);
				$policy->setGrant(self::ALICE, 'mail', 'messages', true);
				$plan = $client->tool(self::TOOL, $args);
				$this->assertTrue($plan->ok(), $plan->describe());
				$policy->setGrant(self::ALICE, 'mail', $revoked, false);
				$imap = $this->imap();
				try {
					$before = [$imap->state(), $this->cacheHash($fixture['accountId']), $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id'), count($this->sinkSessions())];
					$refused = $client->tool(self::TOOL, $args + ['confirm' => true, PlanState::ARGUMENT => $plan->structured()[PlanState::ARGUMENT]]);
					if ($revoked === 'reply') {
						$this->assertUnknownTool($refused);
					} else {
						$this->assertSame(200, $refused->status);
						$this->assertSame(['content' => [['type' => 'text', 'text' => MailReplyMessages::needsMessages()]], 'isError' => true], $refused->result(), "$kind: messages revoked");
					}
					usleep(300_000); // The sink logs after fclose; a refusal must not hide a late SMTP session.
					$this->assertSame($before, [$imap->state(), $this->cacheHash($fixture['accountId']), $this->select('mail_local_messages', 'account_id', $fixture['accountId'], 'id'), count($this->sinkSessions())]);
				} finally {
					$imap->close();
				}
			}
		}
	}

	/**
	 * @param ToolReply $reply call without the reply grant, including send-only and a revoked confirmation
	 * @return void require the specific hidden-tool refusal rather than treating every JSON-RPC error as equivalent
	 */
	private function assertUnknownTool(ToolReply $reply): void {
		$this->assertSame(200, $reply->status, $reply->describe());
		$this->assertSame(-32602, $reply->body['error']['code'] ?? null);
		$this->assertSame('Unknown tool', $reply->body['error']['message'] ?? null);
		$this->assertSame('unknown tool; use one listed by tools/list', $reply->body['error']['data']['rule'] ?? null);
	}

	/**
	 * @param string $raw native SMTP or IMAP message
	 * @param string $name header to read
	 * @return string|null unfolded value; duplicate headers fail the assertion
	 */
	private static function header(string $raw, string $name): ?string {
		$headers = explode("\r\n\r\n", $raw, 2)[0];
		$headers = preg_replace('/\r\n[ \t]+/', ' ', $headers);
		preg_match_all('/^' . preg_quote($name, '/') . ':[ \t]*(.*)$/mi', (string)$headers, $matches);
		self::assertLessThanOrEqual(1, count($matches[1]), "only one $name header");
		return isset($matches[1][0]) ? trim($matches[1][0]) : null;
	}
}
