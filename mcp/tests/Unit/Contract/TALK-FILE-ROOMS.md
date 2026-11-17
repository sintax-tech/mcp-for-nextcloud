<!--
  SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Talk file conversations: the native chain and its effects

Source contract of the Talk releases the integration harness installs, Talk 24.0.6 (Nextcloud 34) and 25.0.6
(Nextcloud 35), read from the official archives pinned by SHA256. The facts are recorded in
`tests/fixtures/nextcloud-api/talk-file-rooms.json` by `generate-talk-file-rooms.php` and checked by
`NextcloudApi/Talk/TalkFileRoomsContractTest`; the readers (`TalkRoomFacts`, `TalkJoinFacts`) stop the generator on
any missing part, and `TalkFactsExtractorTest` proves they do. The two releases behave the same for file rooms. They
differ only in the way the route reads the `conversations_files` switch (`IConfig::getAppValue` default `'1'` in
24.0.6, `IAppConfig::getAppValueBool` with lexicon default `true` in 25.0.6) and in the classified-room listener
Talk 25.0.6 adds on `CallEndedEvent`, which skips file rooms. This is the source contract; the runtime proof of
creating, joining and leaving belongs to the tickets that publish those effects.

## Never used: `GET /ocs/v2.php/apps/spreed/api/v1/file/{fileId}`

`FilesIntegrationController::getRoomByFileId()` creates the room when the lookup misses. It is not a read. MCP code
never names that controller or its actions, nor the literal paths of the creating routes (`/apps/spreed/api/<version>/file/`,
`/publicshare/`, or `api/{apiVersion}/file/`): `TalkFileRouteUse` scans `lib/` in the contract test.

## Lookup: `Manager::getRoomByObject('file', $fileId)`

- One `SELECT` on `talk_rooms` by object type and object id, oldest room first (`r.id ASC`).
- `RoomNotFoundException` when no row matches or the row has no token.
- No insert, update, delete or event: no room, attendee, session, lobby, `lastPing` or `lastReadMessage` change.
- It grants nothing. It ignores who asks, so the caller checks the file (every alias, through the Files access guard)
  and the Talk participation (`ParticipantService::getParticipant($room, $uid, false)`) apart. A readable file whose room
  has no such participant answers "no conversation", without the token.

## Initialization: `RoomService::createConversation(Room::TYPE_PUBLIC, $name, null, Room::OBJECT_TYPE_FILE, $fileId)`

Preconditions the route applies, and MCP applies before the effect:

1. `conversations_files` is on (default on).
2. `Util::getAnyNodeOfFileAccessibleByUser($fileId, $uid)` finds a regular file (folders are filtered out) in the
   user's own folder, that is, direct access through ownership or a user, group, circle or room share.
3. `count(Util::getUsersWithAccessFile($fileId, $uid)) > 1` or `Util::canGuestsAccessFile($fileId)`: shared with at
   least one other user, or publicly.
4. The lookup still misses right before the creation.

Name: `RoomService::prepareConversationName($fileName)`, that is `rtrim(mb_substr(ltrim($name), 0, 64))`.

Refusal: when `force_passwords` is on, a public room without password throws `PasswordException`. MCP reports it and
never sets a password to get around it.

Effects, in order:

1. `Manager::createRoom()` inserts the `talk_rooms` row (new token, object `file`/`$fileId`, no password, not listable).
2. `RoomCreatedEvent` reaches `SystemMessageListener`, which posts `conversation_created`. Its actor is the user of
   `IUserSession`. The message becomes the room's last message.
3. No attendee is added: without owner, the creator is not a participant until joining.

Two concurrent creations can both insert; the lookup then returns the oldest room. MCP re-reads and reports what it
finds, without a creation loop and without deleting a room.

## Join: `ParticipantService::joinRoom($roomService, $room, $user, '', false)`

