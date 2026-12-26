<?php
/**
 * Shape checks for network deployment, the journeys runtime, and checked-in
 * Homeboy config. Line-based on purpose: no ext-yaml dependency.
 *
 * @package ExtraChill\Network
 */

declare( strict_types=1 );

$root     = dirname( __DIR__, 2 );
$workflow = $root . '/.github/workflows/deploy.yml';
$project  = $root . '/deploy/homeboy/projects/extrachill-site/extrachill-site.json';
$server   = $root . '/deploy/homeboy/servers/hetzner.json';
$failures = array();

function dws_assert( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$label}\n";
	if ( ! $ok ) {
		$failures[] = $label;
	}
}

dws_assert( is_file( $workflow ), 'deploy.yml exists' );
$yaml      = (string) file_get_contents( $workflow );
$gate_yaml = (string) file_get_contents( $root . '/.github/actions/network-rig-gate/action.yml' );
$pin_yaml  = (string) file_get_contents( $root . '/.github/actions/setup-gate-homeboy/action.yml' );
$lines     = preg_split( '/\R/', $yaml ) ?: array();

dws_assert( (bool) preg_match( '/^\s+repository_dispatch:\s*$/m', $yaml ), 'repository_dispatch trigger present' );
dws_assert( (bool) preg_match( '/^\s+types:\s*\[component-released\]/m', $yaml ), 'repository_dispatch listens for component-released' );
// #1092: multi-plugin repos dispatch every released component, including ones
// this network never installs. Those are a logged no-op, not a red run.
dws_assert( str_contains( $yaml, "if: needs.route.outputs.deploy == 'true'" ), 'the deploy job is skipped for dispatched components it does not own (#1092)' );
dws_assert( str_contains( $yaml, 'deploy/homeboy/projects/extrachill-monorepo/extrachill-monorepo.json' ), 'member dispatches are ignored; members ship through the monorepo project (#1092)' );
dws_assert( ! is_file( $root . '/.github/workflows/deploy-monorepo.yml' ), 'only the unified deploy workflow remains' );
dws_assert( str_contains( $yaml, 'workflows: [Release]' ), 'Release completion also triggers deploy' );
dws_assert( (bool) preg_match( '/^\s+workflow_dispatch:\s*$/m', $yaml ), 'workflow_dispatch trigger present' );
dws_assert( (bool) preg_match( '/^\s+schedule:\s*$/m', $yaml ), 'schedule trigger present' );
dws_assert( (bool) preg_match( '/^concurrency:\s*\n\s+group:.*\|\| \'deploy-main\' \}\}\s*\n\s+cancel-in-progress:\s*false/m', $yaml ), 'deploys queue under one concurrency group' );

// permissions block grants read-only contents plus actions: write, which
// homeboy-action uses only to prune superseded rolling caches (homeboy#19762).
preg_match( '/^permissions:\s*\n((?:\s{2,}\S.*\n)+)/m', $yaml, $perm );
$perm_lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $perm[1] ?? '' ) ?: array() ) ) );
$perm_lines = array_values( array_filter( $perm_lines, static fn( $l ) => '#' !== $l[0] ) );
dws_assert( $perm_lines === array( 'contents: read', 'actions: write' ), 'permissions is exactly contents: read + actions: write' );

$uses_with_expr = array_filter( $lines, static fn( $l ) => preg_match( '/^\s*-?\s*uses:.*\$\{\{/', $l ) === 1 );
dws_assert( empty( $uses_with_expr ), 'no uses: line contains an expression' );

