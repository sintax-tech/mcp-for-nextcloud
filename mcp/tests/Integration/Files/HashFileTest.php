<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;

/** FH-63 (#63): files_hash over the MCP HTTP boundary, on a file of a team folder, with no effect on the file. */
final class HashFileTest extends ExclusionTestCase {
	/** Both digests of a team-folder file are computed from its content, and the file keeps its etag, mtime and bytes. */
	public function testHashesATeamFolderFileWithoutChangingIt(): void {
		$content = "FH-63 \u{00E7}\r\n" . str_repeat('team folder bytes ', 4096);
		$file = $this->makeFile('groupfolder', 'hash.bin', $content);
		$etag = $file->getEtag();
		$mtime = $file->getMTime();
		$versions = $this->versionCount($file);
		$activity = $this->lastActivityId();
		$client = $this->mcp();
		$reply = $client->tool('files_hash', ['path' => $this->path('groupfolder', 'hash.bin')]);
		self::assertTrue($reply->ok(), $reply->describe());
		$data = $reply->structured();
		self::assertSame(['md5' => ['value' => md5($content), 'source' => 'computed'], 'sha256' => ['value' => hash('sha256', $content), 'source' => 'computed']], $data['hashes']);
		self::assertSame(strlen($content), $data['size']);
		self::assertStringContainsString(hash('sha256', $content), $reply->text());
		$one = $client->tool('files_hash', ['path' => $this->path('groupfolder', 'hash.bin'), 'algorithms' => ['md5']]);
		self::assertTrue($one->ok(), $one->describe());
		self::assertSame(['md5'], array_keys($one->structured()['hashes']));
		$after = $this->node(self::ALICE, $this->path('groupfolder', 'hash.bin'));
		self::assertSame($etag, $after->getEtag());
		self::assertSame($mtime, $after->getMTime());
		self::assertSame($content, $file->getContent());
		self::assertInstanceOf(File::class, $after);
		self::assertSame($versions, $this->versionCount($after), 'no new version');
		self::assertSame($activity, $this->lastActivityId(), 'no activity event');
	}

	/**
	 * @param File $file the file
	 * @return int how many versions Nextcloud lists for it, read after one listing synced the native metadata
	 */
	private function versionCount(File $file): int {
		$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
		$user = Server::get(IUserManager::class)->get(self::ALICE);
		self::assertNotNull($user);
		$manager->getVersionsForFile($user, $file);
		return count($manager->getVersionsForFile($user, $file));
	}

	/** @return int the newest activity id of the whole instance, 0 when there is none */
	private function lastActivityId(): int {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		return (int)$query->select('activity_id')->from('activity')->orderBy('activity_id', 'DESC')->setMaxResults(1)->executeQuery()->fetchOne();
	}

	/** An excluded file answers exactly like a missing one, and a folder is refused. */
	public function testExcludedFileIsMissingAndFolderIsRefused(): void {
		$client = $this->mcp();
		$file = $this->makeFile('groupfolder', 'hidden.bin', 'secret');
		$this->tag($file);
		$this->exclude();
		$missing = $client->tool('files_hash', ['path' => $this->path('groupfolder', 'missing-' . $this->run . '.bin')]);
		$this->assertRefusedAsMissing($client, $client->tool('files_hash', ['path' => $this->path('groupfolder', 'hidden.bin')]), 'an excluded file', $missing);
		$this->makeFolder('groupfolder', 'folder');
		$folder = $client->tool('files_hash', ['path' => $this->path('groupfolder', 'folder')]);
		self::assertTrue($folder->isError(), $folder->describe());
		self::assertStringStartsWith('The specified path is not a file.', $folder->text());
	}
}
