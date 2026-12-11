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
# Prefer the tag Homeboy resolved (multi-component releases can have a prefix).
releases="$(jq -ce '
  def version_tag:
    if type == "string" and length > 0 then "v" + . else error("planned release missing version") end;
  [.data.results[] | select(.status == "planned")
   | {(.id): {ref: (.deployed_ref // (.local_version | version_tag))}}] | add // {}
' "${external}")"
external_count="$(jq 'length' <<<"${releases}")"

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
  if [ "${SCOPE}" = --outdated ]; then
    monorepo_count="$(jq '[.data.results[] | select(.status == "planned")] | length' "${monorepo}")"
    monorepo_lines="$(jq -r '.data.results[] | select(.status == "planned") | "  - \(.id): \(.deployed_ref // "unknown ref")"' "${monorepo}")"
  fi
fi

has_changes=false
if (( external_count + monorepo_count > 0 )); then
  has_changes=true
fi
settings="$(jq -cn --argjson releases "${releases}" --argjson packages "${packages}" \
  '{extrachill_release_set: $releases, extrachill_monorepo_packages: $packages}')"
{
  echo "external_count=${external_count}"
  echo "monorepo_count=${monorepo_count}"
  echo "has_changes=${has_changes}"
  echo "gate_settings_json=${settings}"
} >> "${GITHUB_OUTPUT}"
{
  echo '## Deploy plan'
  echo "Dry run: ${DRY_RUN}"
  echo "- External (${SCOPE}): ${external_count} planned"
  echo "- Monorepo (${MONOREPO_LABEL:-${SHA}}): ${monorepo_count} planned"
  [ -z "${monorepo_lines}" ] || echo "${monorepo_lines}"
} >> "${GITHUB_STEP_SUMMARY}"
