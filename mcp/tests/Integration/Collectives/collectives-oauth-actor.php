<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Integration\Collectives\NativeTeamsProbe;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCP\Server;

require dirname(__DIR__) . '/bootstrap.php';

/** Native Collectives/Teams scene; never calls an MCP gateway, registry or token service. */
final class OAuthCollectivesNativeActor {
	/** @param string $uid Fresh owner. @param string $action Native fixture action. @param array<string,mixed> $in IDs or deliberate setup edit. @return array<string,mixed> Read-only page metadata and synthetic content, no credential fields. */
	public static function run(string $uid, string $action, array $in): array {
		if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) { throw new RuntimeException('Not a disposable Collectives owner'); }
		$user = Server::get(\OCP\IUserManager::class)->get($uid) ?? throw new RuntimeException('Missing Collectives fixture user');
		Server::get(\OCP\IUserSession::class)->setUser($user);
		Server::get(\OCP\ISession::class)->set('user_id', $uid);
		foreach (['circles', 'collectives'] as $app) { Server::get(\OCP\App\IAppManager::class)->loadApp($app); }
		OC_Util::setupFS($uid);
		$collectives = Server::get('OCA\\Collectives\\Service\\CollectiveService');
		$pages = Server::get('OCA\\Collectives\\Service\\PageService');
		try {
			if ($action === 'seed') {
				$made = $collectives->createCollective($uid, 'en', 'Q3 ' . $uid . ' private');
				return ['id' => (int)$made[0]->getId()];
			}
			if ($action === 'cleanup') { return self::cleanup($uid, $collectives); }
			if ($action === 'snapshot') {
				$found = NativeTeamsProbe::collectives($uid);
				ksort($found);
				$trees = $members = [];
				foreach ($found as $id) {
					$trees[$id] = NativeFileTree::readFolder($pages->getFolder($id, 0, $uid));
					$members[$id] = NativeTeamsProbe::members($uid, NativeTeamsProbe::team($id, $uid));
				}
				return ['collectives' => $found, 'teams' => NativeTeamsProbe::teams($uid), 'trees' => $trees, 'members' => $members, 'files' => NativeFileTree::read($uid)];
			}
			$cid = (int)$in['collective_id'];
			if ($action === 'seed-page') {
				// Collectives 4.7.1 resolves 0 only inside createBase; create then orders children under the original id.
				return ['id' => (int)$pages->create($cid, (int)$in['parent_id'], (string)$in['title'], null, $uid)->getId()];
			}
			$id = (int)$in['page_id'];
			if ($action === 'change-page') { $pages->getPageFile($cid, $id, $uid)->putContent((string)$in['content']); }
			elseif ($action !== 'page') { throw new RuntimeException('Unknown native Collectives action'); }
			$page = $pages->find($cid, $id, $uid)->jsonSerialize();
			$file = $pages->getPageFile($cid, $id, $uid);
			return ['page' => array_intersect_key($page, array_flip(['id', 'title', 'parentId', 'lastUserId', 'subpageOrder', 'fileName', 'filePath'])),
				'content' => $file->getContent(), 'etag' => trim($file->getEtag(), '"')];
		} finally { Server::get('OCA\\Circles\\CirclesManager')->stopSession(); }
	}

	/** @param string $uid Owner retained until cleanup. @param object $service Native CollectiveService. @return array{cleaned:bool} Purge only the fixture-name namespace, including lost-receipt creations and Teams orphans. */
	private static function cleanup(string $uid, object $service): array {
		$prefix = 'Q3 ' . $uid . ' ';
		$failure = null;
		foreach ($service->getCollectives($uid) as $collective) {
			if (!str_starts_with($collective->getName(), $prefix)) { continue; }
			try { $service->trashCollective((int)$collective->getId(), $uid); }
			catch (Throwable $error) { $failure ??= $error; self::record($error); }
		}
		foreach ($service->getCollectivesTrash($uid) as $collective) {
			if (!str_starts_with($collective->getName(), $prefix)) { continue; }
			try { $service->deleteCollective((int)$collective->getId(), $uid, true); }
			catch (Throwable $error) { $failure ??= $error; self::record($error); }
		}
		$teams = Server::get('OCA\\Circles\\CirclesManager');
		$teams->startSession($teams->getLocalFederatedUser($uid));
		try {
			foreach ($teams->getCircles(null, true) as $team) {
				if (!str_starts_with($team->getName(), $prefix)) { continue; }
				try { $teams->destroyCircle($team->getSingleId()); }
				catch (Throwable $error) { $failure ??= $error; self::record($error); }
			}
			foreach ($teams->getCircles(null, true) as $team) {
				if (str_starts_with($team->getName(), $prefix)) { throw new RuntimeException('Owned fixture team survived cleanup'); }
			}
		} finally { $teams->stopSession(); }
		foreach ([...$service->getCollectives($uid), ...$service->getCollectivesTrash($uid)] as $collective) {
			if (str_starts_with($collective->getName(), $prefix)) { throw new RuntimeException('Owned collective survived cleanup'); }
		}
		if ($failure !== null) { throw new RuntimeException('Collectives fixture cleanup failed; see class/code observations'); }
		return ['cleaned' => true];
	}

	/** @param Throwable $error Cleanup error. @return void Never log native messages or page contents. */
	private static function record(Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Collectives cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}

try {
	$in = json_decode((string)stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
	echo json_encode(OAuthCollectivesNativeActor::run($argv[1], $argv[2], $in), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	fwrite(STDERR, 'class=' . $error::class . ' code=' . (int)$error->getCode());
	exit(1);
}
