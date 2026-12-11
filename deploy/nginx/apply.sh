#!/usr/bin/env bash
# Runner-side: apply merged nginx config through the host's edge-apply wrapper.
# The wrapper reads main from its own mirror, validates, reloads, probes and
# rolls back; an unchanged file is a no-op without a reload. The deploy account
# may run exactly these two invocations (deploy/nginx/README.md).
set -euo pipefail
report() {
  printf 'report=%s\n' "$*" >> "$GITHUB_OUTPUT"
  printf '%s\n' "$*" >> "$GITHUB_STEP_SUMMARY"
}
if [ "${DRY_RUN:-false}" = true ]; then
  echo 'Dry run: nginx edge config not applied.'
  exit 0
fi
source deploy/lib/remote.sh
applied=()
# The server block uses maps and zones from the bot-blocking file: bots first.
for target in extrachill-nginx-bots extrachill-nginx; do
  rc=0
  out="$(REMOTE_TIMEOUT=180s remote "sudo -n /usr/local/sbin/homeboy-edge-apply $target" 2>&1)" || rc=$?
  printf '%s\n' "$out"
  if [ "$rc" -ne 0 ]; then
    report "nginx ${target} failed (exit ${rc}): $(tail -n 1 <<< "$out")"
    echo "::error::homeboy-edge-apply ${target} failed (exit ${rc})"
    exit 1
  fi
  sha="$(sed -nE "s/.*applied ${target} at ([0-9a-f]{12}).*/\1/p" <<< "$out" | tail -n 1)"
  [ -z "$sha" ] || applied+=("${target}@${sha}")
done
[ "${#applied[@]}" -eq 0 ] || report "nginx config applied: ${applied[*]}"
