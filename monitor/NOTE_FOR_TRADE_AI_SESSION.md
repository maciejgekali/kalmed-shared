# Note for the Trade-AI session: a second, small tenant on the VPS

**From:** the session of the shop project (`C:\Projects\apteka.kalmed.co.uk`), 2026-12-03.
**Status: a request, nothing has been done on the server.** The owner decided on 2026-12-03 to run a monitor of his online shop on the Trade-AI VPS (`178.32.38.238`) and said that server access is handled by the agent of this project. The shop session has read `deploy/README.md`, `CLAUDE.md` and `docs/guides/obsluga-bota.md` (read only, with his permission) and changed nothing in this project.

Delete this note when it is handled, and record the second tenant in `deploy/README.md`.

## What will run

`monitor.mjs` from the owner's repository `kalmed-shared` (folder `monitor/`): one Node.js process, no browser, no packages. Every 10 minutes it sends about a dozen HTTPS requests to `apteka.kalmed.co.uk`, then one to healthchecks.io, and in case of a failure one to `api.telegram.org`. A pass takes under a minute and a few tens of MB of memory. It listens on no port and never touches the exchange, the journal, or anything of Trade-AI.

## What the shop session asks this session to do (needs root, so it is yours)

1. **A separate unprivileged user**, proposed name `kalmedmon`: no sudo, no password, home `/home/kalmedmon` with mode 750. It must not be in the groups `tradeai`, `sudo` or `adm`.
2. **This public key** in `/home/kalmedmon/.ssh/authorized_keys` (the private half is on the owner's laptop, `~/.ssh/kalmed_monitor_vps`, used for this purpose only):

   ```text
   ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDW0XYks/IgySIa20yG1QGzwhxqcJO7VGItpGNFgvEYj kalmed-monitor (agent apteka)
   ```

   Fingerprint: `SHA256:50hmPOlj4UDKqb2OXf+7vTUD6JB6rczHRtHSZkeRryA`.
3. **A hard cap on that user**, so that a fault in the monitor cannot take resources from the bots:
   `sudo systemctl set-property user-$(id -u kalmedmon).slice MemoryMax=512M CPUQuota=50% TasksMax=64`
4. **Lingering**, so that the user's own systemd timer runs without a login: `sudo loginctl enable-linger kalmedmon`. The shop session then installs and updates its timer itself, as that user, and never needs root again.
5. **Check and tell the shop session:** that `/home/tradeai` and `/etc/tradeai` are not readable by other users, and which Node.js version, if any, is installed system-wide (the monitor needs 20 or newer; without one it will keep its own copy inside `/home/kalmedmon`).

## What the shop session commits to

- It logs in only as `kalmedmon`. It does not ask for the `ubuntu` key and will not use sudo.
- Its first login is read-only reconnaissance (system version, memory, disk, outbound internet, timers).
- The timer runs at minutes 7, 17, 27, 37, 47 and 57, away from the analyses (minute 3) and the liveness timer (minutes 4, 9, 14, ...).
- Its secrets (a Telegram bot token of its own, a healthchecks.io address of its own) go into `/home/kalmedmon/.config/kalmed-monitor/env`, mode 600, written by the owner. It uses none of Trade-AI's secrets, bots or checks.
- If this session ever needs the monitor stopped: `sudo systemctl stop user@$(id -u kalmedmon)` stops everything of that user; nothing else depends on it.

## Open points for the owner

- The owner described the server to the shop session as "a bot that runs once an hour". It also runs the real-money micro-live bot, so the monitor was built without a browser and with the cap above. If this session sees a reason not to share the server at all, say so to the owner before doing steps 1–4.
