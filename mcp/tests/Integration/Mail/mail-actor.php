<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * One fixture user of the Mail integration test, in its own CLI request (see MailActor). Actions:
 * - accounts: the Mail accounts of the user, read natively through the Mail AccountService (fixture lookup);
 * - observe: the Mail tools listed for the user and the answers of mail_list_accounts and of mail_list_mailboxes for
 *   the own account, another user's account and an account that does not exist, through the real ToolRegistry;
 * - tools, calls, pages: the message tools actions of MailMessageActions;
 * - scope-ports: native admin enumeration and registered meeting/MailCard/attachment-save ports (SC-MA);
 * - reply-fixture: incoming synthetic messages used by the reply proof;
 * - reply-mutation: native move, cached Message-ID change or live UID generation change of a reply fixture;
 * - outbox-flush: GLOBAL OutboxService::flush(), exactly as the worker runs it, for this disposable cell only.
 *   It processes due outgoing messages of every account, not just the actor's account.
 */

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Mail\MailActor;
use OCA\Mcp\Tests\Integration\Mail\MailMessageActions;
use OCA\Mcp\Tests\Integration\Mail\MailScopeActions;
use OCA\Mcp\Tests\Integration\Mail\MailReplyFixture;
use OCA\Mcp\Modules\Mail\MailModule;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCP\App\IAppManager;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

require dirname(__DIR__) . '/bootstrap.php';
[, $uid, $action] = $argv;
if (!in_array($uid, [MailActor::ALICE, MailActor::BOB], true)) {
	throw new RuntimeException('Not a disposable Mail fixture actor');
}
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
$apps = Server::get(IAppManager::class);
if (!$apps->isEnabledForAnyone('mail')) {
	throw new RuntimeException('Mail must be provisioned; this scenario never skips inside a Mail cell');
}
$apps->loadApp('mail');
$in = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);

/**
 * Calls one tool through the registry, inside the policy operation of the user, as the endpoint does.
 *
 * @param ToolRegistry $registry registry with the Mail module
 * @param GrantPolicy $policy access policy
 * @param string $uid fixture user
 * @param string $tool tool name
 * @param array<string, mixed> $arguments tool arguments
 * @return array<string, mixed> the MCP result, or ['refused' => true] for a call the registry rejects
 */
function callTool(ToolRegistry $registry, GrantPolicy $policy, string $uid, string $tool, array $arguments): array {
	try {
		return $policy->within($uid, static fn (): array => $registry->call($tool, $arguments, $uid));
	} catch (InvalidArgumentException) {
		return ['refused' => true];
	}
}

switch ($action) {
	case 'tag-fixture':
		$manager = Server::get('OCA\\Mail\\Service\\MailManager');
		$tag = $manager->createTag('MCP tag fixture ' . bin2hex(random_bytes(4)), '#336699', $uid);
		$out = ['id' => (int)$tag->getId(), 'imapLabel' => $tag->getImapLabel()];
		break;
	case 'tag-link-fixture':
		if (preg_match('/^<reply-[a-f0-9]{16}@mcp-it\.example>$/D', $in['messageIdHeader']) !== 1) { throw new RuntimeException('Only synthetic Message-ID'); }
		$mapper = Server::get('OCA\\Mail\\Db\\TagMapper');
		$mapper->tagMessage($mapper->getTagForUser((int)$in['tagId'], $uid), $in['messageIdHeader'], $uid);
		$out = ['linked' => true];
		break;
	case 'tag-read':
		$manager = Server::get('OCA\\Mail\\Service\\MailManager');
		$message = $manager->getMessage($uid, (int)$in['messageId']);
		$out = ['tags' => Server::get(\OCA\Mcp\Modules\Mail\Integration\MailTagGateway::class)->read($uid, $message)];
		break;

	case 'accounts':
		$service = Server::get('OCA\\Mail\\Service\\AccountService');
		$out = ['accounts' => array_map(static fn (object $account): array => ['id' => (int)$account->getId(), 'email' => (string)$account->getEmail()],
			$service->findByUserId($uid))];
		break;
	case 'observe':
		$policy = Server::get(GrantPolicy::class);
		$registry = new ToolRegistry([Server::get(MailModule::class)], $policy, $apps, Server::get(IUserManager::class),
			Server::get(LoggerInterface::class), null, Server::get(\OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry::class));
		$out = [
			'tools' => $policy->within($uid, static fn (): array => array_column($registry->list($uid), 'name')),
			'accounts' => callTool($registry, $policy, $uid, 'mail_list_accounts', []),
			'own' => callTool($registry, $policy, $uid, 'mail_list_mailboxes', ['account_id' => $in['own']]),
			'foreign' => callTool($registry, $policy, $uid, 'mail_list_mailboxes', ['account_id' => $in['foreign']]),
			'missing' => callTool($registry, $policy, $uid, 'mail_list_mailboxes', ['account_id' => $in['missing']]),
		];
		break;
	case 'tools':
	case 'calls':
	case 'pages':
		$out = MailMessageActions::run($action, $uid, $apps, $in);
		break;

	case 'reopen-reply-draft':
		$controller = Server::get('OCA\Mail\Controller\MessagesController');
		$draft = $controller->show((int)$in['draftId']);
		$thread = $controller->getThread((int)$in['parentId']);
		$out = ['draft' => $draft->getData(), 'draftStatus' => $draft->getStatus(),
			'thread' => $thread->getData(), 'threadStatus' => $thread->getStatus()];
		break;
	case 'sync-drafts':
		$account = Server::get('OCA\\Mail\\Service\\AccountService')->find($uid, (int)$in['accountId']);
		$folder = Server::get('OCA\\Mail\\Db\\MailboxMapper')->find($account, $in['folder'] ?? 'Drafts');
		$client = Server::get('OCA\\Mail\\IMAP\\IMAPClientFactory')->getClient($account);
		try {
			Server::get('OCA\\Mail\\Service\\Sync\\ImapToDbSynchronizer')->sync($account, $client, $folder, Server::get(LoggerInterface::class), force: true);
		} finally {
			$client->logout();
		}
		$out = ['synchronized' => true];
		break;
	case 'reply-fixture':
		$out = MailReplyFixture::seed($uid, $in);
		break;
	case 'scope-ports':
		$out = MailScopeActions::run($uid, $in);
		break;
	case 'reply-mutation':
		$out = MailReplyFixture::mutate($uid, $in);
		break;
	case 'outbox-flush':
		Server::get('OCA\\Mail\\Service\\OutboxService')->flush();
		$out = ['flushed' => true];
		break;
	default:
		throw new RuntimeException('Unknown Mail actor action ' . $action);
}
echo json_encode($out, JSON_THROW_ON_ERROR);
