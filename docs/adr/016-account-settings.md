# ADR 016: Owner account settings

## Context

The newsroom owner account was created only by `bin/setup-owner.php` or staging setup. Nothing in the app could change the username or password after that.

## Decision

- `/admin/account` in the System menu shows the current username and a form that requires the current password.
- The owner can set a new username, a new password with confirmation, or both. Username rules match owner setup: trimmed, 1–80 characters, no control characters. The password must meet `security.password_min`. Passwords are hashed with the same algorithm `AuthService::createOwner()` uses.
- A username already stored on another user row is rejected.
- The POST uses the existing CSRF check. Failed current-password attempts are recorded in `login_attempts` and share the login rate limit.
- Success writes `account.updated` with no password values, keeps the current session, and revokes every other session for that user.
- There is no in-app forgotten-password flow. Setup still creates an owner only when none exists.

## Consequences

- Changing the account does not sign the owner out of the browser that made the change.
- Other devices must sign in again with the new details.
