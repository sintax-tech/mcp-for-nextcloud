<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Files\Backups\AfterCopyFailure;
use OCA\Mcp\Modules\Files\Backups\KeptCopy;
use OCA\Mcp\Modules\Files\Editing\ReplacementRoom;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\Modules\Files\Writing\UnchangedWrite;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCA\Mcp\Platform\FileAccess\LockAwareWrite;
use OCA\Mcp\Platform\FileAccess\LockWriteFailure;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Brings a stored version back over the file's current name, after the same backup an edit takes.
 *
 * The version supplies bytes, not a new authorized name. The policy is read against `$file->getName()`
 * before the backup and again immediately before the write. Listing and reading versions
 * stay on {@see VersionTools}; this class has its own copies of the files_versions lookup so those reads
 * do not gain a write dependency.
 */
final class VersionRestore {
	/** Nextcloud app that owns the versions. */
	private const APP = 'files_versions';

	/** Bytes of a version held in memory while it is copied; more spills to a temporary file. */
	private const COPY_MEMORY = 8388608;

	/** Class resolved lazily; a string so this file autoloads with files_versions absent. */
	private const MANAGER = 'OCA\Files_Versions\Versions\IVersionManager';

	/**
	 * @param IAppManager $appManager Tells whether files_versions is enabled for the user.
	 * @param IUserManager $userManager Resolves the account the versions belong to.
	 * @param ContentTypeGate $types Current-name policy. A fresh snapshot at each boundary.
	 * @param NodeAccessInfo $access Access description returned after a successful restore.
	 * @param ContainerInterface $container Resolves the files_versions manager without a hard constructor dependency.
	 * @param UnchangedWrite $writes Write refused when the file or its copy changed after it was read.
	 * @param LockAwareWrite|null $locks The files_lock check around the write.
	 * @param FilesAccessGuard|null $visibilityGuard Scope and exclusion tags around the write and the re-read.
	 */
	public function __construct(
		private IAppManager $appManager,
		private IUserManager $userManager,
		private \OCA\Mcp\Modules\Files\Writing\ContentTypeGate $types,
		private NodeAccessInfo $access,
		private ContainerInterface $container,
		private UnchangedWrite $writes,
		private ?LockAwareWrite $locks = null,
		private ?FilesAccessGuard $visibilityGuard = null,
	) {
	}

