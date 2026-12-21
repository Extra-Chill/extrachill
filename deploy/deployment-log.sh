#!/usr/bin/env bash
# Render deployed version lines and the combined deployment log (#2426).
#
# Usage: deployment-log.sh [--log] BUDGET OPERATIONS_JSON...
#
# Reads Homeboy deploy results (`*-deploy/operations-*.json`) and prints one
# `- id previous → version` line per deployed component (falling back
# to `-> version` when Homeboy reports no previous_version), and one
# `- id deferred: reason` line per deferred component. With --log it adds
# a `**Deployment log**` section: one flat list of the deployed `changes`, in
# component order as deployed and newest version first; one change shipped by
# several components is a single bullet naming all of them. Entry `details` render as indented sub-bullets of their parent. The whole output stays within BUDGET characters; entries that do not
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
  jq -c '
    .data.results[]? | select(.status == "deployed" or .status == "deferred")
  ' "${out}"
done | jq -rs --argjson budget "${budget}" --argjson log "${log}" '
  def result_line:
    "- " + .id + " "
    + (if .status == "deferred" then
         "deferred: " + ((.warnings // []) | join("; ") | if . == "" then "retry on the next poll" else . end)
       else
         (if (.previous_version | type) == "string" and .previous_version != ""
          then .previous_version + " → " else "-> " end) + (.local_version // "?")
       end);
  def clean: gsub("\\s+"; " ") | ltrimstr(" ") | rtrimstr(" ");
  # Nested details (e.g. upstream changes under a dependency bump) render
  # under their parent without a label: they belong to the dependency, not
  # to the deployed component.
  def bullets:
    [.[] | select(.status == "deployed") | .id as $id
     | (.changes | if type == "array" then .[] else empty end)
     | select(type == "object" and (.text | type) == "string")
     | (.text | clean) as $text
     | select($text != "")
     | {id: $id, text: $text,
        details: ([.details // [] | .[] | strings | clean | select(. != "")])}]
    # One change shipped in several components (a cross-plugin commit) is one
    # bullet listing every component, in deploy order.
    | reduce .[] as $e ({keys: [], by: {}};
        ([$e.text, $e.details] | tojson) as $k
        | if .by[$k] then
            (if (.by[$k].ids | index($e.id)) then . else .by[$k].ids += [$e.id] end)
          else .keys += [$k] | .by[$k] = {text: $e.text, details: $e.details, ids: [$e.id]} end)
    | . as $acc
    | [$acc.keys[] | $acc.by[.]
       | "• " + .text + " (" + (.ids | join(", ")) + ")"
         + ([.details[] | "\n\u2003◦ " + .] | join(""))];
  def render($versions; $items; $k):
    $versions + "\n\n**Deployment log**"
    + ($items[:$k] | map("\n" + .) | join(""))
    + (if $k < ($items | length) then "\n+\(($items | length) - $k) more (see run)" else "" end);

  (map(result_line) | join("\n")) as $versions
  | (if $log then bullets else [] end) as $items
  | if ($items | length) == 0 then $versions
    else
      ([range($items | length; -1; -1)
        | . as $k | select((render($versions; $items; $k) | length) <= $budget)][0]) as $fit
      | if $fit == null then $versions else render($versions; $items; $fit) end
    end
  | select(. != "")
'
