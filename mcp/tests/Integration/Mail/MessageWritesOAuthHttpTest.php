<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\IRootFolder;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** HTTP OAuth flags/move/binary save use private copies of existing Mail fixtures and independent IMAP/Files oracles. */
#[Group('mail')]
final class MessageWritesOAuthHttpTest extends OAuthAccountTestCase {
	use MailCellRows;
	use MailSinkSessions;

	/** @return iterable<string,array{string,string}> Published write and its individual grant. */
	public static function writes(): iterable {
		yield 'flags on then off' => ['mail_set_flags', 'flags'];
		yield 'move one message' => ['mail_move_message', 'move'];
		yield 'save original CSV bytes' => ['mail_save_attachment', 'save'];
	}

	/** @param string $tool Published write. @param string $grant Its individual grant. @return void Native readbacks prove the selected effect, not its receipt alone. */
	#[DataProvider('writes')]
	public function testOAuthMessageWriteChangesOnlyItsIntendedNativeResource(string $tool, string $grant): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Requires the existing opt-in disposable Mail cell; no Mail OAuth proof outside it');
		}
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$mail = new OAuthMailFixture($this->uid);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$account = $mail->seed(messages: true);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'mail', 'read', true);
			$policy->setGrant($this->uid, 'mail', 'messages', true);
			$probe = $mail->imap();
			$folder = $tool === 'mail_save_attachment' ? 'Attachments' : 'Reading';
			$subject = $tool === 'mail_save_attachment' ? 'Attachment csv' : 'Thread start';
			$message = $this->subjects($this->mailbox($account, $folder))[$subject];
			$nativeUid = (int)$this->select('mail_messages', 'id', $message, 'id')[0]['uid'];
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$path = 'q3-saved.csv';
			$before = $probe->state();
			$cache = $this->cacheHash($account);
			$smtp = count($this->sinkSessions());
			$snapshot = fn (): array => ['imap' => $probe->state(), 'cache' => $this->cacheHash($account),
				'file' => $root->nodeExists($path) ? hash('sha256', $root->get($path)->getContent()) : null,
				'smtpSessions' => count($this->sinkSessions())];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			if ($tool === 'mail_set_flags') {
				foreach ([true, false] as $enabled) {
					$flow->confirm($tool, ['message_id' => $message, 'seen' => $enabled, 'flagged' => $enabled], 'mail', $grant, $snapshot);
					self::assertSame($enabled ? ['\\Flagged', '\\Seen'] : [], $probe->state()['Reading']['flags'][$nativeUid]);
				}
				$after = $probe->state();
				unset($before['Reading'], $after['Reading']);
				self::assertSame($before, $after, 'Flags change only the chosen native message, not its other Message-ID copies');
			} elseif ($tool === 'mail_move_message') {
				$original = $probe->raw('Reading', $nativeUid);
				$flow->confirm($tool, ['message_id' => $message, 'mailbox_id' => $this->mailbox($account, 'Archive')], 'mail', $grant, $snapshot);
				$after = $probe->state();
				self::assertSame($before['Reading']['exists'] - 1, $after['Reading']['exists']);
				self::assertSame($before['Archive']['exists'] + 1, $after['Archive']['exists']);
				$new = array_values(array_diff(array_keys($after['Archive']['flags']), array_keys($before['Archive']['flags'])));
				self::assertCount(1, $new);
				self::assertSame($original, $probe->raw('Archive', $new[0]), 'The native move preserves the entire message bytes');
				unset($before['Reading'], $after['Reading'], $before['Archive'], $after['Archive']);
				self::assertSame($before, $after, 'No other native mailbox changed');
			} else {
				$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => '/' . $path];
				$saved = $flow->confirm($tool, $args, 'mail', $grant, $snapshot);
				$expected = base64_decode('bm9tZTtjaWRhZGUNCkpv4287U+NvIFBhdWxvDQo=', true);
				$file = $root->get($path);
				self::assertSame($expected, $file->getContent(), 'Original Latin-1 and CRLF bytes from the native fixture');
				self::assertSame((int)$file->getId(), $saved->json()['fileId']);
				self::assertSame($cache, $this->cacheHash($account));
				self::assertSame($before, $probe->state(), 'Saving an attachment never marks the source as read or answered');
				$policy->setGrant($this->uid, 'mail', $grant, true);
				$occupied = $client->tool($tool, $args + ['confirm' => true]);
				OAuthRefusal::tool($occupied);
				self::assertSame($expected, $root->get($path)->getContent(), 'The repeated call cannot overwrite an occupied file');
			}
			self::assertSame($smtp, count($this->sinkSessions()), 'None of these operations sends a message');
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			try {
				$mail->close();
			} catch (\Throwable $cleanup) {
				if ($failure === null) {
					$failure = $cleanup;
					throw $cleanup;
				}
				@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Mail fixture cleanup] class=%s code=%s\n", $cleanup::class, (string)$cleanup->getCode()), FILE_APPEND);
			} finally {
				$session->close($failure);
			}
		}
	}
}
