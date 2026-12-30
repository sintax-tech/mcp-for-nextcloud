<!--
  SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# D7 folder exposure contract (issue #4, A3)

The operation order is **node visibility (D6), D7, recursive helpers, mutation**.
The coordinator confirmed this precedence on 2026-10-15: an excluded node or
unreadable/invalid exclusion configuration gives the generic not-found refusal,
never a folder-specific message that would reveal the node's existence. A visible folder
with exclusions configured gets the D7 refusal for sharing, copying and deleting,
without any subtree enumeration. Changing directory is decided by the content of the
folder since 1.8.0 (#94), see “Folder moves” below.

| Path | Gate location | Protected downstream work |
| --- | --- | --- |
| Copy plan and confirm | `Reorganization::planCopy/copy`, after `writable` | `measure`, destination checks, copy |
| Move plan and confirm | `MoveHandler::folderPlan`, immediately after `inspect` | approval, projected policy, locks, the native move |
| Batch plan and confirm | `MoveBatchPlanner`, over every folder of the batch before any effect | `planDirs`, `createFolders`, mutation |
| Undo plan and confirm | `UndoBatchHandler`, after batch identity/lifetime/undone and visibility checks | `emptyDirs`, folder recreation and mutation |
| Share/link create and update | `ShareWriter::prepare/prepareLink`, after `ShareAccess::ownNode` | all IShareManager queries and writes, including policy getters |
| Share list by path and by page | `ShareLister`, using the resolved visible node | `ShareFormatter` returns `url: null` for folder links and never reads their token; visible file URLs stay unchanged |

## Folder moves (#94)

A move between two directories needs the content of the folder proved. A move that stays in the same parent, and a move
of a single file, do not.

1. **Plan.** After authorization, `FolderMoves::check` holds a shared lock on the folder and `FolderContentScan` lists it
   whole through the visibility guard. Empty and clean folders are allowed. The ceiling is `ReorganizationLimits::NODES`
   items; the folders of one batch share it.
2. **Approval.** `plan_state` binds the call, each folder with its id and whether it is empty, and the excluded tags. A
   missing or different state answers with the new plan and writes nothing. It is optional in the schema because a move
   that checked no folder has none.
3. **Under the exclusive lock.** `ExclusiveFolderMove` runs the same scan inside the native move, at the only point where
   Nextcloud holds the source exclusively (`ExclusiveMoveWrapper` cites `View::rename` of 34.0.4 and 35.0.1). A refusal
   there leaves the folder where it was. The wrapper lives in the mounts of the current request, answers only to the exact
   pair of paths and is removed in `finally`.
4. **After the move.** The folder is scanned again and the ids read under the lock are asked for the excluded tags. A
   difference makes the outcome uncertain; nothing is undone.

One refusal, `FolderMoveMessages::refused`, covers an excluded or unreadable descendant, a nested mount, a mount root, a
Team folder with advanced permissions, a server or storage without native locking and too many items. It does not say
which one applies, and one refused folder refuses its batch. An exclusion activated after a plan that checked no folder
stops the move the same way.

**What remains:** assigning a tag takes no file lock, so a tag added after the last check is not noticed. Direct writes to
the disk, apps that bypass the native View and `occ files:scan` do not respect the lock either. Plan and receipt say so.

`FolderMoveExclusionTest` and `FolderMoveBatchExclusionTest` cover this with a lock-order double; `FolderMoveTest`
(integration) covers it on the real server, where another process is answered 423 while the check runs.

Renames compare the positive canonical file IDs of the actual source and target
parents. A missing/unresolved parent cannot prove a rename. A requested virtual
parent from batch `mkdirs` cannot stand in for the actual target parent.

`FolderExposureTest` instruments directory listing (including undo `emptyDirs`),
lock-manager queries, sharing-policy queries, share reads/writes and tree mutations.
The refused share, link and copy paths have zero subtree listing, lock queries and
mutations. It covers clean folders and folders with protected descendants, invalid/unreadable config,
mixed batches, existing shares, activation between preview and confirmation, and
undo before any empty-folder scan. Directory listing is deliberately retained on
permitted paths and on the checked move. Rename, batch rename and undo retain descendant lock refusals,
including locks appearing after a plan; removing a folder share remains permitted.

Request boundaries in these doubles are modeled by `VisibilityGuard::clearCache`.
Production requests resolve a fresh request-scoped guard; no visibility/config
cache is stored across requests. Real core behavior and event delivery are proven by A4
(`WritesTest` against the real share manager, copy and move; see `EXCLUSION-MATRIX.md`).
The existing privacy-race batch test now moves an individual file first, preserving
its after-mutation tag assertion.

One new source string is defined by `FilesMessages::folderExposureRefused`:

> Folders cannot be shared, copied or deleted through this connector while at least one system tag is configured as “Excluded from MCP access”. Use the Nextcloud Files interface for these folder operations.

Since 1.7.2 (#95) the message names its real trigger: D7 is active as soon as one system tag is configured
as excluded, whatever the folder contains. The wording reveals no protected name, path or existence.
Its consumers are folder sharing (`ShareAccess`), copy (`CopyHandler`) and `files_delete` of a visible folder
(`DeleteFolderBoundary`, after the D6 visibility check). Since 1.8.0 it no longer names moves.

Portuguese and Spanish entries are added together in their JSON and JS catalogs.
The German entry arrived with the reviewed translation of the 1.1.0 strings (it used the
English fallback until then). The local translation contract checks Portuguese, Spanish
and German. There is no new tool. The only new
argument is the optional `plan_state` of the three moving tools (1.8.0). The approved output change is the nullable `url` on folder link
list items when exclusions are configured; no share is revoked or modified by listing.

Non-link shares retain the absence of the `url` key. Undo also reapplies D7 per
item immediately before its lock/write guard, and its folder check under the exclusive lock, preserving remaining items for retry.
