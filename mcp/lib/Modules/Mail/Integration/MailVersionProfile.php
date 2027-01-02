<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCP\App\IAppManager;
use ReflectionMethod;
use Throwable;

/** Installed Mail version and the native signatures needed by the Mail 6 IMAP adapters. */
final class MailVersionProfile {
	/** Native signatures in the pinned archive, excluding PHPDoc-only entity accessors. */
	public const SIGNATURES = [
		'OCA\Mail\IMAP\IMAPClientFactory' => [
			'getClient' => ['OCA\Mail\IMAP\HordeImapClient', 'OCA\Mail\Account account', 'bool useCache=true'],
		],
		'OCA\Mail\IMAP\MessageMapper' => [
			'find' => ['OCA\Mail\Model\IMAPMessage', 'Horde_Imap_Client_Base client', 'string mailbox', 'int id', 'string userId', 'bool loadBody=false'],
			'getFullText' => ['?string', 'Horde_Imap_Client_Socket client', 'string mailbox', 'int uid', 'string userId', 'bool decrypt=true'],
			'move' => ['array', 'Horde_Imap_Client_Base client', 'string sourceFolderId', 'array uids', 'string destFolderId'],
			'addFlag' => ['void', 'Horde_Imap_Client_Socket client', 'OCA\Mail\Db\Mailbox mailbox', 'array uids', 'string flag'],
			'removeFlag' => ['void', 'Horde_Imap_Client_Socket client', 'OCA\Mail\Db\Mailbox mailbox', 'array uids', 'string flag'],
		],
		'OCA\Mail\Db\MessageMapper' => [
			'update' => ['OCP\AppFramework\Db\Entity', 'OCP\AppFramework\Db\Entity entity'],
			'updateBulk' => ['array', 'OCA\Mail\Account account', 'bool permflagsEnabled', 'OCA\Mail\Db\Message ...messages'],
		],
		'OCA\Mail\Service\MailManager' => [
			'findMessages' => ['array', 'OCA\Mail\Account account', 'OCA\Mail\Db\Mailbox mailbox', 'OCA\Mail\Service\Search\SearchQuery searchQuery'],
		],
		'OCA\Mail\Db\Message' => [
			'setFlag' => ['', 'string flag', 'bool value=true'],
			'setTags' => ['void', 'array tags'],
		],
		'OCA\Mail\Service\Sync\SyncService' => [
			'syncMailbox' => ['OCA\Mail\IMAP\Sync\Response', 'OCA\Mail\Account account', 'OCA\Mail\Db\Mailbox mailbox', 'int criteria', 'bool partialOnly',
				'?int lastMessageTimestamp', '?array knownIds=null', 'string sortOrder="DESC"', '?string filter=null', 'bool threaded=false'],
		],
		'OCA\Mail\Events\MessageFlaggedEvent' => [
			'__construct' => ['', 'OCA\Mail\Account account', 'OCA\Mail\Db\Mailbox mailbox', 'OCA\Mail\Db\Message message', 'string flag', 'bool set'],
		],
		'OCA\Mail\Events\MessageDeletedEvent' => [
			'__construct' => ['', 'OCA\Mail\Account account', 'OCA\Mail\Db\Mailbox mailbox', 'int uid'],
		],
		'OCA\Mail\Service\DraftsService' => [
			'saveMessage' => ['OCA\Mail\Db\LocalMessage', 'OCA\Mail\Account account', 'OCA\Mail\Db\LocalMessage message', 'array to', 'array cc', 'array bcc', 'array attachments=[]'],
			'sendMessage' => ['void', 'OCA\Mail\Db\LocalMessage message', 'OCA\Mail\Account account'],
		],
		'OCA\Mail\Service\OutboxService' => [
			'saveMessage' => ['OCA\Mail\Db\LocalMessage', 'OCA\Mail\Account account', 'OCA\Mail\Db\LocalMessage message', 'array to', 'array cc', 'array bcc', 'array attachments=[]'],
			'sendMessage' => ['OCA\Mail\Db\LocalMessage', 'OCA\Mail\Db\LocalMessage message', 'OCA\Mail\Account account'],
			'getMessage' => ['OCA\Mail\Db\LocalMessage', 'int id', 'string userId'],
			'handleDraft' => ['void', 'OCA\Mail\Account account', 'int draftId'],
		],
		'OCA\Mail\Protocol\ProtocolFactory' => [
			'transmissionConnector' => ['OCA\Mail\Contracts\ITransmissionConnector', 'OCA\Mail\Account account'],
		],
	];

	private ?bool $matches = null;

	/** @param IAppManager $apps Native app versions. @param (Closure(): bool)|null $nativeCheck Signature check in tests. */
	public function __construct(private readonly IAppManager $apps, private readonly ?Closure $nativeCheck = null) {}

	/** @return bool Whether the version belongs to the supported Mail 6 line. */
	public static function isMail6(string $version): bool {
		return preg_match('/^6\.\d+\.\d+$/D', $version) === 1;
	}

	/** @return bool Whether the installation needs a profile distinct from the established 5.x path. */
	public function needsProfile(): bool {
		return (int)$this->apps->getAppVersion('mail') >= 6;
	}

	/** @return bool Whether the installed Mail 6 profile and its signatures are supported. */
	public function supported(): bool {
		return $this->matches ??= $this->check();
	}

	/** @param object $account Native account. @return bool Whether to use the Mail 6 IMAP path. */
	public function forImap(object $account): bool {
		if (!$this->needsProfile()) {
			return false;
		}
		if (!$this->supported()) {
			throw new MailUnavailableException();
		}
		if (!$account->getMailAccount()->isImap()) {
			throw new ToolFailure(MailMessages::jmapUnsupported());
		}
		return true;
	}

	/** @return bool Whether every required signature in the profile matches. */
	private function check(): bool {
		if (!self::isMail6($this->apps->getAppVersion('mail'))) {
			return false;
		}
		try {
			if ($this->nativeCheck !== null) {
				return ($this->nativeCheck)();
			}
			foreach (self::SIGNATURES as $class => $methods) {
				foreach ($methods as $name => $signature) {
					$method = new ReflectionMethod($class, $name);
					if (!$method->isPublic() || $method->isStatic() || $method->isAbstract() || self::signature($method) !== $signature) {
						return false;
					}
				}
			}
		} catch (Throwable) {
			return false;
		}
		return true;
	}

	/** @param ReflectionMethod $method Native method. @return list<string> Return type followed by complete parameters. */
	private static function signature(ReflectionMethod $method): array {
		$result = [(string)$method->getReturnType()];
		foreach ($method->getParameters() as $parameter) {
			$result[] = (string)$parameter->getType() . ' '
				. ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '') . $parameter->getName()
				. ($parameter->isDefaultValueAvailable() ? '=' . json_encode($parameter->getDefaultValue(), JSON_THROW_ON_ERROR) : '');
		}
		return $result;
	}
}
