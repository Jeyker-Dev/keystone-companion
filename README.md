# Keystone Companion

Local companion CLI for [Keystone](https://github.com/Jeyker-Dev/funwork). Pairs your computer with your Keystone account, reports online presence, detected agent CLIs, and linked project IDs, answers `ping` connection tests, and runs Antigravity ACP agent runs inside isolated git worktrees.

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

Typical setup flow:

```sh
keystone-companion pair
keystone-companion link <project-id> /path/to/repo
keystone-companion service install
```

## Commands

### `pair`

Start a device-code pairing flow with your Keystone server:

```sh
keystone-companion pair
```

- Prints an 8-character code (`XXXX-XXXX`) and a prefilled approval link.
- Open the link while signed in to Keystone, verify your computer details, and click **Approve**.
- On Linux and macOS in an interactive terminal, prompts to install and start the per-user background service automatically when you log in (pass `--no-service` to skip).
- Override the server URL with `--server=https://your-keystone.example.com` or the `KEYSTONE_SERVER` environment variable.
- Refuses to overwrite an existing pairing unless `--force` is passed.

### `run`

Keep your computer online and answer jobs from Keystone:

```sh
keystone-companion run
```

- Sends a short-polling heartbeat every 15 seconds (or the interval returned by the server) with its version, detected agent CLIs, and linked project IDs (local paths are never sent).
- Claims pending jobs atomically, answers `ping` jobs, and executes `agent_run` jobs via `agy acp --disable-telemetry` inside isolated external git worktrees.
- Polls events, web command approval decisions, and cancellation signals every 2 seconds during active runs while continuing 15-second heartbeats.
- Retries transient network or server errors with bounded exponential backoff.
- Stops cleanly on `Ctrl+C` (`SIGINT`/`SIGTERM`, cancelling any active run) or if the device is revoked (`401`).

### `link`

Associate a Keystone project ID with a local git repository directory on this computer:

```sh
keystone-companion link <project-id> [path]
```

- Uses the current working directory if `path` is omitted.
- Validates that the directory exists and is inside a git work tree (`git rev-parse --is-inside-work-tree`), saving its canonical path locally in `config.json`.
- Only linked project IDs are sent to Keystone on heartbeats; local filesystem paths remain strictly local.

### `unlink`

Remove the local repository link for a Keystone project ID:

```sh
keystone-companion unlink <project-id>
```

### `service`

Run Keystone Companion as a per-user background service so it starts automatically when you log in (never requires root or `sudo`):

```sh
keystone-companion service install
keystone-companion service status
keystone-companion service uninstall
```

- **`service install`:** Requires the computer to be paired first. Captures your current `PATH` (so `agy`, `git`, and `php` resolve under the service manager) and `KEYSTONE_COMPANION_CONFIG_DIR` if set, then writes and starts the user service:
  - **Linux:** writes `$XDG_CONFIG_HOME/systemd/user/keystone-companion.service` (defaults to `~/.config/systemd/user/keystone-companion.service`) with `Restart=on-failure` and `RestartSec=10`, then runs `systemctl --user daemon-reload` and `systemctl --user enable --now keystone-companion.service`.
  - **macOS:** writes `~/Library/LaunchAgents/dev.keystone.companion.plist` (`RunAtLoad`, `KeepAlive`) and loads it via `launchctl bootstrap gui/<uid>`.
  - Re-running `service install` updates the unit/plist with the current executable path and restarts the service (useful after upgrading or moving the PHAR).
- **`service status`:** Prints whether the service is installed and running, along with the unit/plist path (exits `0` when running, non-zero otherwise).
- **`service uninstall`:** Stops and disables the user service and removes its unit/plist file (safe to run even if not installed).
- **Reading logs:**
  - **Linux:** `journalctl --user -u keystone-companion -f`
  - **macOS:** `tail -f ~/Library/Logs/keystone-companion/companion.out.log ~/Library/Logs/keystone-companion/companion.err.log`
- **Windows:** Running as a background service is supported on Linux (systemd) and macOS for now. On Windows, keep `keystone-companion run` open in a terminal instead.

### `status`

Show the configured server URL, pairing status, background service state, device and user identity (via `/api/companion/me`), linked projects (with local path existence checks), and detected agent CLIs:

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

## Storage and worktrees

Credentials (`server`, `token`, and local project `links`) are written atomically to `config.json` in your OS configuration directory (overridable via `KEYSTONE_COMPANION_CONFIG_DIR`):

- **Linux:** `$XDG_CONFIG_HOME/keystone-companion/config.json` (defaults to `~/.config/keystone-companion/config.json`)
- **macOS:** `~/Library/Application Support/keystone-companion/config.json`
- **Windows:** `%APPDATA%\keystone-companion\config.json`

On POSIX systems, the directory is created with `0700` permissions and `config.json` with `0600` permissions.

Agent run worktrees are created outside your linked repository checkout under your OS data directory (overridable via `KEYSTONE_COMPANION_DATA_DIR`):

- **Linux:** `$XDG_DATA_HOME/keystone-companion/worktrees/run-<id>` (defaults to `~/.local/share/keystone-companion/worktrees/run-<id>`)
- **macOS:** `~/Library/Application Support/keystone-companion/worktrees/run-<id>`
- **Windows:** `%LOCALAPPDATA%\keystone-companion\worktrees\run-<id>`

Each run checks out branch `keystone/run-<id>` in that isolated worktree, commits any modified files (`chore(keystone): agent run <id>`) on completion or cancellation, computes diff stats and unified diff against the base commit, and leaves the branch and worktree intact for manual review.

## What the companion runs

1. Checks `--version` (with a 3-second timeout, no shell interpolation) for a fixed allowlist of installed agent CLIs: `claude`, `codex`, `gemini`, and `antigravity`/`agy`.
2. Answers `ping` jobs with `{"pong": true, "companion_version": "..."}`.
3. Executes `agent_run` jobs for Antigravity by spawning `agy acp --disable-telemetry` in the run's isolated worktree, enforcing `session/set_mode` (`accept-edits`), streaming mapped `session/update` events with monotonically increasing sequences, relaying `session/request_permission` prompts to Keystone for web approval (300-second local rejection fallback), and honoring web cancellation requests (`session/cancel` with a 10-second grace timeout).

Any other job type or unsupported agent is rejected and reported as failed.

### Run finish contract

When an agent run ends, the companion posts `contract_version: 2` and `criteria_evidence` with the usual finish fields. `criteria_evidence` lists, per acceptance-criterion index, the evidence from the agent's final `keystone-criteria` JSON block that the run diff backs up: a changed file path or a test name added in the diff. Unverifiable self-reports are dropped. Each entry also has `declared_not_covered`, true when the agent wrote `"covered": false` for that criterion. A server that does not know version 2 ignores the extra fields.

## Development

```sh
composer install
./vendor/bin/pest
./vendor/bin/pint --test
php keystone-companion app:build keystone-companion --build-version=0.2.0
```