1. `BeforeUserJoinedRoomEvent` first. For `file` rooms the Files listener cancels the join of a user without direct
   access to the file (a public share token held by the Talk session also admits the user; MCP never uses public
   shares) and, otherwise, adds the user if not yet an attendee, through `addUsers()` without participant type, so as a
   persistent `Participant::USER` (3).
2. A cancelled join runs `removeUser($room, $user, REASON_LEFT)` (an existing attendee is removed) and throws
   `UnauthorizedException`. MCP checks the file access before calling `joinRoom()`, so its own refusal never reaches this
   removal.
3. A new attendee's `lastReadMessage` is the room's last message id: the whole existing history becomes read for that
   user. `AttendeesAddedEvent` then reaches, in this order:
   - `ActivityListener`: no activity for a user adding themselves;
   - `SystemMessageListener`: posts `user_added` (file room, participant type other than self-joined), after that
     read marker;
   - `ReferenceInvalidationListener`: invalidates the reference cache of the room token;
   - `ResourceListener`: invalidates the collaboration resource access cache of the room;
   - `NotificationListener`: no invitation notification in file rooms;
   - `SignalingListener`: with the external signaling server, notifies it of the new attendee (`notifyAttendeesAdded`);
     the internal signaling ignores this event.
4. `SessionService::createSessionForAttendee()` opens a session (`lastPing` now, `in_call` = `FLAG_DISCONNECTED`).
5. `UserJoinedRoomEvent` marks the room's invitation and reaction notifications of the user as read, and the internal
   signaling refreshes the room's participant list (`refreshParticipantList`).

A user who already is an attendee gets steps 1, 4 and 5 only: no new attendee, no read marker change, no system
message.

## Leave: `ParticipantService::leaveRoomAsSession($room, $participant)`

- `BeforeSessionLeftRoomEvent`: the internal signaling refreshes the participant list.
- Deletes the session opened by the join.
- `SessionLeftRoomEvent`: the external signaling is notified (`notifySessionLeftRoom`); the public share listener acts
  on video verification rooms only, never on file rooms (the same holds for its `BeforeUserJoinedRoomEvent` check).
- Removes the attendee only when it is `Participant::USER_SELF_JOINED` (5) without sessions left. The persistent
  `Participant::USER` the Files listener added stays.
- For that persistent participant it runs `resetCallStateWhenNeeded()` instead, which can end a call that is already
  going on in the room even though the MCP session never took part in it:
  1. nothing when the room's `call_flag` is `FLAG_DISCONNECTED` (no call);
  2. nothing while any session of the room is in the call (`in_call` other than `FLAG_DISCONNECTED`) with a `last_ping`
     within `Session::SESSION_TIMEOUT`;
  3. otherwise `RoomService::resetActiveSince($room, null)`: `BeforeCallEndedEvent`, then an update of `talk_rooms`
     that clears `active_since`, `call_flag` and `call_permissions` (only while `active_since` is set; when another
     request already did it, nothing more happens), then `CallEndedEvent`.
  4. `CallEndedEvent` reaches `ActivityListener`, which posts the `call_ended` system message and, when users took
     part in the call, the `call` activity (voice rooms excepted);
     `RecordingListener`, which stops a running recording; and `TalkV1RoomModifiedListener`
     (`Federation\Proxy\TalkV1\Notifier\RoomModifiedListener`), which tells the room's federated attendees, if any,
     that the call ended and removes an attendee whose server does not take the notification. Talk 25.0.6 also
     registers `ClassifiedRoomAutoDeleteListener`, which skips every room bound to an object, so file rooms.

  So leaving can end a call only when nobody is actively in it (every session in it has stopped pinging). The join
  preview must warn about it.

## What a read never does

Resolve, read and preview use only the lookup, the participant check and the existing chat reading. They never call
the route, `createConversation()`, `joinRoom()` or `leaveRoomAsSession()`, so no room, attendee, session, read marker,
notification or system message changes.