// Every homeboy-action step carries the SSH inputs.
$action_steps = preg_split( '/(?=^\s*-\s*name:)/m', $yaml ) ?: array();
$action_steps = array_filter( $action_steps, static fn( $s ) => preg_match( '/^\s*uses: Extra-Chill\/homeboy-action@v2\s*$/m', $s ) === 1 );
$missing_ssh  = array_filter( $action_steps, static fn( $s ) => ! str_contains( $s, 'ssh-key: ${{ secrets.EXTRACHILL_DEPLOY_SSH_KEY }}' ) || ! str_contains( $s, 'ssh-known-hosts: ${{ secrets.EXTRACHILL_DEPLOY_KNOWN_HOSTS }}' ) );
dws_assert( count( $action_steps ) >= 2, 'at least deploy and verify homeboy-action steps' );
dws_assert( empty( $missing_ssh ), 'every homeboy-action step passes ssh-key and ssh-known-hosts' );
// Checkout-less resolution reads release metadata from each component's own
// repository; with no github.com token Homeboy resolves zero components and
// the run fails closed (homeboy#14813).
$missing_token = array_filter( $action_steps, static fn( $s ) => ! str_contains( $s, 'GH_TOKEN: ${{ github.token }}' ) );
dws_assert( empty( $missing_token ), 'every homeboy-action step exports a github.com token for checkout-less resolution' );