	/**
	 * Restores one version after a verified backup of the current bytes.
	 *
	 * The version is read through files_versions and written through the file, like any edit: files_lock refuses the
	 * write when the file is locked, and the write goes through the normal versioning of the file, as the versions
	 * backend decides it. The core rollback is not used. It copies the bytes straight into the storage and emits its
	 * write signal only afterwards (Storage::rollback(), files_versions 34 and 35), so nothing could compare the file
	 * under its lock and a change made during the backup would be overwritten. It also repeats a write refused by a Text
	 * or Office lock inside that app's lock scope, over the document still open in the editor
	 * (VersionManager::handleAppLocks()). The file therefore shows the restore time as its modification time and the
	 * change as an edit, where the core rollback would show the version's time and a restore.
	 *
	 * The shared-write guard runs in the handler before this call, so the confirmation payload is a
	 * non-error result produced there and never reaches this class.
	 *
	 * @param Folder $root The user's folder.
	 * @param File $file File to restore. Its current basename is what the policy authorizes.
	 * @param string $path Normalized user-relative path of `$file`.
	 * @param string $revision Version identifier as returned by list().
	 * @param string $viewerUid Authenticated user.
	 * @param \OCA\Mcp\Modules\Files\Backups\FileBackup $backup Backup service of the caller. This class does not ask it to read the policy.
	 * @return array{path:string, size:int, fileId:?int, etag:string, access:array<string, mixed>, backup:string, version:string, outcome?:string, verified?:bool, message?:string}
	 *         What the file holds now; `outcome` is `uncertain` when that is not the version that was written.
	 * @throws ToolFailure When versioning is off, the version does not exist or cannot be read, the backup fails, a
	 *         lock refuses the write ({@see LockWriteFailure}), the file changed meanwhile, or the type policy refuses the name.
	 *         Every failure after the backup says where the original is kept, unless the file is no longer visible
	 *         ({@see AfterCopyFailure}).
	 */
	public function restore(Folder $root, File $file, string $path, string $revision, string $viewerUid, \OCA\Mcp\Modules\Files\Backups\FileBackup $backup): array {
		$user = $this->requireVersioning($viewerUid);
		$version = $this->find($user, $file, $revision);
		$manager = $this->manager();
		// Before the copy: a refused current name must not create a backup. The version name is not an exemption.
		$this->types->assertCurrentName($file);
		$this->assertReplaceable($file);
		// The copy takes room too: without enough for both, none is made.
		ReplacementRoom::assert($file, null, (int)$version->getSize(), $backup->copies($viewerUid) ? ReplacementRoom::copySize($root, $file) : 0);
		$expected = NodeAccess::run(static fn (): ExpectedFile => ExpectedFile::current($file));
		// The backup refuses a locked file before copying it; the copy is compared under the lock of the write.
		$copy = $backup->prepare($root, $file, $path, $viewerUid, null, compare: false);
		$written = false;
		try {
			$this->visibilityGuard?->assertVisible($file);
			$backup->assertWritablePath($path);
			$restored = $this->writeVersion($manager, $version, $root, $file, $path, $viewerUid, $expected, $copy);
			$written = true;
			$node = NodeAccess::requireFile(NodeAccess::get($root, $path, $this->visibilityGuard));
			$this->visibilityGuard?->assertVisible($node);
			// A write cut short, by the free space for one, may end without an error: only the same bytes are a success.
			$holds = self::holds($node, $restored);
			// Built inside the block: metadata that cannot be read after the write still names the copy.
			return [
				'path' => $path,
				'size' => (int)$node->getSize(),
				'fileId' => $holds && $node->getId() === $expected->fileId ? $expected->fileId : null,
				'etag' => (string)$node->getEtag(),
				'access' => $this->access->describe($node, $viewerUid),
				'backup' => $copy,
				'version' => $revision,
			] + ($holds ? [] : ['outcome' => 'uncertain', 'verified' => false, 'message' => EditingMessages::writeUnconfirmed($copy, (new KeptCopy($root, $copy, $expected))->holds())]);
		} catch (PolicyUnavailable $e) {
			throw AfterCopyFailure::unavailable($e, $copy, $written);
		} catch (\Throwable $e) {
			// The copy exists: nothing is rolled back or deleted, and the answer says where the original is kept.
			throw AfterCopyFailure::explain($e, new KeptCopy($root, $copy, $expected), $file, $this->visibilityGuard, $written);
		}
	}

