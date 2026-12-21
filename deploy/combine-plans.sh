#!/usr/bin/env bash
# Combine read-only Homeboy results into the deploy conditions and rig settings.
set -euo pipefail
shopt -s nullglob

plan_file() {
  local dir="$1"
  local results=("${HOMEBOY_OUTPUT_DIR}/${dir}"/operations-*.json)
  if [ "${#results[@]}" -ne 1 ]; then
    echo "::error::Expected one ${dir} result, found ${#results[@]}." >&2
    return 1
  fi
  if ! jq -e '.success == true and (.data.results | type == "array")' "${results[0]}" >/dev/null; then
    echo "::error::Invalid ${dir} result; refusing to deploy without a plan." >&2
    return 1
  fi
  printf '%s\n' "${results[0]}"
}

external="$(plan_file external-plan)"
# Components the project applies through a host-owned command (the agent
# toolchain) are not WordPress code: the rig neither installs nor tests them,
# so they ship without waiting for, or being blocked by, the network gate.
project="${DEPLOY_PROJECT_FILE:-$(dirname "$0")/homeboy/projects/extrachill-site/extrachill-site.json}"
host_applied="$(jq -c '[(.component_overrides // {}) | to_entries[] | select(.value.deploy_strategy == "command") | .key]' "${project}")"
# Prefer the tag Homeboy resolved (multi-component releases can have a prefix).
planned_external="$(jq -ce '
  def version_tag:
    if type == "string" and length > 0 then "v" + . else error("planned release missing version") end;
  [.data.results[] | select(.status == "planned")
   | {(.id): {ref: (.deployed_ref // (.local_version | version_tag))}}] | add // {}
' "${external}")"
external_count="$(jq 'length' <<<"${planned_external}")"
releases="$(jq -c --argjson host "${host_applied}" 'with_entries(select(.key as $id | $host | index($id) | not))' <<<"${planned_external}")"
host_count=$(( external_count - $(jq 'length' <<<"${releases}") ))

packages='{}'
monorepo_count=0
monorepo_lines=""
# For a manual external-only run, monorepo packages are only rig inputs.
if [ "${SCOPE}" = --outdated ] || [ "${GATE_BYPASSED}" != true ]; then
  monorepo="$(plan_file monorepo-plan)"
  # Production runs releases only (#2465). Outside the explicit unreleased_ref
  # override, every planned package must be its component's own release
  # (<id>-vX.Y.Z). Homeboy reports the tag as "<tag> (<sha>) [notes]".
  if [ "${MONOREPO_MODE:-release}" = release ]; then
    unreleased="$(jq -r '
      .data.results[] | select(.status == "planned")
      | (.id | gsub("[.]"; "[.]")) as $id
      | select((.deployed_ref // "") | (split(" ")[0] // "")
          | test("^" + $id + "-v[0-9]+[.][0-9]+[.][0-9]+([.+-][0-9A-Za-z.+-]+)?$") | not)
      | "\(.id) (\(.deployed_ref // "no ref"))"
    ' "${monorepo}")"
    if [ -n "${unreleased}" ]; then
      echo "::error::Release-only deploy planned packages that are not their component's release; refusing to gate or ship: ${unreleased//$'\n'/, }" >&2
      exit 1
    fi
  fi
  packages="$(jq -ce '.data.results | map({key: .id, value: {artifact_path, content_key}}) | from_entries' "${monorepo}")"
  if [ "${SCOPE}" = --outdated ] && [ "${MONOREPO_DEFERRED:-false}" = true ]; then
    # #2714: a release train is in flight. Ship nothing from the monorepo
    # until its final Release run (or a later schedule tick) ships it whole.
    # The plan above was still validated; its packages stay gate inputs.
    monorepo_lines="  - deferred: ${RELEASE_TRAIN:-release train in flight; deferring monorepo deploy}"
  elif [ "${SCOPE}" = --outdated ]; then
    monorepo_count="$(jq '[.data.results[] | select(.status == "planned")] | length' "${monorepo}")"
    monorepo_lines="$(jq -r '.data.results[] | select(.status == "planned") | "  - \(.id): \(.deployed_ref // "unknown ref")"' "${monorepo}")"
  fi
fi

gate_needed=false
if (( external_count - host_count + monorepo_count > 0 )); then
  gate_needed=true
fi
settings="$(jq -cn --argjson releases "${releases}" --argjson packages "${packages}" \
  '{extrachill_release_set: $releases, extrachill_monorepo_packages: $packages}')"
{
  echo "external_count=${external_count}"
  echo "monorepo_count=${monorepo_count}"
  echo "gate_needed=${gate_needed}"
  echo "gate_settings_json=${settings}"
} >> "${GITHUB_OUTPUT}"
{
  echo '## Deploy plan'
  echo "Dry run: ${DRY_RUN}"
  echo "- External (${SCOPE}): ${external_count} planned (${host_count} host-applied, not gated)"
  echo "- Monorepo (${MONOREPO_LABEL:-${SHA}}): ${monorepo_count} planned"
  [ -z "${monorepo_lines}" ] || echo "${monorepo_lines}"
} >> "${GITHUB_STEP_SUMMARY}"
