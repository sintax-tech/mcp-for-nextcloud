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
   through the visibility guard. Empty and clean folders are allowed. The ceiling is `ReorganizationLimits::NODES`
   items; the folders of one batch share it. An undo proves only the folders whose way back is allowed.
2. **Approval.** `plan_state` binds the call, each folder with its id and whether it is empty, and the excluded tags. A
   missing or different state answers with the new plan and writes nothing, also when no folder needs proof any more. It
   is optional in the schema because a move that checked no folder has none.
3. **Under the exclusive lock.** `ExclusiveFolderMove` runs the check inside the native move, at the only point where
   Nextcloud holds the source exclusively (`ExclusiveMoveWrapper` cites `View::rename` of 34.0.4 and 35.0.1). The folder
   is read again by its path and must have the id of the plan, because a node lists the children of the id it was read
   with. `FolderMoveApproval` then holds it to what was approved: the same state, the same excluded tags and what is left
   of the ceiling, which the whole run shares. A refusal there leaves the folder where it was.
4. **After the move.** The folder is scanned again and the ids read under the lock are asked for the excluded tags. A
   difference makes the outcome uncertain; nothing is undone. When an undo cannot tell whether an item went back, the
   record keeps it as `uncertain`, apart from the pending ones, and no later undo tries it.

**A move cannot miss the check.** The target path is locked exclusively before the native move, and only the wrapper
answers for that lock. If a listener rebuilds or wraps a mount during the `rename` signal, `View::rename` fails to lock the
target and changes nothing. The wrapper also refuses any other move onto the target, the same internal paths coming from
another storage included. It lives in the mounts of the current request and is removed in `finally`. `MoveWrapperProbe`
compares the private class it extends before loading it; a difference refuses the move.

One refusal, `FolderMoveMessages::refused`, covers an excluded or unreadable descendant, a nested mount, a mount root, a
Team folder with advanced permissions, a server or storage without native locking and too many items. It does not say
which one applies, and one refused folder refuses its batch. It comes only after every folder was read, or at the ceiling,
with the same queries for an excluded item as for any other, so its time does not tell where the item is. An exclusion
activated after a plan that checked no folder stops the move the same way.

**What remains:** assigning a tag takes no file lock, so a tag added after the last check is not noticed. Direct writes to
the disk, apps that bypass the native View and `occ files:scan` do not respect the lock either. Plan and receipt say so.
