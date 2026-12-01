<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Polls\Service\PollService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Server;

require __DIR__ . '/PollsContentHttpEnvironment.php';
PollsContentHttpEnvironment::prepare();
require dirname(__DIR__) . '/bootstrap.php';

/** Native setup/cleanup and read-only row observer; no production MCP factory, guard or tool is called. */
final class OAuthPollsNativeActor {
	/** @param string $uid Disposable owner. @param string $action Explicit native action. @return array<string,mixed> No token, credential URL or serialized share object is returned. */
	public static function run(string $uid, string $action): array {
		if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) { throw new \RuntimeException('Not a disposable OAuth Polls owner'); }
		Server::get(\OCP\IUserSession::class)->setUser(Server::get(\OCP\IUserManager::class)->get($uid));
		Server::get(\OCP\ISession::class)->set('user_id', $uid);
		if ($action === 'smtp-proof') { return \OCA\Mcp\Tests\Integration\Polls\LocalSmtpFixture::proof(); }
		Server::get(\OCP\App\IAppManager::class)->loadApp('polls');
		if ($action === 'seed') {
			$service = Server::get(PollService::class);
			$poll = $service->add(\OCA\Polls\Db\Poll::TYPE_TEXT, 'Q3 private native control');
			$service->update($poll->getId(), ['access' => 'private']);
			return ['id' => $poll->getId()];
		}
		$polls = self::rows('polls_polls', 'owner', [$uid], IQueryBuilder::PARAM_STR_ARRAY);
		if ($action === 'cleanup') {
			foreach ($polls as $poll) { Server::get(PollService::class)->delete((int)$poll['id']); }
			return ['cleaned' => self::rows('polls_polls', 'owner', [$uid], IQueryBuilder::PARAM_STR_ARRAY) === []];
		}
		if ($action !== 'snapshot') { throw new \RuntimeException('Unknown native OAuth Polls action'); }
		$ids = array_column($polls, 'id');
		$shares = self::rows('polls_share', 'poll_id', $ids, IQueryBuilder::PARAM_INT_ARRAY,
			['id', 'poll_id', 'type', 'user_id', 'locked', 'deleted', 'invitation_sent', 'label']);
		foreach ($shares as &$share) {
			// Public userId is itself a credential; never allow it out even if a native default introduces a link.
			if (!in_array($share['type'], ['user', 'admin', 'group'], true)) { $share['user_id'] = ''; }
		}
		unset($share);
		return ['polls' => array_column($polls, null, 'id'), 'options' => array_column(self::rows('polls_options', 'poll_id', $ids), null, 'id'),
			'shares' => array_column($shares, null, 'id')];
	}

	/** @param string $table Native table. @param string $column Owner/parent column. @param list<int|string> $values Owned identifiers. @param int $type Array type. @param list<string> $columns Safe projection. @return list<array<string,mixed>> Native SQL is observation only. */
	private static function rows(string $table, string $column, array $values, int $type = IQueryBuilder::PARAM_INT_ARRAY, array $columns = ['*']): array {
		if ($values === []) { return []; }
		$query = Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
		$query->select(...$columns)->from($table)->where($query->expr()->in($column, $query->createNamedParameter($values, $type)))->orderBy('id');
		$result = $query->executeQuery();
		try { return $result->fetchAllAssociative(); }
		finally { $result->closeCursor(); }
	}
}

try {
	echo json_encode(OAuthPollsNativeActor::run($argv[1], $argv[2]), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	fwrite(STDERR, 'class=' . $error::class . ' code=' . (int)$error->getCode());
	exit(1);
}