	/**
	 * @param File $node The file after the write.
	 * @param array{sha256: string, size: int} $restored The bytes written.
	 * @return bool Whether it holds exactly those bytes; one that cannot be read is not known to.
	 */
	private static function holds(File $node, array $restored): bool {
		try {
			return FileDigest::measure($node, $restored['size']) === $restored;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * What does not depend on the version: the bytes of the file are read to be compared, under the server's locking.
	 *
	 * @param File $file File to restore.
	 * @return void
	 * @throws ToolFailure When its content may not be read, or the server has no native locking for it.
	 */
	public function assertReplaceable(File $file): void {
		DownloadPermission::assertAllowed($file);
		$this->writes->assertLocking($file);
	}

	/**
	 * Writes the content of a version over the file through the node, checking the locks right before.
	 *
	 * The version is read into a copy first and its own stream is closed before the write starts. A stream open on the
	 * version while the file is written holds the version's file open on the storage; where files_lock is installed
	 * (the Nextcloud 34 and 35 images ship it), taking the lock the write needs then fails with "locked by another
	 * operation", as the restore of a team folder file showed. The copy lives in memory up to {@see self::COPY_MEMORY}
	 * bytes and spills to a temporary file beyond that, so a large version costs no more memory than that. It must hold
	 * exactly the size files_versions announces: a version that ends early or a full temporary disk is refused here,
	 * before the file is touched.
	 *
	 * The type policy is read again after that stream is closed and immediately before the write. Without
	 * {@see LockAwareWrite} wired, the write runs without the files_lock check.
	 *
	 * @param object $manager The files_versions manager.
	 * @param object $version The IVersion to bring back.
	 * @param Folder $root The user's folder.
	 * @param File $file File to restore.
	 * @param string $path Normalized user-relative path of `$file`.
	 * @param string $viewerUid Authenticated user.
	 * @param ExpectedFile $expected The file as it was before the copy.
	 * @param string $copy Path of the copy, or empty for the authorized suspension.
	 * @return array{sha256: string, size: int} The bytes written, as {@see FileDigest::measure()} would find them.
	 * @throws ToolFailure When the version cannot be read or copied whole (nothing is written then) or a lock refuses the write.
	 *         The caller adds where the original is kept.
	 * @throws \OCP\Files\NotFoundException When a version other than the current one has no stored file.
	 * @throws FileTypeDenied When the current name is refused after the backup. The caller keeps the backup.
	 * @throws FileWritePolicyUnavailable When the policy cannot be read after the backup. The caller keeps the backup.
	 */
	private function writeVersion(object $manager, object $version, Folder $root, File $file, string $path, string $viewerUid, ExpectedFile $expected, string $copy): array {
		// The listed current version has no stored file; VersionStream reads it from the file itself.
		$stream = VersionStream::open($manager, $version, $file);
		if (!is_resource($stream)) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionRestoreFailed());
		}
		$content = null;
		try {
			try {
				$content = fopen('php://temp/maxmemory:' . self::COPY_MEMORY, 'w+');
				$size = (int)$version->getSize();
				if ($content === false || stream_copy_to_stream($stream, $content, $size + 1) !== $size) {
					throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionRestoreFailed());
				}
			} finally {
				// Before the write: the version's file must not be open while the file is written.
				if (is_resource($stream)) {
					fclose($stream);
				}
			}
			rewind($content);
			$hash = hash_init('sha256');
			if (hash_update_stream($hash, $content) !== $size) {
				throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionRestoreFailed());
			}
			$this->types->assertCurrentName($file);
			// Another write may have taken the room meanwhile, and a stream is cut at the free space.
			ReplacementRoom::assert($file, $content, $size, 0);
			$write = function () use ($root, $path, $file, $expected, $content, $copy): void {
				// Rewound inside, so a repeated write by the lock check starts from the first byte.
				rewind($content);
				$this->writes->put($root, $path, $file, $expected, $content, $copy);
			};
			NodeAccess::mutate(fn () => $this->locks !== null ? $this->locks->run($write, $file, $viewerUid, $path) : $write(),
				$this->visibilityGuard);
			return ['sha256' => hash_final($hash), 'size' => $size];
		} finally {
			if (is_resource($content)) {
				fclose($content);
			}
		}
	}

	/**
	 * @param string $viewerUid Authenticated user.
	 * @return IUser The user the versions belong to.
	 * @throws ToolFailure When files_versions is not enabled for them.
	 */
	private function requireVersioning(string $viewerUid): IUser {
		$user = $this->userManager->get($viewerUid);
		if ($user === null || !$this->appManager->isEnabledForUser(self::APP, $user)) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionsOff());
		}
		return $user;
	}

	/**
	 * @param IUser $user Owner of the versions.
	 * @param File $file File the version belongs to.
	 * @param string $revision Version identifier.
	 * @return object The IVersion whose revision matches.
	 * @throws ToolFailure When no version carries that identifier.
	 */
	private function find(IUser $user, File $file, string $revision): object {
		foreach ($this->manager()->getVersionsForFile($user, $file) as $version) {
			if ((string)$version->getRevisionId() === $revision) {
				return $version;
			}
		}
		throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionMissing($revision));
	}

	/**
	 * @return object The files_versions manager, resolved on first use.
	 * @throws ToolFailure When the app is enabled but its classes cannot be resolved.
	 */
	private function manager(): object {
		try {
			$manager = $this->container->get(self::MANAGER);
		} catch (NotFoundExceptionInterface | \RuntimeException) {
			$manager = null;
		}
		if (!is_object($manager)) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionsOff());
		}
		return $manager;
	}
}
