# Password reset and offline recovery

This document covers the staff credential recovery paths added in T11. The
project is development-only, so the schema uses a normal `migrate` reset; there
is no production upgrade path to preserve.

## Online paths

| Who | Route | Behaviour |
|---|---|---|
| Cashier | `GET/POST /kasir/lupa-sandi` | Requests a reset link. Always shows the same generic message. |
| Cashier | `GET /kasir/reset-sandi/{token}` | Password form for the emailed token. |
| Admin | `GET /admin/password-reset/request` | Filament `->passwordReset()` page. Unknown accounts get the same generic success notice. |
| Admin | `GET /admin/password-reset/reset` | Filament reset form. |

Both paths use Laravel's password broker (`config/auth.php` → `passwords.users`):

- `password_reset_tokens` stores only the broker's hash, never the plaintext token.
- `expire = 60` minutes.
- The broker deletes the token after a successful reset, so a token is single-use.
- The `PasswordReset` event invalidates the user's sessions and clears
  `must_change_password` because the user chose the new password themselves.

Cashier reset notifications are `App\Notifications\CashierPasswordReset`, which
implements `ShouldQueue`. On VPS the queue worker sends it; on Vercel/Android
(`queue=false`) `PasswordResetService::deliver()` calls `notifyNow()` so no job
is dispatched. Filament's own reset notification is also queued. The request
endpoints are rate-limited by identity (named limiter: normalized email for
password recovery/reset, Filament Livewire limiter for the panel), and both
ignore whether the email exists. A mail failure still records the audit row and
returns the same generic response (no 500).

## Offline paths

### Admin-initiated reset

On **Admin → Akun Staff**, each row has:

- **Reset Kata Sandi** – generates a temporary password, sets
  `must_change_password`, deletes old reset tokens, and invalidates all sessions.
  The password is shown once in the notification; it is never stored in plaintext.
- **Kode Pemulihan** – regenerates one-time recovery codes. Old codes stop
  working immediately. The codes are shown once; only bcrypt hashes are stored.

### Console recovery

```bash
# Only runs from the CLI in local/testing.
php artisan admin:recover admin@example.com

# Regenerate one-time recovery codes for an admin or cashier.
php artisan recovery-codes:generate kasir@example.com --count=8
```

`admin:recover` refuses to run when the process is not a console process or when
`APP_ENV` is not `local`/`testing`. It sets a temporary password, forces a change
on next login, and prints the password once.

### Recovery-code login

Cashiers can sign in at `GET /kasir/pemulihan` with email + one recovery code.
Each code is consumed atomically, so two simultaneous logins cannot reuse it.
A successful recovery login sets `must_change_password` and redirects the cashier
to `/ubah-sandi`.

## Must-change enforcement

`users.must_change_password` is enforced by `EnsurePasswordChanged`:

- cashier routes (`kasir/*`);
- the Filament admin panel (`authMiddleware`);
- the shared `/ubah-sandi` page accepts both `web` and `admin` guards.

The user can only reach `/ubah-sandi` (or log out) until the flag is cleared.
Changing the password rotates the remember token, deletes old reset tokens, and
invalidates the user's other sessions.

## VPS / Vercel mail and queue

`MAIL_MAILER=log` is fine for LAN/offline use because those deployments use the
admin reset action or recovery codes. An internet-facing deployment needs a
real mailer; only VPS has a queue worker (`vercel.queue=false` on Vercel):

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_SCHEME=tls
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-reply@example.com
MAIL_FROM_NAME=MinePOS
QUEUE_CONNECTION=database
```

On VPS run `php artisan queue:work --tries=1` (or the compose worker service).
On Vercel, `PasswordResetService::deliver()` uses `notifyNow()` because
`vercel.queue=false`; no job is queued, and a transport failure is logged with
the recipient redacted while the user still receives the generic response. Do
not switch to SMTP without also configuring SPF/DKIM and HTTPS, since reset
links contain bearer tokens.

## Audit logging

Credential events are written with structured fields through
`App\Services\Auth\AuthAuditLogger`:

- `auth.password.reset_link_sent`
- `auth.password.reset_completed`
- `auth.password.temporary_reset`
- `auth.password.changed`
- `auth.recovery_codes.generated`
- `auth.recovery_codes.redeemed`

No plaintext password, reset token, or recovery code is logged.

## Residual limitations

- The React cashier login page has no "forgot password" link yet; the Blade
  routes exist but must be reached directly.
- Admin recovery-code login is not available from the Filament login page.
  Admins use the panel reset page or `admin:recover`.
- Direct password edits in the Filament user edit form do not set
  `must_change_password`; use the **Reset Kata Sandi** action for that guarantee.