dws_assert( str_contains( $yaml, 'HOMEBOY_CONFIG_ROOT: ${{ github.workspace }}/deploy/homeboy' ), 'HOMEBOY_CONFIG_ROOT points at the checked-in config (homeboy#14783)' );
// runner.* and github.workspace are job-scoped contexts; a workflow-level env
// referencing them makes GitHub reject the whole file (zero-job failed run).
preg_match( '/^env:\s*\n((?:\s{2,}\S.*\n)+)/m', $yaml, $top_env );
dws_assert( ! preg_match( '/\$\{\{\s*(runner\.|github\.workspace)/', $top_env[1] ?? '' ), 'workflow-level env does not use job-scoped contexts (runner.*, github.workspace)' );
// runner.* is step-scoped only: not valid in workflow- or job-level env.
preg_match( '/^    env:\s*\n((?:\s{6,}\S.*\n)+)/m', $yaml, $job_env );
dws_assert( ! preg_match( '/\$\{\{\s*runner\./', $job_env[1] ?? '' ), 'job-level env does not use the step-scoped runner context' );
$clone_steps = array_filter( $lines, static fn( $l ) => preg_match( '/^\s*repository:\s*\$\{\{/', $l ) === 1 );
dws_assert( empty( $clone_steps ), 'workflow never clones a component (checkout-less deploy, homeboy#14782)' );
dws_assert( str_contains( $yaml, 'deploy extrachill-site --outdated' ), 'scheduled --outdated poll is enabled' );
// homeboy#14813: an all-skipped poll reports "No outdated components found",
// which reads like success. A silent no-op loop is worse than a loud failure.
// #369: a pinned gate binary on GITHUB_PATH leaked into the Deploy/Verify
// homeboy-action steps, so they ran a Homeboy that predates
// post:deploy:project and the page-cache purge never fired.
dws_assert( ! preg_match( '/>>\s*"?\$\{?GITHUB_PATH/', $yaml . $gate_yaml . $pin_yaml ), 'no step adds a Homeboy binary to GITHUB_PATH for later steps (#369)' );
dws_assert( 2 === substr_count( $gate_yaml, 'export PATH="${HOMEBOY_GATE_BIN_DIR}:${PATH}"' ), 'the pinned gate binary is scoped to the rig install and rig gate steps (#369)' );
dws_assert( str_contains( $yaml, 'Reject a poll that resolved nothing' ), 'an all-skipped poll is rejected rather than reported as up to date' );
$guard = (string) file_get_contents( $root . '/deploy/reject-empty-poll.sh' );
dws_assert( str_contains( $guard, 'homeboy#14813' ) && str_contains( $yaml, 'bash deploy/reject-empty-poll.sh' ), 'the workflow inspects poll results for silent skips' );
// Unattended runs must be gated behind an explicit repository variable so the
// schedule cannot start mutating the server the moment it is merged.
dws_assert( str_contains( $yaml, 'AUTOMATION: ${{ vars.DEPLOY_AUTOMATION }}' ), 'unattended deploys are gated on the DEPLOY_AUTOMATION repository variable' );
dws_assert( str_contains( $yaml, 'if [ "${AUTOMATION:-}" != "enabled" ]' ), 'anything other than "enabled" keeps unattended runs in plan-only mode' );
dws_assert( (bool) preg_match( '/workflow_dispatch\)\s*\n\s+component="\$\{M_COMPONENT\}"; version="\$\{M_VERSION\}"; dry_run="\$\{M_DRY_RUN\}"/', $yaml ), 'manual dispatch is never gated by DEPLOY_AUTOMATION' );
dws_assert( (bool) preg_match( '/name:\s*deploy-evidence-\$\{\{ github\.run_id \}\}/', $yaml ), 'evidence artifact uploaded' );
// The poller runs 48x/day and ~46 find nothing. Reporting every run would
// make the channel unreadable (homeboy#14833), so a healthy no-op must stay
// silent while real deploys and failures always report.
dws_assert( str_contains( $yaml, 'Report to Discord' ), 'deploy outcomes are reported to Discord' );
dws_assert( str_contains( $yaml, 'bash deploy/deployment-log.sh' ) && is_file( $root . '/deploy/deployment-log.sh' ), 'the Discord post renders version lines and the deployment log via the tested script (#2426)' );
dws_assert( str_contains( $yaml, 'Healthy no-op; staying quiet.' ), 'a healthy no-op does not notify' );
dws_assert(
	str_contains( $yaml, 'short_sha="${SHA:-unknown}"' ) && str_contains( $yaml, 'monorepo_label="unreleased ${short_sha:0:12}"' ) && str_contains( $yaml, 'monorepo (${monorepo_label}):' ),
	'the diagnostic planning header names latest releases or the abbreviated unreleased SHA (#2442, #2465)'
);
// #2465: production runs releases only. Unattended monorepo deploys pass no
// --ref (Homeboy ships each component's latest <id>-vX.Y.Z release); building
// from a commit is an explicit, loudly logged workflow_dispatch override.
dws_assert( str_contains( $yaml, "if: github.event_name != 'workflow_run' || github.event.workflow_run.conclusion == 'success' || github.event.workflow_run.conclusion == 'failure'\n" ), 'only a Release run that succeeded or failed starts a deploy (#2465, #3148)' );
dws_assert( (bool) preg_match( '/^\s+unreleased_ref:\s*$/m', $yaml ) && ! preg_match( '/^\s+sha:\s*$/m', $yaml ), 'the monorepo ref input is the explicitly named unreleased_ref override (#2465)' );
dws_assert( ! str_contains( $yaml, 'deploy extrachill-monorepo --ref' ), 'no monorepo command hardcodes --ref; only the override adds it (#2465)' );
dws_assert( str_contains( $yaml, 'selector="--ref ${sha} "' ) && str_contains( $yaml, 'selector=""' ), 'release mode resolves and deploys without --ref (#2465)' );
dws_assert( str_contains( $yaml, 'commands: ${{ steps.sha.outputs.resolve_command }}' ) && str_contains( $yaml, 'commands: ${{ steps.sha.outputs.deploy_command }}' ), 'the gate resolves and the deploy ships the same monorepo source (#2465)' );
dws_assert( str_contains( $yaml, '## :warning: Unreleased deploy from ${SHA:0:12}' ) && str_contains( $yaml, ':warning: Unreleased deploy from ${short_sha:0:12} (unreleased_ref override)' ), 'the unreleased override is surfaced in the run summary and Discord (#2465)' );
// A red job is not always a failed deploy. Reporting a CI-plumbing failure as
// "deploy failed" sends people to inspect the server instead of the workflow,
// which is what happened throughout homeboy-action#483.
dws_assert( str_contains( $yaml, 'Deploy OK, workflow failed' ), 'a workflow failure after successful commands is reported distinctly' );

