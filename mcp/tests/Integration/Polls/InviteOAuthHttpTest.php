<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

use OCA\Mcp\Tests\Integration\Mail\MailSinkSessions;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Native invitation markers are not delivery proof: this OAuth scene also requires the existing disposable SMTP sink. */
#[Group('polls')]
final class InviteOAuthHttpTest extends OAuthPollsTestCase {
	use MailSinkSessions;
	/** @var LocalSmtpFixture|null Only present in an opted-in Polls cell; no new sink is started. */
	private ?LocalSmtpFixture $smtp = null;

	/** @return void Route only this disposable instance's core SMTP to the existing sink before the test. */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_POLLS') !== '1') { return; }
		$this->smtp = LocalSmtpFixture::open($this->uid);
	}

	/** @return void Restore and verify SMTP before deleting the actor required by the independent readback. */
	protected function tearDown(): void {
		try { $this->smtp?->restore(); }
		finally { parent::tearDown(); }
	}

	/** @return void Preview/revocation notify/send nothing; one confirmed individual invite reaches one local recipient and the native inbox. */
	public function testOAuthInvitationReachesTheLocalSinkExactlyOnce(): void {
		$this->withPolls(function ($client, $other, int $foreign, \Closure $native, \Closure $read): void {
			$foreignBefore = OAuthPollsFixture::run($other->getUID(), 'snapshot');
			$filesBefore = [$native()[1], $native()[2]];
			$other->setEMailAddress('q3-polls-recipient@example.com');
			$this->user->setEMailAddress('q3-polls-owner@example.com');
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('polls_create_poll', ['type' => 'textPoll', 'title' => 'Q3 OAuth invitation'], 'polls', 'create', $native);
			$id = (int)$made->json()['pollId'];
			if (!$this->mutationsAvailable()) {
				$snapshot = fn (): array => [$native(), count($this->sinkSessions()), $this->inbox($other->getUID()), $this->inbox($this->uid)];
				$this->assertUnavailableMutations($client, [
					['polls_add_share', 'share', ['poll_id' => $id, 'type' => 'user', 'recipient' => ['user_id' => $other->getUID()]]],
					['polls_invite_share', 'invite', ['poll_id' => $id, 'share_id' => 1]],
				], $snapshot);
				self::assertSame($foreignBefore, OAuthPollsFixture::run($other->getUID(), 'snapshot'));
				self::assertSame($filesBefore, [$native()[1], $native()[2]]);
				return;
			}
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
			self::assertSame(250, $sent[0]['rcpt'][0]['reply']);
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
