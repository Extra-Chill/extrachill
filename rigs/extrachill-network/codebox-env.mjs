/** Environment for every WP Codebox process the rig starts. */
const PRELOAD = new URL('./compat/unique-process-ids.mjs', import.meta.url).href;

export function codeboxEnv(env = process.env) {
  return { ...env, NODE_OPTIONS: [env.NODE_OPTIONS, `--import=${PRELOAD}`].filter(Boolean).join(' ') };
}
