#!/usr/bin/env bash
# A poll that couldn't compare any components is not a healthy no-op (#14813).
set -euo pipefail
out="${1:?Homeboy result required}"
if ! jq -e '(.data.results? | type) == "array"' "${out}" >/dev/null; then
  jq -r '"::error::Homeboy \(.command // "command") failed before producing per-component results: \(.summary // .diagnostics.message? // "No failure details provided")"' "${out}"
  exit 1
fi

# A deferred command resolved successfully and was attempted. Do not use
# summary.skipped here: Homeboy includes deferred results in that count.
read -r total skipped < <(jq -r '[(.data.results // []) | length, (map(select(.status == "skipped" or .status == "unavailable")) | length)] | @tsv' "${out}")
echo "Resolved ${total} component(s), ${skipped} skipped or unavailable (${out})."
if [ "${total}" -gt 0 ] && [ "${skipped}" -eq "${total}" ]; then
  echo "::error::Every component was skipped or unavailable — the poll resolved nothing (homeboy#14813)."
  jq -r '[(.data.results // [])[].warnings[]?][:5][]' "${out}"
  exit 1
fi

# Report persistent drift even if other components deployed successfully (#244).
structural="$(jq -r '
  (.data.results // [])[]
  | select(.status == "skipped" or .status == "unavailable")
  | select((.warnings // []) | join(" ") | test("missing extension|invalid_argument|local_path"; "i"))
  | "- " + .id + ": " + ((.warnings // []) | join("; "))
' "${out}")"
if [ -n "${structural}" ]; then
  echo "::error::Deploy configuration is incomplete for these components; they will drift until it is corrected (#244):"
  printf '%s\n' "${structural}"
  exit 1
fi
