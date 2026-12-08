<!--
SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Calendar series split corpus

This is offline provenance and input data for RC-6c. It does not establish that
any native split, scheduling, CalDAV roundtrip or GUI client session succeeded.
No JavaScript, Kotlin or Android runtime is required. Tests use committed bytes
without network access.

`manifest.json` keeps **four external origins** in `externalOrigins`, separately
from `calendarSourceForm` (Calendar 6.6.2 / calendar-js 8.1.6 reconstructed by
source reading). The latter is not a fifth externally exported client sample.

## Origins and transformations

- **Thunderbird/Lightning form:** the Nextcloud server fixture identifies Mozilla
  Calendar and carries X-MOZ-GENERATION, a YEARLY rule and Europe/Berlin TZID.
  The derivative adds a moved override and future EXDATE. Those additions are
  authored test data; the original did not contain an override.
- **Apple form:** a literal heredoc in Sabre's `testInviteChangeExdateOrder`, with
  Apple PRODID, folded attendees and multiple EXDATE properties/values. The
  derivative supplies a fixed DTSTAMP missing from this broker input,
  substitutes example.invalid participant addresses and adds an
  authored moved override, preserving the original weekly recurrence and UID.
- **Outlook/Exchange form:** DAVx5's public `outlook1.ics` fixture, with Exchange
  2010 PRODID, Windows TZIDs, VTIMEZONE, a folded long UID and X-MICROSOFT fields.
  The derivative removes METHOD:PUBLISH from the CalDAV resource and adds an
  authored EXDATE and moved override. The original publish document is retained.
- **DAVx5 form:** the literal expected output of the real DAVx5 generator's test,
  with COUNT, two VTIMEZONEs and an existing moved override. The test's TestUA/1.0
  PRODID is retained. The pinned production sync reference in the manifest documents this generator
  being used for uploads. Its complete content is not duplicated in this tree. The derivative adds EXDATE and completes the test's trigger-only
  VALARM with ACTION:DISPLAY and DESCRIPTION. This is not a captured device export.
- **Calendar source form:** the official Calendar recurring test template, its
  settings.js product identifier, the calendar-js factory and existing pinned
  Calendar/recurrence sources. The derivative assembles the Calendar 6.6.2 PRODID,
  a finite rule, EXDATE, SEQUENCE, an unknown property and alarm; it removes the
  source template's deliberately invalid Monday RID from the positive weekly
  fixture. It retains the five valid overrides, including moves across the cut.
  The unmodified source still contains the deliberately invalid RID. No Calendar
  JS was executed, and this form is not an authenticated application export.

The originals remain unmodified. For extracted originals, the complete pinned
source is committed as text, with the exact line selection in the manifest.
Apple selects literal ICS lines; DAVx5 concatenates JSON-compatible string
literals from a single expected-output assertion. Neither extraction evaluates
source code. Full-source, extracted-original, base and derived SHA-256 values
are distinct. All declared derivative operations have exact before/after text,
expected occurrence count and reason; long derived lines are explicitly folded
without changing unfolded values, and final line endings are CRLF. Local
`.gitattributes` disables newline conversion so Git preserves the hashed bytes,
including when core.autocrlf=input is configured.

The manifest records original UID, literal master RRULE, original override
VALUE/TZID/RID tuples and a cut identity. These are fixture facts, not a recurrence
or partition algorithm. The inputs are historical so import/REPORT can use fixed
query windows. A later scheduling scene must explicitly map participants to its
own disposable users and shift dates coherently to the future, preserving rule
phase, timezone, exceptions and periods. That runtime transformation is not yet
implemented here. Never send to the original sample's participants.

## Notices and offline verification

Fourteen retained payloads have their SHA-256 and attribution/license record in
the manifest,
and an SPDX sidecar. The unmodified Sabre and DAVx5 notices are retained under
`notices/`; DAVx5's AUTHORS statement is pinned by link/hash in
`referenceSources` rather than copied into the tree. Root LICENSES contains
BSD-3-Clause and GPL-3.0-only texts in addition to the existing AGPL text.
Derivatives preserve upstream license obligations and identify Sintax additions.
These are development/test fixtures, not a new application dependency. Seven
context-only upstream files are represented by immutable links, complete-file
hashes, licenses, attribution and context in `referenceSources`. The offline
focal checks that metadata; it does not read or hash absent reference contents.
Only the two extraction source programs and the Calendar reconstruction template
remain as complete upstream content, alongside the original/derived ICS and
license notices.

`SeriesSplitCorpusTest.php` checks origin classification, payload inventory,
sidecars/hashes, literal extraction, declared transformations and parsed UID/RID
identity for all five forms. It only reads committed sources, including the
existing Calendar source pins. This focal is written before corpus materialization
and must be executed in the coordinator's local slot; source and fixture checks
are not proof of the native HTTP scene. REUSE must run from a clean ROOT archive
in an authorized Colima slot.

The future CalDAV time-range proof must be separate from the current UID-only
`RecurringCalendarScene::expanded` helper: issue a REPORT without a UID filter
and assert presence/absence of the expected old/new URIs. The composed HTTP
scenario awaits accepted RC-6b/EX and confirmation of its concrete readback.