// #402: a failure before Deploy ran (setup/provisioning) must not claim that
// Homeboy commands succeeded.
dws_assert( str_contains( $yaml, 'EXTERNAL_OUTCOME: ${{ steps.deploy_external.outcome }}' ) && str_contains( $yaml, 'MONOREPO_OUTCOME: ${{ steps.deploy_monorepo.outcome }}' ), 'the report receives both deploy outcomes' );
dws_assert( str_contains( $yaml, 'Dry run failed during setup' ), 'the report labels failed dry runs as dry runs' );
dws_assert( strpos( $yaml, 'Deploy did not run: setup failed' ) < strpos( $yaml, 'Deploy OK, workflow failed' ), 'the report checks the setup-failure branch before the Deploy-OK branch' );
// A skipped component never deployed. Leaving that out of the report is the
// same class of defect as a poll that never runs: absence indistinguishable
// from health (#244).
dws_assert( str_contains( $yaml, 'deploy config needs fixing' ), 'skipped components are named in the notification' );
dws_assert( str_contains( $yaml, 'Nothing deployed - ${skipped} component(s) misconfigured' ), 'a run that only skipped is reported, not silenced' );
dws_assert(
	str_contains( $yaml, '[ "${skipped}" -eq 0 ]' ),
	'the silent no-op path requires zero skips as well as zero deploys'
);
dws_assert( str_contains( $guard, 'missing extension|invalid_argument|local_path' ), 'structural skips are detected by reason' );
dws_assert(
	str_contains( $guard, 'Deploy configuration is incomplete for these components' ),
	'a structural skip fails the run rather than warning inside a green one'
);
dws_assert( str_contains( $yaml, 'sort -u' ), 'skips reported by both invocations are deduplicated' );
// GitHub documents scheduled workflows as best-effort and names the start of
// every hour as a high-load period. Asking for :00 and :30 lost ~91% of slots
// over three days (#243), so the schedule must stay off those boundaries.
dws_assert(
	! str_contains( $yaml, "cron: '*/30" ) && ! str_contains( $yaml, 'cron: "*/30' ),
	'the schedule does not fire on the :00 and :30 peak boundaries'
);
dws_assert(
	(bool) preg_match( '/cron:\s*[\'"]\s*\d+(,\d+)*\s+\*/', $yaml ),
	'the schedule pins explicit off-peak minutes rather than a */N interval'
);
// A component that was not attempted is a configuration fault, not a property
// of the component. Wording that blames the component sends the reader to the
// wrong repository.
dws_assert(
	! str_contains( $yaml, 'cannot deploy at all' ) && ! str_contains( $yaml, 'component(s) cannot deploy' ),
	'reports do not describe components as inherently undeployable'
);
// A red run caused by undeployable components must not be described as a CI
// plumbing failure. The amber "investigate the run, not the deploy" wording is
// correct only when nothing was skipped.
dws_assert(
	str_contains( $yaml, '${skipped} component(s) misconfigured for deploy' ),
	'a run failed by structural skips names that as the cause'
);
dws_assert(
	str_contains( $yaml, '[ "${JOB_STATUS}" != "success" ] && [ "${skipped}" -gt 0 ]' ),
	'the skip-caused failure branch is evaluated before the generic workflow-failure branch'
);
dws_assert(
	str_contains( $yaml, 'no component was skipped; a later workflow step failed' ),
	'the CI-plumbing message states that it only applies when nothing was skipped'
);
dws_assert( str_contains( $yaml, 'commands_ok=false' ), 'the notification reads Homeboy own per-command success, not just job status' );
dws_assert( str_contains( $yaml, 'secrets.DISCORD_DEPLOY_WEBHOOK' ), 'the webhook comes from a secret, never a literal' );
dws_assert( ! preg_match( '#discord\.com/api/webhooks/[0-9]#', $yaml ), 'no webhook URL is hardcoded in the workflow' );
// Network rig pre-deploy gate (#264). The workflow selects the settings;
// the composite action owns the runtime and failure reporting.
preg_match( '/^      - name: Network rig gate\n((?: {8,}[^\n]+\n)+)/m', $yaml, $gate_call );
$gate_call = $gate_call[1] ?? '';
dws_assert( str_contains( $gate_call, 'uses: ./.github/actions/network-rig-gate' ), 'the release poller calls the shared network gate' );
dws_assert( str_contains( $gate_call, "if: steps.selection.outputs.gate_needed == 'true' && steps.plan.outputs.gate_bypassed != 'true'" ), 'only non-bypassed plans with rig-tested changes run the gate' );
dws_assert( str_contains( $gate_call, 'settings-json: ${{ steps.selection.outputs.gate_settings_json }}' ), 'the gate receives the combined settings' );
dws_assert( ! str_contains( $gate_call, 'continue-on-error:' ), 'a gate failure is not ignored' );
foreach ( array( 'monorepo' => 'monorepo', 'external releases' => 'external' ) as $name => $scope ) {
	$deploy_position = strpos( $yaml, "- name: Deploy {$name}" );
	dws_assert( false !== $deploy_position && strpos( $yaml, '- name: Network rig gate' ) < $deploy_position && str_contains( $yaml, "if: steps.selection.outputs.{$scope}_count != '0'" ), "{$scope} deploy runs after a successful gate or bypass and only with a nonempty plan" );
}
dws_assert( str_contains( $gate_yaml, 'homeboy rig up extrachill-network' ) && ! str_contains( $yaml, 'homeboy rig up extrachill-network' ), 'only the shared action boots the rig' );
dws_assert( str_contains( $yaml, 'skip_network_gate' ), 'the gate has a logged emergency bypass input' );
// Regression: resolution must never be able to deploy. It previously appended
// --dry-run only when dry_run != "true", so a manual dry-run dispatch resolved
// with a real deploy (#271).
dws_assert( str_contains( $yaml, 'resolve_command="${command} --dry-run"' ), 'gate resolution is unconditionally a dry run' );
// Regression: dry-run resolve results are reported as "planned", never
// "deployed". Counting only "deployed" made the gate skip every run (#272).
$selection = (string) file_get_contents( $root . '/deploy/combine-plans.sh' );
dws_assert( str_contains( $selection, 'select(.status == "planned")' ), 'the gate counts planned resolve results' );
dws_assert( str_contains( $selection, '"${MONOREPO_MODE:-release}" = release' ) && str_contains( $selection, '-v[0-9]+[.][0-9]+[.][0-9]+' ), 'release-only plans fail closed unless every planned package is its component release (#2465)' );

