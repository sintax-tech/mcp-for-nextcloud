<!--
  SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Item protection HTTP proofs

These tests use the installed application's routes, real form logins, in-memory cookies and native CSRF tokens.
They never replace a controller, facade, session, policy engine, activation object or native admission service.
Deck data comes from FunctionalDeckScene; Calendar data is created through cookie-authenticated native DAV.
All users/boards/calendars are disposable, and the scene restores its captured application configuration.
Read-only policy observations assert refusal leaves the envelopes, revision and outbox count unchanged.

The first commit proves the closed barrier with exact HTTP 503 and {"error":"Unavailable"}.
The second commit adjusts that same test to require the shipped activation to be open and adds the positive flows.
Apply the second commit ONLY together with the final joint Deck/Calendar item-protection activation; it intentionally
fails if production is still closed. There are no conditional skips, runtime flags or dependency-injection bypasses.
The parent EX-2b branch and the product are unchanged by this test branch.

Personal selection follows native ACL, independently of MCP grants/scope. Both MCP read grants are explicitly denied
in the fixture. Missing native items, unreadable native items, foreign marks and foreign receipts get the same generic
semantic refusal; the admin's explicit event UID input intentionally does not confirm existence.
See artifacts/decisoes-1-5-0/ex-2b/index.md (native picker, personal identity, opaque admin input and reference lifecycle).

The activated composition must include the UI-SC routes/contracts, PersonalMarksFacade, ItemProtectionDirectoryFacade,
card commands/undo/admission, Calendar commands and native preparations, both read providers, occurrence references,
and all consumer enforcement. The test asserts HTTP contracts rather than depending on concrete facade names.
No local PHP/PHPUnit, Docker or GitHub execution was performed when writing these tests. Run in the final CI matrix.
