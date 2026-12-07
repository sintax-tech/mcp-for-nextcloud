<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
[$uid, $file, $token] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!str_starts_with($uid, 'mcp-it-sc-tk-')) { throw new RuntimeException('Not an owned Talk actor'); }
OCP\Server::get(OCP\IUserSession::class)->setUser(OCP\Server::get(OCP\IUserManager::class)->get($uid));
OCP\Server::get(OCP\ISession::class)->set('user_id', $uid);
OC_Util::setupFS($uid);
echo json_encode(OCA\Mcp\Tests\Integration\Talk\TalkSelectionProbe::read($uid, $file, $token), JSON_THROW_ON_ERROR);
