---
journey: user-deletion
plugin: wpmediaverse
priority: critical
roles: [administrator, subscriber]
covers: [MV-PRV-005, MV-PRV-006, MV-PRV-007, user-deletion-reassign, media-only-reassignment-choice, self-service-account-deletion]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "dev-auto-login mu-plugin installed"
  - "wp-admin Users > Delete access"
  - "Member A (has media, some in a shared team-drive context if Pro Documents is active), Member B (successor)"
  - "A test member account with a known real password, for self-service deletion"
estimated_runtime_minutes: 8
---

# WordPress core's own user-delete screen correctly reassigns MediaVerse content, media-only members still get the reassignment choice, and members can delete their own account safely

## Setup

- Member A: owns several media items.
- Member B: the reassignment successor.
- Member D: a fresh test account with a real (non-SSO) password, for the self-service deletion step.

## Steps

### 1. "Attribute all content to" still deletes the member's media (MV-PRV-005)
- **Action**: as an admin, wp-admin → Users → All Users → Delete Member A, choosing "Attribute all content to" → Member B; run the background jobs.
- **Expect**: Member A's photos, albums and collections are deleted, not handed to Member B (owner decision 2026-12-29); a Space (team drive) document goes to its Space; Member A's WordPress posts and pages go to Member B; messages Member A sent stay, from "Deleted account".
- **Action**: repeat with "Delete all content" for a heavy account.
- **Expect**: the same result, deleted in background pages, never one giant query.

### 2. Member self-service account deletion (MV-PRV-007)
- **Action**: as Member D, `GET /wp-json/mvs/v1/me/deletion` to check current status.
- **Expect**: no pending deletion.
- **Action**: `DELETE /mvs/v1/me/deletion` with the WRONG account password.
- **Expect**: refused with `mvs_invalid_password` — a specific, clear error, not a generic failure.
- **Action**: repeat with the CORRECT password.
- **Expect**: succeeds; `GET /me/deletion` now shows a pending deletion with a grace-period end date (`mvs_account_deletion_grace_days` filter, default value — read it rather than assuming a number). The account is suspended (browsable-only) during the wait.
- **Action**: BEFORE the request, note an Application Password issued to Member D and confirm it works (e.g. a simple authenticated GET). Immediately AFTER the deletion request, retry using that same Application Password.
- **Expect**: it no longer works — every Application Password and active session is revoked IMMEDIATELY on request, even though the account is not yet deleted (defends against a stolen-session deletion continuing to be usable).
- **Action**: before the grace period ends, sign in as Member D with the real password and cancel the pending deletion.
- **Expect**: the account returns to normal — no longer suspended, deletion no longer pending.
- **Action**: repeat the full flow (request deletion, do NOT cancel) with a `mvs_account_deletion_grace_days` filter forcing 0 days (owner-configured immediate deletion).
- **Expect**: deletion executes with NO waiting window.
- **Action**: request deletion again with a normal grace period, let it become due, then run/simulate the cron sweep (`AccountDeletionService::process_due()`).
- **Expect**: the account whose grace period has expired IS processed by the sweep.
- **Action**: request deletion, cancel it in time, THEN run the same cron sweep.
- **Expect**: the cancelled account is correctly EXCLUDED from the sweep — not accidentally caught by a race between cancellation and the cron run.

## Pass criteria

ALL of the following hold:
1. Deleting a member, with or without "Attribute all content to", deletes their photos, albums and collections in background pages; Space documents go to their Space.
2. Self-service deletion requires the real account password (specific error on mismatch), enters a grace period (or deletes immediately at 0 days), revokes every Application Password/session immediately on request, can be cancelled with the real password before the window closes, and the cron sweep processes only genuinely-due, non-cancelled accounts.

## Fail diagnostics

| Symptom | Likely cause | File to inspect |
|---|---|---|
| An album or collection ends up owned by the chosen member | not set aside on `delete_user` before core reassigns | `includes/Services/AccountDeletionService.php::set_aside_albums()` |
| Wrong password on self-deletion returns a generic error | specific `mvs_invalid_password` code dropped | `includes/Services/AccountDeletionService.php::request()` |
| An Application Password still works right after a deletion request | credential/session revocation not immediate | `includes/Services/AccountDeletionService.php::request()` |
| Cancelled account still gets deleted by the cron sweep | `process_due()` query not excluding cancelled/updated records, or a race on the status field | `includes/Services/AccountDeletionService.php::process_due()` |
