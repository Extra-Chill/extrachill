#!/usr/bin/env bash
# Prepare an isolated, empty localhost target for package-only CI previews.
# Use only with `deploy extrachill-monorepo --ref <sha> --outdated --dry-run`.
set -euo pipefail

root="${1:?absolute preview directory required}"
[[ "${root}" = /* ]]
config="${root}/config"
project="${config}/projects/extrachill-monorepo"
mkdir -p "${project}" "${config}/servers" "${root}/empty-target" "${root}/output"
jq --arg base "${root}/empty-target" '
  {domain, path_roots, components, server_id: "local-preview", base_path: $base}
' deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json > "${project}/extrachill-monorepo.json"
printf '%s\n' '{"host":"localhost","user":"runner"}' > "${config}/servers/local-preview.json"