$host_conf = (string) file_get_contents( $root . '/deploy/wp-coding-agents/host.conf' );
dws_assert( str_contains( $host_conf, 'SELF_UPGRADE_USERS=deploy' ), 'host opts deploy into bounded self-upgrade (#871)' );
dws_assert( ! is_file( $root . '/deploy/wp-coding-agents/upgrade.sh' ) && ! preg_match( '/upgrade\.sh|coding_agents|CODING_AGENTS_|TOOLCHAIN_COMPONENT|wp-coding-agents upgrade failed/', $yaml ), 'no bespoke toolchain upgrade path remains (#2481)' );
dws_assert( str_contains( $yaml, "HOMEBOY_VERSION: '0.554.22'" ) && str_contains( $yaml, 'HOMEBOY_EXTENSION_REF: wordpress-v4.4.2' ), 'command-capable Homeboy ships with the existing WordPress extension pin' );
dws_assert( str_contains( $yaml, '[ "${deferred}" -eq 0 ]' ) && str_contains( $yaml, 'Deploy deferred - extrachill.com' ), 'a deferred-only deploy notifies without reporting a failure' );
dws_assert( str_contains( $yaml, '[ -z "${EDGE_REPORT:-}" ]' ), 'nginx-only ticks notify while no-op ticks stay silent' );

// Merged nginx config deploys like code, through the host's edge-apply wrapper.
$edge = (string) file_get_contents( $root . '/deploy/nginx/apply.sh' );
dws_assert( str_contains( $yaml, 'run: bash deploy/nginx/apply.sh' ) && strpos( $yaml, '- name: Verify' ) < strpos( $yaml, 'id: edge' ), 'workflow applies nginx config after plugin deploy/verify' );
dws_assert( str_contains( $edge, 'sudo -n /usr/local/sbin/homeboy-edge-apply $target' ) && strpos( $edge, 'extrachill-nginx-bots' ) < strpos( $edge, 'extrachill-nginx;' ), 'edge apply uses only the wrapper, bots before the server block' );
dws_assert( str_contains( $edge, 'sudo -n /usr/local/sbin/homeboy-edge-apply homeboy-edge-apply' ) && strpos( $edge, 'homeboy-edge-apply homeboy-edge-apply' ) < strpos( $edge, 'extrachill-nginx-bots' ), 'edge apply updates the wrapper itself before the nginx targets' );
dws_assert( str_contains( $edge, 'source deploy/lib/remote.sh' ) && str_contains( $edge, 'DRY_RUN' ), 'edge apply uses the verified deploy SSH and honours dry_run' );
dws_assert( str_contains( $yaml, 'EDGE_REPORT: ${{ steps.edge.outputs.report }}' ), 'edge apply reports to Discord' );

