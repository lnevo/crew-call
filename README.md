# Crew Call

Crew Call coordinates the people at a model railroad operating session: the host sets a date, guests answer through a link and pick the jobs they would like, and the host assigns jobs and sees whether there is enough crew to run. It keeps a contact list in groups, with an optional public sign-up page.

It is a white-box app: a layout adds an **overlay** (its jobs, texts and look) and runs it on its own web host. Static pages, one PHP file and SQLite: it runs on ordinary shared hosting.

## What it does (release 1)

- **Sessions:** number, date, doors, briefing, trains and end times, seats, minimum crew, jobs offered, the story for the invitation, and a state (draft, open, closed, cancelled).
- **Answers:** one link per session that cannot be guessed. A guest gives name and email, answers yes, maybe or no, picks up to two jobs, at the layout or remote, and gets a calendar file. Only the browser that answered can change the answer; the host can record answers given by phone.
- **Who else is coming:** a guest who answered yes sees the first names of the other confirmed crew on their answer page, and nothing more (no surnames, emails, notes or jobs). The `crew` action (POST, rate-limited) takes the session link token plus the guest's email and edit key, the same proof an answer change needs. Anyone whose own answer is not yes, or whose key is wrong, gets 403 and no names.
- **Roster:** counts against the minimum crew, the required jobs still open, a job column, a CSV export, and the invitation text filled in, ready to paste into the host's own mail.
- **Contacts and groups:** add, edit and delete contacts, put them in groups, copy a group's addresses for BCC. Anyone who signs up or answers a link joins the default group.
- **Sign-up:** a public page the host opens or closes. It has a honeypot and a per-address rate limit.

The server sends no mail, and nothing in it stores a host's home address: the host mails those details to confirmed crew.

## Layout

```
public/          served files: pages, app.js, app.css, api.php (the only PHP), default config.json and theme files
lib/             PHP code, kept outside the docroot
bin/crewcall.php command line: set-password, init
tools/           assemble.sh (public/ plus an overlay), serve.sh (local run, PHP in a container)
tests/           php tests/api_test.php, php tests/seed_test.php
```

## An overlay

A folder with:

- `config.json`: `name`, `timezone`, `default_group`, `remote_admin_url` (optional link shown for remote jobs), `jobs` (`id`, `label`, `sheet` link, `required`, `remote_ok`, `needs_vpn`) and `texts` (`signup_intro`, `signup_closed`, `rsvp_intro`, `session_title`, `story`, `invite_subject`, `invite_body`). The invitation placeholders are `{title} {number} {date} {date_long} {doors} {briefing} {trains} {end_time} {story} {rsvp_link}`.
- `theme.css`: set the `--cc-*` variables on `.cc` (see `public/app.css`) and import the site's CSS.
- `theme.js`: optional; fill `[data-cc-header]` and `[data-cc-footer]` with the site's own header and footer.

`tools/assemble.sh OUT OVERLAY` lays the overlay over `public/` into `OUT`, the folder a host serves.

## Run it locally

The app needs only PHP 8 with SQLite. `serve.sh` runs it in a `php:8.3-cli` container, for a machine without PHP; it is a convenience, not part of the app.

```bash
tools/serve.sh --overlay path/to/overlay [--site path/to/static/site] [--mount /sessions] [--port 8090] [--data DIR]
docker exec -it crew-call-dev php /app/bin/crewcall.php set-password
```

Then open `http://localhost:8090/sessions/admin/`. `--site` serves the layout's static site around the app, so the theme can load its CSS and nav. `--data` is the private folder for the database and the password hash (default `~/.local/share/crew-call/default`); keep it outside any repository. `tools/serve.sh --stop` stops it. A restart logs the admin out.

## On a web host

- Serve the assembled folder; PHP only for its `api.php`.
- Set `CREWCALL_HOME` (the folder holding `lib/`) and `CREWCALL_DATA` (a private folder outside the docroot) for PHP, and `CREWCALL_LAYOUT` to the served `config.json` if it is not at the default path.
- Run `php bin/crewcall.php set-password` there.
- Over HTTPS the admin cookie is `Secure`, `HttpOnly` and `SameSite=Strict`. Every admin write must be a POST and carry a CSRF token; only the read-only admin actions accept GET.
- PHP login sessions are kept in `sessions/` inside `CREWCALL_DATA` (created 0700), not the shared system temp folder. If the session cannot be saved, login fails with a 500 instead of reporting success. The database and `config.php` are created owner-only, and the database runs in WAL mode.

## Sign-in through a reverse proxy (header mode)

By default the admin signs in with the password. If the admin pages sit behind a reverse proxy that already signs people in (for example oauth2-proxy with a passkey), Crew Call can trust the proxy's user header instead. Add an `admin_auth` array to the private `config.php` in `CREWCALL_DATA` (next to `admin_password_hash`; `set-password` keeps it):

```php
'admin_auth' => [
    'mode' => 'header',                      // 'password' (default) or 'header'
    'user_header' => 'X-Forwarded-User',     // header carrying the signed-in user (default)
    'groups_header' => 'X-Forwarded-Groups', // optional: comma-separated groups
    'required_group' => 'crew-admins',       // optional: this group must be listed
    'trusted_proxies' => ['127.0.0.1', '::1'], // default; REMOTE_ADDR must be one of these (empty list: skip this check)
    'secret_header' => 'X-Proxy-Secret',     // optional: header the proxy sets ...
    'secret' => 'long random string',        // ... and the value it must carry (compared with hash_equals)
    'sign_out_url' => '/oauth2/sign_out',    // where the admin page's Log out button goes
],
```

Rules:

- Only `mode` is needed to switch; every other key has the default shown (`groups_header`, `required_group`, `secret_header`, `secret` and `sign_out_url` default to empty).
- The user header is accepted only when every configured check passes: the request comes from a trusted address (when `trusted_proxies` is not empty) and carries the secret (when `secret` is set). With neither check configured, nothing is accepted.
- The proxy must overwrite these headers on every request, so a client cannot send its own. A `trusted_proxies` address is the proxy as PHP sees it (`REMOTE_ADDR`); if the web server sits between, use the secret header instead.
- Set `required_group` unless every user the proxy lets through should be a Crew Call admin; without it any non-empty user header is admin.
- The default loopback trust is only safe when clients cannot reach PHP except through the proxy. If a web server on the same host forwards to PHP, every request arrives from `127.0.0.1`: set a `secret` (and `'trusted_proxies' => []`) and have that web server overwrite the user and secret headers.
- A `trusted_proxies` value that is not a list makes header mode accept nothing.
- In header mode the password `login` action is refused, a request without a trusted user is not admin, and every write still needs the CSRF token (`whoami` returns it for the signed-in admin).
- The admin page's Log out button goes to `sign_out_url` instead of ending a password session.

## Tests

CI (`.github/workflows/check.yml`) runs both test files and PHPStan at level 5 (`phpstan.neon`) on every pull request and push to main. Locally:

```bash
docker run --rm -v "$PWD":/app -w /app ghcr.io/phpstan/phpstan:2 analyse
```

```bash
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/api_test.php
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php tests/seed_test.php
```

## Licence

MIT, see `LICENSE`.
