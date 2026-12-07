<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient, PolicyCellSnapshot};
use OCP\Files\{File, Folder, IRootFolder};
use OCP\{IDBConnection, IUser, IUserManager, Server};
use OCP\Notification\IManager as Notifications;
use OCP\Share\{IManager as Shares, IShare};

/** Native-only setup of owned users, rooms, shares and notifications; MCP calls under test run in another process. */
final class TalkScopeHttpScene {
	public readonly string $owner;
	public readonly string $actor;
	public readonly string $peer;
	public ?File $file = null;
	public ?string $filePath = null;
	/** @var list<IUser> Owned accounts. */
	private array $users = [];
	/** @var array<string,object> Owned native rooms. */
	private array $rooms = [];
	/** @var list<IShare> Owned shares, before room/file cleanup. */
	private array $shares = [];
	/** @var list<Folder> Owned fixture folders. */
	private array $folders = [];
	/** @var array<string,list<string>|null> Before selections, restored while users/resources still exist. */
	private array $scopes = [];
	/** @var array<string,McpClient> Credentials issued before observing a tool's effects. */
	private array $clients = [];
	private ?PolicyCellSnapshot $policy = null;
	/** Identities only; construction does not touch the instance. */
	public function __construct() {
		$suffix = bin2hex(random_bytes(5));
		$this->owner = 'mcp-it-sc-tk-o-' . $suffix;
		$this->actor = 'mcp-it-sc-tk-a-' . $suffix;
		$this->peer = 'mcp-it-sc-tk-p-' . $suffix;
	}
	/** @return void Create only this scenario's users and enable the prerequisites through official policy services. */
	public function seed(): void {
		foreach ([$this->owner, $this->actor, $this->peer] as $uid) {
			$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
			if (!$user instanceof IUser) throw new \RuntimeException('Synthetic Talk actor could not be created');
			$this->users[] = $user;
			$this->scopes[$uid] = Server::get(ResourceScopeMapper::class)->forModule($uid, 'talk')['items'] ?? null;
		}
		$grants = [['files', 'read'], ['talk', 'read'], ['talk', 'reply'], ['talk', 'create'], ['talk', 'attach'], ['talk', 'quote'], ['talk', 'file.initialize'], ['notifications', 'read'], ['notifications', 'dismiss']];
		$this->policy = PolicyCellSnapshot::capture(array_keys($this->scopes), $grants);
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach (array_keys($this->scopes) as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach ($grants as [$module, $operation]) $policy->setGrant($uid, $module, $operation, true);
		}
	}
	/** @param string $uid Owned actor. @param list<string>|null $tokens Exact selection. @return void Official admin write in one fresh native actor process, never a retry. */
	public function select(string $uid, ?array $tokens): void {
		try {
			if (!array_key_exists($uid, $this->scopes)) { throw new \RuntimeException('Not an owned Talk actor'); }
			$process = proc_open([PHP_BINARY, __DIR__ . '/talk-scope-actor.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			if (!is_resource($process)) { throw new \RuntimeException('Cannot start native Talk policy actor'); }
			fwrite($pipes[0], json_encode([$uid, $tokens], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
			$out = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
			$status = proc_close($process);
			$result = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
			if ($status !== 0 || ($result['saved'] ?? false) !== true) {
				throw new \RuntimeException('Native Talk policy actor failed: ' . ($result['error'] ?? 'invalid result') . '; stderr digest=' . hash('sha256', $stderr));
			}
		} catch (\Throwable $error) {
			if ($this->file !== null && $tokens !== null && $tokens !== []) {
				try { $this->selectionFailure($uid, $tokens[0]); } catch (\Throwable $probeError) {
					file_put_contents('/tmp/mcp-it-observations.txt', '[Talk selection probe failed] ' . $probeError::class . "\n", FILE_APPEND);
				}
			}
			throw $error;
		}
	}
	/** @param string $uid Owned actor. @param string $token First refused synthetic room. @return void Observe only after the first failure, never retry selection. */
	private function selectionFailure(string $uid, string $token): void {
		$data = ['current' => TalkSelectionProbe::read($uid, $this->file->getId(), $token), 'shares' => []];
		foreach ($this->shares as $share) { $data['shares'][] = ['id' => $share->getId(), 'target' => $share->getTarget(), 'status' => $share->getStatus(), 'permissions' => $share->getPermissions()]; }
		$process = proc_open([PHP_BINARY, __DIR__ . '/talk-selection-probe.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start Talk selection probe'); }
		fwrite($pipes[0], json_encode([$uid, $this->file->getId(), $token], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
		$status = proc_close($process);
		$data['fresh'] = $status === 0 ? json_decode($out, true, 512, JSON_THROW_ON_ERROR) : ['exit' => $status, 'stderrHash' => hash('sha256', $stderr)];
		file_put_contents('/tmp/mcp-it-observations.txt', '[Talk selection failure] ' . json_encode($data, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
	}

	/** @param string $uid Owned account. @param string $kind Basic or Bearer. @return McpClient Stateless real HTTP caller. */
	public function client(string $uid, string $kind = 'basic'): McpClient {
		return $this->clients[$uid . ':' . $kind] ??= new McpClient($kind === 'bearer' ? LoginFactory::bearer($uid) : LoginFactory::basic($uid));
	}
	/** @param string $name Fixture title. @return object Group shared by owner and actor, with one unread message. */
	public function group(string $name): object {
		$reply = $this->client($this->owner)->write('talk_create_group', ['name' => $name, 'participants' => [$this->actor]]);
		if (!$reply->ok()) throw new \RuntimeException($reply->describe());
		$room = $this->track(Server::get(\OCA\Talk\Manager::class)->getRoomByToken((string)$reply->json()['conversation_token']));
		$sent = $this->client($this->owner)->write('talk_reply', ['conversation_token' => $room->getToken(), 'message' => 'Unread scope fixture']);
		if (!$sent->ok()) throw new \RuntimeException($sent->describe());
		return $room;
	}
	/** @return object Existing 1:1 of two fresh accounts, created before any restriction. */
	public function direct(): object {
		$reply = $this->client($this->actor)->write('talk_message_user', ['user' => $this->peer, 'message' => 'Direct scope fixture']);
		if (!$reply->ok()) throw new \RuntimeException($reply->describe());
		return $this->track(Server::get(\OCA\Talk\Manager::class)->getOne2OneRoom($this->actor, $this->peer));
	}
	/** @return string Existing owned file for scope refusals, so absence cannot explain the result. */
	public function actorFile(): string {
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->actor)->newFolder('mcp-sc-tk-write-' . bin2hex(random_bytes(4)));
		$this->folders[] = $folder;
		return '/' . $folder->getName() . '/' . $folder->newFile('scope.md', 'Existing source for denied effects')->getName();
	}
	/** @return object File room both accounts can read; its native membership can later be removed before the join. */
	public function fileRoom(): object {
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->owner)->newFolder('mcp-sc-tk-' . bin2hex(random_bytes(4)));
		$this->folders[] = $folder;
		$this->file = $folder->newFile('scope-' . bin2hex(random_bytes(4)) . '.md', 'Talk scope file');
		$this->filePath = '/' . $this->file->getName();
		$manager = Server::get(Shares::class);
		$share = $manager->newShare()->setNode($this->file)->setShareType(IShare::TYPE_USER)->setSharedWith($this->actor)->setSharedBy($this->owner)->setPermissions(\OCP\Constants::PERMISSION_READ);
		$this->shares[] = $manager->createShare($share);
		$room = $this->newFileRoom();
		Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [['actorType' => 'users', 'actorId' => $this->actor, 'displayName' => $this->actor]]);
		return $room;
	}
	/** @param object $room Selected file room. @return void Revoke native participation, keeping direct file access. */
	public function removeActor(object $room): void {
		Server::get(\OCA\Talk\Service\ParticipantService::class)->removeUser($room, Server::get(IUserManager::class)->get($this->actor), \OCA\Talk\Events\AAttendeeRemovedEvent::REASON_LEFT);
	}
	/** @param object $old Old file room. @return object New token for the same file, not added to the scope. */
	public function replaceFileRoom(object $old): object {
		$this->removeRoom($old);
		return $this->newFileRoom();
	}
	/** @param object $room Owned fixture room @return void Remove only this room, leaving the same shared file readable. */
	public function removeRoom(object $room): void {
		Server::get(\OCA\Talk\Service\RoomService::class)->deleteRoom($room);
		unset($this->rooms[(string)$room->getToken()]);
	}
	/** @param object $first Admitted native group. @param object $second Excluded native group. @return void Create two room references owned by the actor. */
	public function roomShares(object $first, object $second): void {
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->actor)->newFolder('mcp-sc-tk-shares-' . bin2hex(random_bytes(4)));
		$this->folders[] = $folder;
		$file = $folder->newFile('shared.md', 'Room reference fixture');
		foreach ([$first, $second] as $room) {
			$manager = Server::get(Shares::class);
			$share = $manager->newShare()->setNode($file)->setShareType(IShare::TYPE_ROOM)->setSharedWith((string)$room->getToken())->setSharedBy($this->actor)->setPermissions(\OCP\Constants::PERMISSION_READ);
			$this->shares[] = $manager->createShare($share);
		}
	}
	/** @param string $token Native object identity. @param string $type Producer type. @return int Notification owned only by the fixture actor. */
	public function notification(string $token, string $type = 'room'): int {
		$note = Server::get(Notifications::class)->createNotification()->setApp('spreed')->setUser($this->actor)->setDateTime(new \DateTime())->setObject($type, $token)->setSubject('invitation', ['actorId' => $this->owner]);
		return Server::get(\OCA\Notifications\Handler::class)->add($note);
	}
	/** @return int Current native room count; no read projection can hide creation from this oracle. */
	public function roomCount(): int {
		$q = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $q->select($q->func()->count('id', 'n'))->from('talk_rooms')->executeQuery();
		try { return (int)$result->fetchOne(); } finally { $result->closeCursor(); }
	}
	/** @return void Restore policy first; then delete only resources created by this scenario, even if one cleanup fails. */
	public function close(): void {
		$error = null;
		$attempt = static function (callable $work) use (&$error): void { try { $work(); } catch (\Throwable $caught) { $error ??= $caught; } };
		foreach ($this->scopes as $uid => $tokens) $attempt(fn () => $this->select($uid, $tokens));
		foreach ($this->shares as $share) $attempt(fn () => Server::get(Shares::class)->deleteShare($share));
		foreach ($this->rooms as $room) $attempt(fn () => Server::get(\OCA\Talk\Service\RoomService::class)->deleteRoom($room));
		foreach ($this->folders as $folder) $attempt(fn () => $folder->delete());
		$attempt(fn () => $this->policy?->restore());
		foreach ($this->users as $user) $attempt(fn () => $user->delete());
		$this->scopes = $this->shares = $this->rooms = $this->folders = $this->users = [];
		if ($error !== null) throw $error;
	}
	/** @param object $room Native owned room. @return object Same room with cleanup ownership recorded. */
	private function track(object $room): object { $this->rooms[(string)$room->getToken()] = $room; return $room; }
	/** @return object File room with only the owner enrolled; fixture creation never grants the MCP actor a token. */
	private function newFileRoom(): object {
		$room = Server::get(\OCA\Talk\Service\RoomService::class)->createConversation(\OCA\Talk\Room::TYPE_PUBLIC, $this->file->getName(), null, \OCA\Talk\Room::OBJECT_TYPE_FILE, (string)$this->file->getId());
		Server::get(\OCA\Talk\Service\ParticipantService::class)->addUsers($room, [['actorType' => 'users', 'actorId' => $this->owner, 'displayName' => $this->owner]]);
		return $this->track($room);
	}
}
