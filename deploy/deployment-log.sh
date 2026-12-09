#!/usr/bin/env bash
# Render deployed version lines and the combined deployment log (#2426).
#
# Usage: deployment-log.sh [--log] BUDGET OPERATIONS_JSON...
#
# Reads Homeboy deploy results (`*-deploy/operations-*.json`) and prints one
# `- [scope] id previous → version` line per deployed component (falling back
# to `-> version` when Homeboy reports no previous_version). With --log it adds
# a `**Deployment log**` section: one flat list of the deployed `changes`, in
# component order as deployed and newest version first, exact duplicates
# dropped. The whole output stays within BUDGET characters; entries that do not
# fit are summarised as `+N more (see run)`. Older Homeboy releases report
# neither previous_version nor changes, which simply omits the section.
set -euo pipefail

log=false
if [ "${1:-}" = --log ]; then
  log=true
  shift
fi
budget="${1:?character budget required}"
shift
if ! [[ "${budget}" =~ ^-?[0-9]+$ ]]; then
  echo "::error::Deployment log budget must be an integer, got '${budget}'." >&2
  exit 2
fi

for out in "$@"; do
  dir="$(basename "$(dirname "${out}")")"
  [[ "${dir}" = *-deploy ]] || continue
  jq -c --arg scope "${dir%%-*}" '
    .data.results[]? | select(.status == "deployed")
    | {scope: $scope, id, local_version, previous_version, changes}
  ' "${out}"
done | jq -rs --argjson budget "${budget}" --argjson log "${log}" '
  def version_line:
    "- [" + .scope + "] " + .id + " "
    + (if (.previous_version | type) == "string" and .previous_version != ""
       then .previous_version + " → " else "-> " end)
    + (.local_version // "?");
  def bullets:
    [.[] | .id as $id
     | (.changes | if type == "array" then .[] else empty end)
     | select(type == "object" and (.text | type) == "string")
     | (.text | gsub("\\s+"; " ") | ltrimstr(" ") | rtrimstr(" ")) as $text
     | select($text != "")
     | "• " + $text + " (" + $id + ")"]
    | reduce .[] as $b ({seen: {}, list: []};
        if .seen[$b] then . else .seen[$b] = true | .list += [$b] end)
    | .list;
  def render($versions; $items; $k):
    $versions + "\n\n**Deployment log**"
    + ($items[:$k] | map("\n" + .) | join(""))
    + (if $k < ($items | length) then "\n+\(($items | length) - $k) more (see run)" else "" end);

  (map(version_line) | join("\n")) as $versions
  | (if $log then bullets else [] end) as $items
  | if ($items | length) == 0 then $versions
    else
      ([range($items | length; -1; -1)
        | . as $k | select((render($versions; $items; $k) | length) <= $budget)][0]) as $fit
      | if $fit == null then $versions else render($versions; $items; $fit) end
    end
  | select(. != "")
'
