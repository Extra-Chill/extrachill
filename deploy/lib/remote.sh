# Sourced by runner-side deploy scripts: SSH to production with the deploy key.
# Credentials stay out of Homeboy and are removed even on failure.
ssh_dir="$(mktemp -d)"
trap 'rm -rf "$ssh_dir"' EXIT
chmod 700 "$ssh_dir"
printf '%s\n' "$DEPLOY_SSH_KEY" > "$ssh_dir/key"
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$ssh_dir/known_hosts"
chmod 600 "$ssh_dir/"*
server=deploy/homeboy/servers/hetzner.json
host="$(jq -er .host "$server")"
user="$(jq -er .user "$server")"
port="$(jq -er .port "$server")"
remote() {
  timeout "${REMOTE_TIMEOUT:-30s}" ssh -i "$ssh_dir/key" -p "$port" -o BatchMode=yes -o IdentitiesOnly=yes \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$ssh_dir/known_hosts" \
    -o ConnectTimeout=10 -o ServerAliveInterval=10 -o ServerAliveCountMax=2 \
    "${user}@${host}" "$1"
}
