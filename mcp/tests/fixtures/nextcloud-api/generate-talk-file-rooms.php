<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk\TalkJoinFacts;
use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk\TalkRoomFacts;

/**
 * Fills tests/fixtures/nextcloud-api/talk-file-rooms.json: for each official Talk (spreed) release pinned there (URL and
 * SHA256, the same pins as the integration harness), what the file conversation tools rely on in the native chain:
 * the creating GET /file route, the read-only lookup, the Files\Util methods, the creation and its effects, the
 * listeners Application registers, the system messages, the Files listener, the join, the leave with its call reset,
 * and what the remaining listeners do. The readers are TalkRoomFacts and TalkJoinFacts (tests/Unit/Contract/NextcloudApi/
 * Talk); any missing method, shape, step or required registration stops the generator. TalkFileRoomsContractTest
 * checks the pins and every recorded fact. The archives are checked against their SHA256 first and only read as text,
 * never executed or unpacked to disk.
 *
 * Usage: php -d memory_limit=1G tests/fixtures/nextcloud-api/generate-talk-file-rooms.php <archive directory>
 *
 * <archive directory> holds spreed-<version>.tar.gz of every release of the file.
 */

[, $archives] = $argv + [null, null];
if (!is_dir((string)$archives)) {
	fwrite(STDERR, "usage: php generate-talk-file-rooms.php <archive directory>\n");
	exit(2);
}
foreach (['TalkSourceShapes', 'TalkRoomFacts', 'TalkJoinFacts'] as $reader) {
	require_once __DIR__ . '/../../Unit/Contract/NextcloudApi/Talk/' . $reader . '.php';
}
$file = __DIR__ . '/talk-file-rooms.json';
$releases = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

foreach ($releases as $version => $release) {
	$archive = $archives . '/spreed-' . $version . '.tar.gz';
	if (!is_file($archive) || hash_file('sha256', $archive) !== $release['sha256']) {
		throw new RuntimeException('Source SHA256 mismatch: ' . $archive);
	}
	$phar = new PharData($archive);
	if ((string)simplexml_load_string((string)$phar['spreed/appinfo/info.xml']->getContent())->version !== $version) {
		throw new RuntimeException('Source app version mismatch in ' . $archive);
	}
	/**
	 * One source file of the Talk app in the archive.
	 *
	 * @param string $path path under spreed/lib
	 * @param bool $optional whether a missing file reads as '' instead of stopping the generator
	 * @return string the file content
	 * @throws RuntimeException when a required file is missing
	 */
	$read = static function (string $path, bool $optional = false) use ($phar, $archive): string {
		if (!isset($phar['spreed/lib/' . $path])) {
			return $optional ? '' : throw new RuntimeException("$path missing in $archive");
		}
		return (string)$phar['spreed/lib/' . $path]->getContent();
	};
	$config = $read('Config.php');
	$manager = $read('Manager.php');
	$rooms = $read('Service/RoomService.php');
	$participants = $read('Service/ParticipantService.php');
	$activity = $read('Activity/Listener.php');

	$releases[$version] = [
		'url' => $release['url'],
		'sha256' => $release['sha256'],
		...TalkRoomFacts::route($read('Controller/FilesIntegrationController.php'), $config, $read('ConfigLexicon.php', true)),
		...TalkRoomFacts::creation($rooms, $manager, $config),
		'lookup' => TalkRoomFacts::lookup($manager),
		'util' => TalkRoomFacts::util($read('Files/Util.php')),
		'constants' => TalkRoomFacts::constants($read('Room.php'), $read('Participant.php')),
		'listeners' => TalkJoinFacts::listeners($read('AppInfo/Application.php')),
		'systemMessages' => TalkJoinFacts::systemMessages($read('Chat/SystemMessage/Listener.php')),
		'filesListener' => TalkJoinFacts::filesListener($read('Files/Listener.php')),
		'join' => TalkJoinFacts::join($participants, $read('Service/SessionService.php'), $read('Notification/Listener.php'), $activity),
		'leave' => TalkJoinFacts::leave($participants, $rooms, $activity),
		'listenerEffects' => TalkJoinFacts::listenerEffects([
			'signaling' => $read('Signaling/Listener.php'),
			'references' => $read('Collaboration/Reference/ReferenceInvalidationListener.php'),
			'resources' => $read('Collaboration/Resources/Listener.php'),
			'publicShare' => $read('PublicShareAuth/Listener.php'),
			'recording' => $read('Recording/Listener.php'),
			'federation' => $read('Federation/Proxy/TalkV1/Notifier/RoomModifiedListener.php'),
			'classified' => $read('Listener/ClassifiedRoomAutoDeleteListener.php', true),
		]),
	];
}
file_put_contents($file, json_encode($releases, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'Read the file conversation chain of Talk ' . implode(', ', array_keys($releases)) . "\n";