// Journeys share deploy's provisioned runtime rather than building their own (#2155).
$journeys_yaml = (string) file_get_contents( $root . '/.github/workflows/journeys.yml' );
dws_assert( (bool) preg_match( '/^  WP_CODEBOX_BROWSER_CHANNEL: chrome$/m', $journeys_yaml ), 'journeys select runner Chrome' );
dws_assert(
	! preg_match( '/WP_CODEBOX_REF|Automattic\/wp-codebox|\.ci\/wp-codebox|ms-playwright|playwright install|wp-codebox-build-v1/i', $journeys_yaml ),
	'journeys do not check out, build, install Chromium for, or cache a second WP Codebox'
);
dws_assert(
	! preg_match( '/^\s*(HOMEBOY_WP_CODEBOX_BIN|WP_CODEBOX_SOURCE_SHA):/m', $journeys_yaml ),
	'journeys inherit the Homeboy-provisioned launcher and provenance'
);
$package_position = strpos( $journeys_yaml, '- name: Package monorepo components with Homeboy' );
$runtime_position = strpos( $journeys_yaml, '- name: Verify WP Codebox and Chrome for journeys' );
$boot_position    = strpos( $journeys_yaml, '- name: Boot the network and run journeys' );
dws_assert(
	false !== $package_position && false !== $runtime_position && false !== $boot_position && $package_position < $runtime_position && $runtime_position < $boot_position,
	'journeys verify their runtime after Homeboy packaging and before rig boot'
);
preg_match( '/^      - name: Verify WP Codebox and Chrome for journeys\n((?: {8,}[^\n]+\n)+)/m', $journeys_yaml, $runtime_check );
$runtime_check = $runtime_check[1] ?? '';
dws_assert(
	str_contains( $runtime_check, '! -x "${HOMEBOY_WP_CODEBOX_BIN}"' ) && str_contains( $runtime_check, '"${HOMEBOY_WP_CODEBOX_BIN}" --version' )
	&& str_contains( $runtime_check, 'command -v google-chrome' ) && str_contains( $runtime_check, 'google-chrome --version' )
	&& str_contains( $runtime_check, 'set -euo pipefail' ) && ! str_contains( $runtime_check, 'continue-on-error:' ) && ! str_contains( $runtime_check, 'if:' ),
	'journeys require an executable Homeboy launcher and runnable Chrome'
);

