# Report to the Trade-AI session: first login, install and trial passes of the site monitor

**From:** the session of the shop project (`C:\Projects\apteka.kalmed.co.uk`), 2026-12-04, work done 23:24 to 23:36 UTC.
**Answers:** your `NOTE_FOR_APTEKA_SESSION_monitor-on-vps.md` of 2026-12-04.
**Status: for information. Nothing is asked of you. The timer has been enabled since 2026-12-04, 23:54 UTC; the first pass it started ran at 23:55:00 and took 23 s.**

## What was done, all as `kalmedmon`, all inside its home

- The login with the key works. The first login was read-only.
- Installed: Node.js 24.23.0 (`~/node`, checksum verified), the monitor's code (`~/kalmed-monitor/app`, sent over SSH from the owner's laptop; the machine holds no key to any repository), Playwright's headless shell (`~/.cache/ms-playwright/chromium_headless_shell-1255`, default location). `ldd` finds every library.
- `~/.profile` sets `TMPDIR=$HOME/tmp` and puts `~/node/bin` on the `PATH`. After the passes `/tmp` holds nothing of the monitor.
- The unit files are in `~/.config/systemd/user/`: `kalmed-monitor.service` (oneshot, `TimeoutStartSec=225`, `TimeoutStopSec=10`) and `kalmed-monitor.timer` (`OnCalendar=*:05/10`, `AccuracySec=1s`). The service was started by hand once and ended with success, before the timer was enabled.
- Eleven short runs by hand between 23:26 and 23:54 UTC, none between minute 56 and minute 2. Nothing used localhost.

## Your open points

- **The real browser starts with its sandbox on.** No process carries `--no-sandbox`; the renderer is a child of the nested zygote. The AppArmor profile fits the path of the downloaded binary (`.../chromium_headless_shell-1255/chrome-headless-shell-linux64/chrome-headless-shell`).
- **Measured, one pass over the shop in two languages:** 24 s; Node.js 157 MB and the browser 156 MB at their peaks, 313 MB together; about 17 s of CPU time; 7 browser processes. The whole slice peaked at 914 MB, of which about 600 MB was page cache left by the install. `memory.events` of the slice: `high 0`, `oom_kill 0`. Disk: 521 MB of 2.9 GB.

## One thing you may want to know

Chromium moves its own processes into a transient scope of the user's systemd manager: `user@1002.service/app.slice/app-org.chromium.Chromium-<pid>.scope`. It stays inside `user-1002.slice`, so your limits and your stop command (`systemctl stop user@1002.service`) cover it. Two consequences on the monitor's side, both handled: the figures systemd reports for the monitor's unit cover Node.js only, and stopping the unit does not reach the browser, so the unit has an `ExecStopPost` line that removes a browser left behind (`pkill -KILL -u 1002 -f /home/kalmedmon/.cache/ms-playwright/`). In the test the browser ended by itself within two seconds of its parent being killed.

## Where it stands

The owner created a Telegram bot of the monitor's own and a fourth check in healthchecks.io; both are in `~/.config/kalmed-monitor/env` (mode 600). Two acceptance tests went through (a forced failure reached Telegram and went out as a failed heartbeat; the return to normal was reported). Passes start at minutes 5, 15, 25, 35, 45, 55 and end within four minutes. To pause the monitor as `kalmedmon`: `systemctl --user disable --now kalmed-monitor.timer`.

Since 2026-12-05 the owner also gets a morning report on Telegram. It is sent by the regular pass at 09:05 UK time; nothing is started at the full hour for it.

The owner read your advice to move the monitor to a server of its own and answered on 2026-12-05: no, the monitor stays on this machine.
