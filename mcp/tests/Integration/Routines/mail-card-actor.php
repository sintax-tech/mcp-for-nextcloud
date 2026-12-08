<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Alice in her own CLI request (see MailCardActor). One action:
 * - card-fault: plans routines_create_mail_card, then adds a listener of this request to Deck's CardCreatedEvent that
 *   throws, and confirms. Deck stores the card before it dispatches the event, so the file is saved, the card exists
 *   and Deck's answer fails: the receipt must say so without retrying or removing anything.
 */

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Routines\RoutinesModule;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

require dirname(__DIR__) . '/bootstrap.php';
[, $action] = $argv;
$uid = Fixtures::ALICE;
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
Server::get(OCP\ISession::class)->set('user_id', $uid);
OC_Util::setupFS($uid);
$apps = Server::get(IAppManager::class);
foreach (['mail', 'deck'] as $app) {
	if (!$apps->isEnabledForAnyone($app)) {
		throw new RuntimeException("$app must be provisioned; this scenario never skips inside a Mail cell");
	}
	$apps->loadApp($app);
}
$in = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$policy = Server::get(GrantPolicy::class);
$registry = new ToolRegistry([Server::get(RoutinesModule::class)], $policy, $apps, Server::get(IUserManager::class),
	Server::get(LoggerInterface::class), null, Server::get(CapabilityRegistry::class));
$call = static fn (array $arguments): array => $policy->within($uid, static fn (): array => $registry->call('routines_create_mail_card', $arguments, $uid));

switch ($action) {
	case 'card-fault':
		$plan = $call($in['arguments']);
		if (($plan['isError'] ?? false) === true || !is_string($plan['structuredContent']['plan_state'] ?? null)) {
			throw new RuntimeException('The plan was refused: ' . json_encode($plan));
		}
		Server::get(IEventDispatcher::class)->addListener('OCA\\Deck\\Event\\CardCreatedEvent', static function (): void {
			throw new RuntimeException('Deck failed after storing the card (test listener)');
		});
		$out = ['result' => $call($in['arguments'] + ['confirm' => true, 'plan_state' => $plan['structuredContent']['plan_state']])];
		break;
	default:
		throw new RuntimeException('Unknown mail card actor action ' . $action);
}
echo json_encode($out, JSON_THROW_ON_ERROR);