// Checked-in Homeboy config.
dws_assert( is_file( $project ), 'project config exists' );
dws_assert( is_file( $server ), 'server config exists' );
$p = json_decode( (string) file_get_contents( $project ), true );
$s = json_decode( (string) file_get_contents( $server ), true );
dws_assert( is_array( $p ) && is_array( $s ), 'project and server configs parse as JSON' );
dws_assert( ( $p['server_id'] ?? null ) === 'hetzner', 'project targets server hetzner' );
dws_assert( ( $p['base_path'] ?? null ) === '/var/www/extrachill.com', 'project base_path is the site root' );
$attachments = $p['components'] ?? null;
$mdi = json_decode( file_get_contents( __DIR__ . '/../homeboy/components/markdown-database-integration.json' ), true );
dws_assert( 'https://github.com/Automattic/markdown-database-integration' === ( $mdi['remote_url'] ?? '' ), 'MDI resolves from upstream releases' );
dws_assert( in_array( 'markdown-database-integration', array_column( $attachments, 'id' ), true ) && 'wp-content/plugins/markdown-database-integration' === ( $mdi['remote_path'] ?? '' ), 'MDI is attached as a plain plugin' );
// The external project contains only release-based components; the monorepo
// deploy test checks the partition.
dws_assert( is_array( $attachments ) && in_array( 'data-machine', array_column( $attachments, 'id' ), true ), 'project attaches the release-based component set' );
// Only components whose repositories cut GitHub Releases can be polled.
$not_releasing = array_filter( (array) $attachments, static fn( $c ) => in_array( $c['id'], array( 'chubes-gallery-lightbox' ), true ) );
dws_assert( empty( $not_releasing ), 'components without a usable GitHub Release are not attached (homeboy#14813)' );
// local_path must be empty: the runner has no checkouts and Homeboy resolves
// each component from its GitHub Release (homeboy#14782). The key is still
// present as "" until homeboy#14795 ships serde(default).
$bad_attach = array_filter(
	(array) $attachments,
	static fn( $c ) => ! isset( $c['id'], $c['remote_path'] ) || '' !== ( $c['local_path'] ?? '' ) ||
		( 'wp-coding-agents' === $c['id'] ? '/opt/wp-coding-agents' !== $c['remote_path'] : ! preg_match( '#^wp-content/(plugins|themes|mu-plugins)/[a-z0-9-]+$#', $c['remote_path'] ) )
);
dws_assert( empty( $bad_attach ), 'plugins use wp-content paths, the toolchain uses its host checkout, and neither uses local_path' );
$last = end( $attachments );
dws_assert( 'wp-coding-agents' === ( $last['id'] ?? null ), 'toolchain is attached last so Homeboy applies it after the plugins' );
$registry_dir = $root . '/deploy/homeboy/components';
$toolchain    = json_decode( (string) file_get_contents( $registry_dir . '/wp-coding-agents.json' ), true );
dws_assert( 'https://github.com/Extra-Chill/wp-coding-agents' === ( $toolchain['remote_url'] ?? null ), 'toolchain resolves from its GitHub release' );
// A checkout-less component is materialized from the repository's own
// homeboy.json; the registry contributes only its source. How this host
// applies it is project config, so the strategy lives in component_overrides.
$override = $p['component_overrides']['wp-coding-agents'] ?? array();
dws_assert( 'command' === ( $override['deploy_strategy'] ?? null ) && 'sudo -n /usr/local/sbin/wp-coding-agents-upgrade start --wait' === ( $override['command_deploy']['apply'] ?? null ), 'project override applies the toolchain through the bounded host wrapper' );
$missing_reg  = array_filter( (array) $attachments, static fn( $c ) => ! is_file( $registry_dir . '/' . $c['id'] . '.json' ) );
dws_assert( empty( $missing_reg ), 'every attachment has a standalone registry entry' );
$bad_reg = array();
foreach ( glob( $registry_dir . '/*.json' ) ?: array() as $f ) {
	$r = json_decode( (string) file_get_contents( $f ), true );
	if ( ! is_array( $r ) || ( $r['id'] ?? null ) !== basename( $f, '.json' ) || ! preg_match( '#^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', (string) ( $r['remote_url'] ?? '' ) ) || isset( $r['local_path'] ) ) {
		$bad_reg[] = basename( $f );
	}
}
dws_assert( empty( $bad_reg ), 'every registry entry has a GitHub remote_url, matching id, and no local_path' );
dws_assert( ( $s['id'] ?? null ) === 'hetzner' && array_key_exists( 'identity_file', $s ) && null === $s['identity_file'], 'server has null identity_file (key comes from ssh-key)' );
// CI must connect as the restricted deploy account, never as an operator
// account with broader reach than wp-content/{plugins,themes,mu-plugins}.
dws_assert( ( $s['user'] ?? null ) === 'deploy', 'server targets the restricted deploy user' );
dws_assert( '' === ( $p['database']['name'] ?? 'x' ) && '' === ( $p['database']['user'] ?? 'x' ), 'no database credentials committed' );
dws_assert( false === ( $p['api']['enabled'] ?? true ), 'project api disabled' );

if ( $failures ) {
	echo count( $failures ) . " failure(s).\n";
	exit( 1 );
}
echo "All deploy workflow checks passed.\n";
