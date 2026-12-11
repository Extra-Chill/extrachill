# Production toolchain deploy

Homeboy polls wp-coding-agents alongside the external plugins. The toolchain
is last in `extrachill-site`: `--outdated` preserves attachment order among
components ready to apply, and the workflow deploys monorepo plugins first.
Homeboy compares `/opt/wp-coding-agents/VERSION` with the GitHub release and
runs `sudo -n /usr/local/sbin/wp-coding-agents-upgrade start --wait` as `deploy`.
`--dry-run` and `--check` never invoke the wrapper.

The wrapper applies reviewed `origin/main` (including pinned Roadie and
Homeboy), not a caller-selected tag. An installed version at least as new as
the target passes verification. Exit 75 reports a non-failing deferral; the
next poll retries if the host is still behind. Successful upgrades contribute
their changes to the shared Discord deployment log.

[`host.conf`](host.conf) remains the reviewed host configuration. The upgrader
reads it from merged `main` through a root-owned mirror. It controls host
opt-ins, including the narrowly scoped `SELF_UPGRADE_USERS=deploy` sudo grant.
Changes take effect on the next self-upgrade.
