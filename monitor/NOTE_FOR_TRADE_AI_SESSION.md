# Instruction for the Trade-AI session: a second tenant on the VPS (site monitor with a real browser)

**From:** the session of the shop project (`C:\Projects\apteka.kalmed.co.uk`), 2026-12-04.
**This replaces the note of 2026-12-03** that lay in this project under the same file name (a small monitor without a browser, 512 MB cap). The owner changed the requirements on 2026-12-04; if you read the earlier text, ignore it.
**Status: a request. Nothing has been done on the server by the shop session, and it has no access to it.**

## What the owner decided (2026-12-04)

1. The monitor runs on the Trade-AI VPS (`178.32.38.238`), next to the bots.
2. It uses a **real browser**, not plain HTTP requests.
3. It watches two sites, `apteka.kalmed.co.uk` and `kalmed.co.uk`, and more can be added later.
4. Its code lives in the owner's repository `kalmed-shared` (folder `monitor/`), so other projects can develop and fix it.
5. **This session audits the risk to what already runs on the VPS, then makes the server changes** needed for the two to coexist without disturbing the current work. After that the owner returns to the shop session and gives it SSH access.

The trading bots come first. If the audit shows that sharing the VPS puts the real-money bot at risk in a way the limits below cannot contain, **stop, change nothing, and tell the owner**. A separate small server for the monitor is then the alternative.

## What will run

- One Node.js program (Node 20 or newer) that drives headless Chromium through Playwright. It installs and runs entirely inside the home of its own unprivileged user.
- A systemd **user** timer starts it every 10 minutes. One pass visits the sites one after another, with one browser at a time, then exits. Nothing stays running between passes.
- In each pass the browser acts as an anonymous customer: product page, add to cart, mini-cart, cart, checkout page, in Polish and in English. It never places an order, never logs in, and never submits a form other than adding a product to the cart.
- The browser loads only the monitored site itself. Requests to every other host (analytics, ads, fonts, embeds) are blocked by the program, so no third-party script runs on the VPS.
- Outbound connections, HTTPS only: the monitored sites, `api.telegram.org` (alerts), `hc-ping.com` (liveness signal). At install and update time also `registry.npmjs.org`, `nodejs.org` and the Playwright download host. It listens on no port.
- It never touches the exchange, the journal, or any file, service, secret, bot or check of Trade-AI.

## Measured footprint

Measured on 2026-12-04 on the owner's laptop (Windows, Playwright 1.65, Chromium headless shell) against the local copy of the shop, one site in two languages:

| What | Measured |
|---|---|
| Duration of the pass | 19.5 s |
| Browser, peak memory (working set, all its processes) | 378 MB |
| Node.js process, peak memory | 121 MB |
| Browser processes at once | 4 |
| Browser CPU time | 5.3 s |
| Browser on disk (headless shell only) | 287 MB |

**Not measured:** the same on Linux, on this VPS, over the real network, or with two sites. The shop session expects a pass over two sites to take one to two minutes there and to stay under about 600 MB, because the sites are visited one after another. That is an expectation, not a measurement; the first runs on the VPS will be measured and reported before the timer is enabled.

## What the shop session asks this session to do

### 1. Audit first (read-only)

Please answer these before changing anything, and write the answers into the reply note (see the end):

- Free memory and CPU headroom at the busiest moments of the current services. Is there room for a 1 GB, one-core burst of up to four minutes, every 10 minutes?
- Which minutes of the hour must stay free of extra load (analyses, order placement, the liveness timer). The shop session proposed minutes 7, 17, 27, 37, 47, 57; with a pass of up to two minutes that now overlaps minute 9 of the liveness timer. Please name the offset that suits the bots.
- What happens to the bots if the monitor hits its memory cap, fills its disk quota, or saturates its CPU quota. The intent is that only the monitor suffers.
- Whether installing the system libraries Chromium needs would upgrade or replace any package the bots depend on (see step 5).
- Whether `/home/tradeai` and `/etc/tradeai` are unreadable for other users, and whether anything else on the machine is world-readable that should not be.
- Free disk space, and whether a second tenant changes anything for the backups or the monitoring of the VPS.

