<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use Closure;
use OCA\Mcp\Access\Grants\MailToolsAvailability;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Modules\Mail\Editing\MailFlagBatchRequest;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;

/**
 * The capability mail.flags_batch: the installed Mail app has every class and call that marking a list of messages on one
 * client needs. Only names, parameters and types are looked up; nothing is built and no server is contacted.
 *
 * The installed code is compared, never the version number: each method must take the arguments it is called with, in order,
 * and the constructor of the flag event must be exactly one of the two on record ({@see MailFlagEvent::SHAPES}, from the
 * pinned releases of mail-flag-event.json). So a new Mail release with the same code keeps the tool, and one with another
 * constructor closes it, whatever its number.
 */
final class MailFlagBatchSupport implements CapabilityProbe, MailToolsAvailability {
	/** Capability key of the tool. */
	public const KEY = 'mail.flags_batch';
	/** Classes built by name while the list runs. */
	private const CLASSES = ['Horde_Imap_Client', 'Horde_Imap_Client_Ids', 'Horde_Imap_Client_Search_Query'];
	/** Calls of the Mail app and its Horde client: class, method, and the leading parameters it is called with, in order; the event's constructor is compared whole. */
	private const CALLS = [
		['OCA\\Mail\\Service\\MailManager', 'getMessage', ['uid', 'id']],
		['OCA\\Mail\\Service\\MailManager', 'getMailbox', ['uid', 'id']],
		['OCA\\Mail\\IMAP\\IMAPClientFactory', 'getClient', ['account', 'useCache']],
		['OCA\\Mail\\IMAP\\MessageMapper', 'addFlag', ['client', 'mailbox', 'uids', 'flag']],
		['OCA\\Mail\\IMAP\\MessageMapper', 'removeFlag', ['client', 'mailbox', 'uids', 'flag']],
		['OCA\\Mail\\Events\\MessageFlaggedEvent', '__construct', []],
		['Horde_Imap_Client_Socket', 'openMailbox', ['mailbox', 'mode']],
		['Horde_Imap_Client_Socket', 'currentMailbox', []],
		['Horde_Imap_Client_Socket', 'fetch', ['mailbox', 'query', 'options']],
		['Horde_Imap_Client_Socket', 'search', ['mailbox', 'query']],
		['Horde_Imap_Client_Search_Query', 'ids', ['ids']],
		['Horde_Imap_Client_Fetch_Query', 'envelope', []],
		['Horde_Imap_Client_Fetch_Query', 'flags', []],
		['Horde_Imap_Client_Fetch_Results', 'offsetGet', ['offset']],
		['Horde_Imap_Client_Data_Fetch', 'exists', ['type']],
	];

	/**
	 * @param IAppManager $apps whether Mail is enabled
	 * @param Closure(string, string|null, list<string>): bool|null $native test seam: whether a class, or a method with those parameters, is there
	 */
	public function __construct(private IAppManager $apps, private ?Closure $native = null) {
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return [self::KEY];
	}

	/** {@inheritDoc} */
	public function supports(string $key): bool {
		if ($key !== self::KEY || !AppEnablement::forAnyone($this->apps, MailServices::APP_ID)) {
			return false;
		}
		$native = $this->native ?? self::has(...);
		foreach (self::CLASSES as $class) {
			if (!$native($class, null, [])) {
				return false;
			}
		}
		foreach (self::CALLS as [$class, $method, $parameters]) {
			if (!$native($class, $method, $parameters)) {
				return false;
			}
		}
		return true;
	}

	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		try {
			if (!AppEnablement::forAnyone($this->apps, MailServices::APP_ID) || $this->supports(self::KEY)) {
				return null;
			}
		} catch (\Throwable) {
			// The probe closes the tool on any failure, so the inspector gives the same reason.
		}
		return ['code' => 'mail_flags_batch_api', 'operations' => [], 'tools' => [MailFlagBatchRequest::TOOL]];
	}

	/**
	 * @param string $class native class
	 * @param string|null $method native method, null to look only for the class
	 * @param list<string> $parameters names of the arguments it is called with, in order
	 * @return bool whether it is there, public and callable with exactly those arguments
	 */
	private static function has(string $class, ?string $method, array $parameters): bool {
		if ($method === '__construct') {
			return MailFlagEvent::fits($class);
		}
		if ($method === null || !class_exists($class) || !method_exists($class, $method)) {
			return $method === null && class_exists($class);
		}
		$reflection = new \ReflectionMethod($class, $method);
		$names = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $reflection->getParameters());
		return $reflection->isPublic() && !$reflection->isStatic() && array_slice($names, 0, count($parameters)) === $parameters
			&& $reflection->getNumberOfRequiredParameters() <= count($parameters);
	}
}
