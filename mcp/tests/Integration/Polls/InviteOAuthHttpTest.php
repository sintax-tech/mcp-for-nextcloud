<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use OCA\Mcp\Tests\Integration\Mail\MailSinkSessions;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Native invitation markers are not delivery proof: this OAuth scene also requires the existing disposable SMTP sink. */
#[Group('polls')]
final class InviteOAuthHttpTest extends OAuthPollsTestCase {
	use MailSinkSessions;

	/** @return void Preview/revocation notify/send nothing; one confirmed individual invite reaches one local recipient and the native inbox. */
	public function testOAuthInvitationReachesTheLocalSinkExactlyOnce(): void {
		if (getenv('MCP_IT_WITH_POLLS') !== '1' || getenv('MCP_IT_WITH_MAIL') !== '1') {
			self::markTestSkipped('Q3 Polls invitation requires Polls plus the existing Mail SMTP sink cell; delivery remains pending otherwise');
		}
		// This test does not change core SMTP or start a listener. Fail before any send unless fixture preparation is local.
		$config = Server::get(IConfig::class);
		self::assertSame('smtp', $config->getSystemValueString('mail_smtpmode', ''));
		self::assertSame('127.0.0.1', $config->getSystemValueString('mail_smtphost', ''));
		self::assertSame(2525, (int)$config->getSystemValue('mail_smtpport', 0));
		self::assertFalse($config->getSystemValueBool('mail_smtpauth', false));
		self::assertSame('', $config->getSystemValueString('mail_smtpsecure', ''));
		$this->withPolls(function ($client, $other, int $foreign, \Closure $native, \Closure $read): void {
			$foreignBefore = OAuthPollsFixture::run($other->getUID(), 'snapshot');
			$filesBefore = [$native()[1], $native()[2]];
			$other->setEMailAddress('q3-polls-recipient@example.com');
			$this->user->setEMailAddress('q3-polls-owner@example.com');
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('polls_create_poll', ['type' => 'textPoll', 'title' => 'Q3 OAuth invitation'], 'polls', 'create', $native);
			$id = (int)$made->json()['pollId'];
			$flow->confirm('polls_add_share', ['poll_id' => $id, 'type' => 'user', 'recipient' => ['user_id' => $other->getUID()]], 'polls', 'share', $native);
			$shares = array_values(array_filter($read()['shares'], static fn (array $row): bool => $row['user_id'] === $other->getUID()));
			self::assertCount(1, $shares);
			$shareId = (int)$shares[0]['id'];
			$beforeSessions = count($this->sinkSessions());
			$beforeInbox = $this->inbox($other->getUID());
			$beforeActorInbox = $this->inbox($this->uid);
			$snapshot = fn (): array => [$native(), count($this->sinkSessions()), $this->inbox($other->getUID()), $this->inbox($this->uid)];
			$flow->confirm('polls_invite_share', ['poll_id' => $id, 'share_id' => $shareId], 'polls', 'invite', $snapshot);
			$sent = $this->newSinkSessions($beforeSessions, 1);
			// Do not use an array assertion that would print the MIME with its private invitation URL on failure.
			self::assertTrue(count($sent) === 1, 'One confirmed invitation produces exactly one SMTP sink session');
			self::assertTrue($sent[0]['data']);
			self::assertTrue($sent[0]['answered']);
			self::assertSame(['q3-polls-recipient@example.com'], array_column($sent[0]['rcpt'], 'address'));
			self::assertGreaterThan(0, (int)$read()['shares'][$shareId]['invitation_sent']);
			$added = array_values(array_filter($this->inbox($other->getUID()), static fn (array $row): bool => !in_array($row['notification_id'], array_column($beforeInbox, 'notification_id'), true)));
			self::assertCount(1, $added);
			self::assertSame('polls', $added[0]['app']);
			self::assertSame((string)$id, (string)$added[0]['object_id']);
			self::assertSame($beforeActorInbox, $this->inbox($this->uid));
			self::assertSame($foreignBefore, OAuthPollsFixture::run($other->getUID(), 'snapshot'));
			self::assertSame($filesBefore, [$native()[1], $native()[2]]);
		});
	}

	/** @param string $uid Disposable inbox owner. @return list<array<string,mixed>> Only safe notification identity, never subject parameters or private links. */
	private function inbox(string $uid): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('notification_id', 'app', 'object_id', 'object_type')->from('notifications')
			->where($query->expr()->eq('user', $query->createNamedParameter($uid)))->orderBy('notification_id');
		$result = $query->executeQuery();
		try { return $result->fetchAllAssociative(); }
		finally { $result->closeCursor(); }
	}
}