### 2. A separate unprivileged user

Proposed name `kalmedmon`: no sudo, no password, home `/home/kalmedmon` with mode 750, not in the groups `tradeai`, `sudo`, `adm` or `docker`.

### 3. This public key in `/home/kalmedmon/.ssh/authorized_keys`

The private half is on the owner's laptop (`~/.ssh/kalmed_monitor_vps`) and is used for this purpose only.

```text
ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDW0XYks/IgySIa20yG1QGzwhxqcJO7VGItpGNFgvEYj kalmed-monitor (agent apteka)
```

Fingerprint: `SHA256:50hmPOlj4UDKqb2OXf+7vTUD6JB6rczHRtHSZkeRryA`.

### 4. Hard limits on that user

So that a fault in the monitor, or a runaway browser, cannot take resources from the bots. Proposed values, about twice the measured need; **adjust them to what the audit shows and report the values you set**:

```text
sudo systemctl set-property user-$(id -u kalmedmon).slice \
  MemoryMax=1G MemoryHigh=800M MemorySwapMax=0 \
  CPUQuota=100% CPUWeight=20 IOWeight=20 TasksMax=256
```

- `CPUQuota=100%` is one of the four cores. `CPUWeight=20` and `IOWeight=20` make the monitor yield to everything else when the machine is busy.
- A disk limit for `/home/kalmedmon` of about 2 GB, if the file system allows quotas. If it does not, say so; the program caps its own logs and failure screenshots (planned: 200 MB) and the shop session will report disk use.
- The monitor's own unit will additionally set a timeout of four minutes per pass and a raised OOM score, so the kernel picks it first.

### 5. System libraries for Chromium (the only change outside the new user)

Headless Chromium needs shared libraries that a server image usually lacks (NSS, ATK, GBM, fonts and similar). Playwright prints the exact list for this system without installing anything:

```text
npx --yes playwright@1.65 install-deps --dry-run chromium
```

Please review that list with `apt-get -s install …` before installing, and check that nothing the bots use gets upgraded or removed. If the list touches the bots' dependencies, or you prefer not to add packages to the host at all, choose another way to isolate the browser (for example a rootless container owned by `kalmedmon`) and describe what the shop session must do differently. Membership of the `docker` group is not acceptable, since it equals root.

Note for the audit: Playwright starts Chromium without its own sandbox by default. The shop session accepts that because the browser loads only the owner's two sites, with all other hosts blocked, as a user with no privileges. If you want the Chromium sandbox on, Ubuntu 24.04 needs an AppArmor profile for it; say so and it will be added to the plan.

### 6. Lingering

`sudo loginctl enable-linger kalmedmon`, so that the user's timer runs without a login. From then on the shop session installs and updates everything itself as that user and never needs root.

### 7. Node.js

Tell the shop session which Node.js version, if any, is installed system-wide. If it is older than 20 or absent, do nothing: the monitor will keep its own copy inside `/home/kalmedmon`.

### 8. Record the tenant

Add the second tenant to `deploy/README.md` (user, limits, timer minutes, how to stop it), and delete this note when it is handled.

## What the shop session commits to

- It logs in only as `kalmedmon`. It does not ask for the `ubuntu` key and will not use sudo.
- Its first login is read-only reconnaissance. The first passes are run by hand and measured (duration, peak memory, CPU) and the numbers are given to the owner before the timer is enabled.
- The timer runs only in the minutes this session names.
- Its secrets (a Telegram bot token of its own, a healthchecks.io address of its own) go into `/home/kalmedmon/.config/kalmed-monitor/env`, mode 600, written by the owner. It uses none of Trade-AI's secrets, bots or checks.
- To stop everything of the monitor at any time, without asking: `sudo systemctl stop user@$(id -u kalmedmon)`. Nothing else depends on it.

## How to reply

Leave the answers in the root of this project as `NOTE_FOR_APTEKA_SESSION_monitor-on-vps.md`: the audit findings, what was changed on the server, the limits that were set, the minutes for the timer, the Node.js version, and anything the shop session must do differently. The owner will point the shop session to it.
