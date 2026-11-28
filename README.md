# Keystone Companion

Local companion CLI for [Keystone](https://github.com/Jeyker-Dev/funwork). Pairs your computer with your Keystone account, reports online presence and detected agent CLIs, and answers `ping` connection tests.

Distributed as a single self-contained PHAR requiring PHP 8.4+.

## Install

Download the latest PHAR from GitHub Releases:

```sh
mkdir -p ~/.local/bin
curl -fsSL https://github.com/Jeyker-Dev/keystone-companion/releases/latest/download/keystone-companion -o ~/.local/bin/keystone-companion
chmod +x ~/.local/bin/keystone-companion
```

Make sure `~/.local/bin` is in your `PATH`, then verify:

```sh
keystone-companion --version
```

## Commands

### `pair`

Start a device-code pairing flow with your Keystone server:

```sh
keystone-companion pair
```

- Prints an 8-character code (`XXXX-XXXX`) and a prefilled approval link.
- Open the link while signed in to Keystone, verify your computer details, and click **Approve**.
- Override the server URL with `--server=https://your-keystone.example.com` or the `KEYSTONE_SERVER` environment variable.
- Refuses to overwrite an existing pairing unless `--force` is passed.

### `run`

Keep your computer online and answer jobs from Keystone:

```sh
keystone-companion run
```

- Sends a short-polling heartbeat every 15 seconds (or the interval returned by the server) with its version and detected agent CLIs.
- Claims pending jobs atomically, answers `ping` jobs, and reports any unsupported job type as failed.
- Retries transient network or server errors with bounded exponential backoff.
- Stops cleanly on `Ctrl+C` (`SIGINT`/`SIGTERM`) or if the device is revoked (`401`).

### `status`

Show the configured server URL, pairing status, device and user identity (via `/api/companion/me`), and detected agent CLIs:

```sh
keystone-companion status
```

The device token is never printed.

### `unpair`

Remove the local credentials file from this computer:

```sh
keystone-companion unpair
```

To immediately invalidate the device token on the server as well, revoke the computer in Keystone under **Settings → Integrations**.

## Token storage

Credentials (`server` and `token`) are written atomically to `config.json` in your OS configuration directory:

- **Linux:** `$XDG_CONFIG_HOME/keystone-companion/config.json` (defaults to `~/.config/keystone-companion/config.json`)
- **macOS:** `~/Library/Application Support/keystone-companion/config.json`
- **Windows:** `%APPDATA%\keystone-companion\config.json`

On POSIX systems, the directory is created with `0700` permissions and `config.json` with `0600` permissions.

## What the companion runs in F1

In F1 (channel milestone), the companion only:

1. Checks `--version` (with a 3-second timeout, no shell interpolation) for a fixed allowlist of installed agent CLIs: `claude`, `codex`, `gemini`, and `antigravity`/`agy`.
2. Answers `ping` jobs with `{"pong": true, "companion_version": "..."}`.

Any other job type is immediately rejected and reported as failed (`Unsupported job type`). No arbitrary commands or agent runs are executed in F1.

## Development

```sh
composer install
./vendor/bin/pest
./vendor/bin/pint --test
php keystone-companion app:build keystone-companion --build-version=0.1.0
```
