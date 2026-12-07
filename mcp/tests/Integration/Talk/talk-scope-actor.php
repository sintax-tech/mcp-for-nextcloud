<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
[$uid, $tokens] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!is_string($uid) || preg_match('/^mcp-it-sc-tk-[oap]-[a-f0-9]{10}$/D', $uid) !== 1) { throw new RuntimeException('Not an owned Talk actor'); }
// One native session and filesystem view per process, like the administrative HTTP request being modelled.
// The parent may have resolved this user's empty mount set before a later native share was created.
OCP\Server::get(OCP\IUserSession::class)->setUser(OCP\Server::get(OCP\IUserManager::class)->get($uid));
OCP\Server::get(OCP\ISession::class)->set('user_id', $uid);
OC_Util::setupFS($uid);
try {
	OCP\Server::get(OCA\Mcp\Access\Policy\PolicyWriter::class)->setResourceScope(
		OCP\Server::get(OCA\Mcp\Db\PolicyStateMapper::class)->state()['revision'], 'admin', $uid, 'talk', $tokens);
	echo json_encode(['saved' => true], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	echo json_encode(['saved' => false, 'error' => $error::class, 'code' => $error->getCode()], JSON_THROW_ON_ERROR);
	exit(1);
}
