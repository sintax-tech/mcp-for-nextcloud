<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

return ['routes' => [
	['name' => 'mcp#post', 'url' => '/', 'verb' => 'POST'],
	['name' => 'mcp#get', 'url' => '/', 'verb' => 'GET'],
	['name' => 'mcp#delete', 'url' => '/', 'verb' => 'DELETE'],
	// The token in the path is the credential, so these are public and CSRF-free on purpose.
	['name' => 'checkout#download', 'url' => '/checkout/{token}', 'verb' => 'GET'],
	['name' => 'checkout#upload', 'url' => '/checkout/{token}', 'verb' => 'PUT'],
	// curl -T sends PUT, but several HTTP clients use POST for the same body.
	['name' => 'checkout#uploadPost', 'url' => '/checkout/{token}', 'verb' => 'POST'],
	['name' => 'settings#personal', 'url' => '/settings/personal', 'verb' => 'POST'],
	['name' => 'grants#index', 'url' => '/api/grants', 'verb' => 'GET'],
	// POST keeps "bulk" from colliding with a user whose uid is "bulk" on PUT /api/grants/{uid}.
	['name' => 'grants#bulk', 'url' => '/api/grants/bulk', 'verb' => 'POST'],
	// Same reasoning: POST never collides with the per-user PUT route.
	['name' => 'grants#commands', 'url' => '/api/grants/commands', 'verb' => 'POST'],
	// Read only: what the same commands would leave, for the preview of a reset.
	['name' => 'override_preview#index', 'url' => '/api/grants/commands/preview', 'verb' => 'POST'],
	['name' => 'grants#undo', 'url' => '/api/grants/undo', 'verb' => 'POST'],
	['name' => 'grants#update', 'url' => '/api/grants/{uid}', 'verb' => 'PUT'],
	['name' => 'grants#service', 'url' => '/api/service', 'verb' => 'PUT'],
	// Group ids are opaque and may hold any byte but NUL, so they travel in the query or the body, never in the path.
	['name' => 'group_directory#index', 'url' => '/api/group-directory', 'verb' => 'GET'],
	['name' => 'group_directory#detail', 'url' => '/api/group-directory/detail', 'verb' => 'GET'],
	['name' => 'unknown_group_grants#index', 'url' => '/api/group-grants/unknown', 'verb' => 'GET'],
	['name' => 'unknown_group_grants#clear', 'url' => '/api/group-grants/unknown', 'verb' => 'DELETE'],
	['name' => 'grants#group', 'url' => '/api/group-grants', 'verb' => 'GET'],
	['name' => 'grants#previewGroup', 'url' => '/api/group-grants/preview', 'verb' => 'POST'],
	['name' => 'grants#saveGroup', 'url' => '/api/group-grants', 'verb' => 'PUT'],
	['name' => 'grants#oauthClients', 'url' => '/api/oauth-clients', 'verb' => 'GET'],
	['name' => 'grants#updateOauthClients', 'url' => '/api/oauth-clients', 'verb' => 'PUT'],
	// The module is the last segment, so a uid never collides with "candidates".
	['name' => 'scope#show', 'url' => '/api/scope/{uid}/{module}', 'verb' => 'GET'],
	['name' => 'scope#candidates', 'url' => '/api/scope/{uid}/{module}/candidates', 'verb' => 'GET'],
	['name' => 'scope#update', 'url' => '/api/scope/{uid}/{module}', 'verb' => 'PUT'],
	// Opaque GIDs stay in query/body; only the fixed scope family travels in the path.
	['name' => 'group_scope_orphans#index', 'url' => '/api/group-scope-orphans', 'verb' => 'GET'],
	['name' => 'group_scope_orphans#destroy', 'url' => '/api/group-scope-orphans', 'verb' => 'DELETE'],
	['name' => 'group_scope#index', 'url' => '/api/group-scope', 'verb' => 'GET'],
	['name' => 'group_scope#show', 'url' => '/api/group-scope/{module}', 'verb' => 'GET'],
	['name' => 'group_scope#candidates', 'url' => '/api/group-scope/{module}/candidates', 'verb' => 'GET'],
	['name' => 'group_scope#preview', 'url' => '/api/group-scope/{module}/preview', 'verb' => 'POST'],
	['name' => 'group_scope#update', 'url' => '/api/group-scope/{module}', 'verb' => 'PUT'],
	// The user, the path and the calendar travel in the query: a uid or a path may hold any byte but NUL.
	['name' => 'inspector#access', 'url' => '/api/inspector/access', 'verb' => 'GET'],
	['name' => 'inspector#path', 'url' => '/api/inspector/path', 'verb' => 'GET'],
	['name' => 'inspector#calendar', 'url' => '/api/inspector/calendar', 'verb' => 'GET'],
	['name' => 'grants#logsAccess', 'url' => '/api/logs-access', 'verb' => 'GET'],
	['name' => 'grants#updateLogsAccess', 'url' => '/api/logs-access', 'verb' => 'PUT'],
	['name' => 'logs_privacy#show', 'url' => '/api/logs-privacy', 'verb' => 'GET'],
	['name' => 'logs_privacy#update', 'url' => '/api/logs-privacy', 'verb' => 'PUT'],
	['name' => 'connections#index', 'url' => '/api/connections', 'verb' => 'GET'],
	// Two path segments, so a user id never collides with a numeric connection id.
	['name' => 'connections#revokeUser', 'url' => '/api/connections/users/{uid}', 'verb' => 'DELETE'],
	['name' => 'connections#destroy', 'url' => '/api/connections/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
	['name' => 'my_connections#index', 'url' => '/api/my/connections', 'verb' => 'GET'],
	['name' => 'my_scope#index', 'url' => '/api/my/scope', 'verb' => 'GET'],
	['name' => 'my_connections#destroy', 'url' => '/api/my/connections/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
	// The session owner's own marks and occurrence references; the actor always comes from the session, never the path.
	['name' => 'my_marks#index', 'url' => '/api/my/marks', 'verb' => 'GET'],
	['name' => 'my_marks#candidates', 'url' => '/api/my/marks/candidates/{kind}', 'verb' => 'GET'],
	['name' => 'my_marks#create', 'url' => '/api/my/marks', 'verb' => 'POST'],
	// POST keeps "undo" from colliding with an opaque mark id on DELETE /api/my/marks/{ref}.
	['name' => 'my_marks#undo', 'url' => '/api/my/marks/undo', 'verb' => 'POST'],
	['name' => 'my_protection_references#index', 'url' => '/api/my/marks/references', 'verb' => 'GET'],
	['name' => 'my_protection_references#create', 'url' => '/api/my/marks/references', 'verb' => 'POST'],
	['name' => 'my_protection_references#destroy', 'url' => '/api/my/marks/references/{ref}', 'verb' => 'DELETE'],
	['name' => 'my_marks#destroy', 'url' => '/api/my/marks/{ref}', 'verb' => 'DELETE'],
	// Administrative item protections: opaque entries only, never titles or content.
	['name' => 'item_protection#index', 'url' => '/api/protections/items', 'verb' => 'GET'],
	['name' => 'item_protection#create', 'url' => '/api/protections/items', 'verb' => 'POST'],
	['name' => 'item_protection#undo', 'url' => '/api/protections/items/undo', 'verb' => 'POST'],
	['name' => 'item_protection#destroy', 'url' => '/api/protections/items/{ref}', 'verb' => 'DELETE'],
	['name' => 'backup_settings#show', 'url' => '/api/backup-settings', 'verb' => 'GET'],
	['name' => 'backup_settings#update', 'url' => '/api/backup-settings', 'verb' => 'PUT'],
	['name' => 'file_write_policy#show', 'url' => '/api/file-write-policy', 'verb' => 'GET'],
	['name' => 'file_write_policy#update', 'url' => '/api/file-write-policy', 'verb' => 'PUT'],
	['name' => 'checkout_limit#show', 'url' => '/api/checkout-limit', 'verb' => 'GET'],
	['name' => 'checkout_limit#update', 'url' => '/api/checkout-limit', 'verb' => 'PUT'],
	['name' => 'file_read_limit#show', 'url' => '/api/file-read-limit', 'verb' => 'GET'],
	['name' => 'file_read_limit#update', 'url' => '/api/file-read-limit', 'verb' => 'PUT'],
	['name' => 'chat_apps#update', 'url' => '/api/chat-apps', 'verb' => 'PUT'],
	['name' => 'write_activity#update', 'url' => '/api/write-activity', 'verb' => 'PUT'],
	['name' => 'write_audit#update', 'url' => '/api/write-audit', 'verb' => 'PUT'],
	['name' => 'confirmation_policies#index', 'url' => '/api/confirmation-policies', 'verb' => 'GET'],
	['name' => 'confirmation_policies#create', 'url' => '/api/confirmation-policies', 'verb' => 'POST'],
	['name' => 'confirmation_policies#revokeById', 'url' => '/api/confirmation-policies', 'verb' => 'DELETE'],
	['name' => 'confirmation_policies#revoke', 'url' => '/api/confirmation-policies/{id}', 'verb' => 'DELETE'],
	['name' => 'chat_attachments#show', 'url' => '/api/chat-attachments', 'verb' => 'GET'],
	['name' => 'chat_attachments#update', 'url' => '/api/chat-attachments', 'verb' => 'PUT'],
	['name' => 'tags#index', 'url' => '/api/admin/tags', 'verb' => 'GET'],
	['name' => 'tags#update', 'url' => '/api/admin/tags', 'verb' => 'PUT'],
	['name' => 'metadata#protectedResource', 'url' => '/.well-known/oauth-protected-resource', 'verb' => 'GET'],
	['name' => 'metadata#authorizationServer', 'url' => '/.well-known/openid-configuration', 'verb' => 'GET'],
	['name' => 'metadata#oauthServer', 'url' => '/.well-known/oauth-authorization-server', 'verb' => 'GET'],
	['name' => 'metadata#jwks', 'url' => '/.well-known/jwks.json', 'verb' => 'GET'],
	['name' => 'o_auth#authorize', 'url' => '/oauth/authorize', 'verb' => 'GET'],
	['name' => 'o_auth#consent', 'url' => '/oauth/authorize', 'verb' => 'POST'],
	['name' => 'o_auth#token', 'url' => '/oauth/token', 'verb' => 'POST'],
	['name' => 'review_notice#dismiss', 'url' => '/api/review-notices/{id}/dismiss', 'verb' => 'POST'],
	['name' => 'grant_fold#retry', 'url' => '/api/grant-fold/retry', 'verb' => 'POST'],
]];
