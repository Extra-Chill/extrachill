// Generates journey.json (steps-json strings are unreadable to hand-escape).
// Usage: node build-journey.mjs  (from this directory)
//
// Exploratory self-serve journey: an ordinary musician (not team) with tabs
// opened to everyone builds a Links / Shows / Shop / News page. Every step
// captures screenshots and DOM; markers record which paths completed.
import { writeFileSync } from 'node:fs';

const out = new URL('./journey.json', import.meta.url).pathname;
const shot = (name) => ({ kind: 'screenshot', name });
const nav = (url) => ({ kind: 'navigate', url, waitFor: 'load' });
const check = (expression, expected = true) => ({ kind: 'evaluate', expression, assert: expected });
const wait = (selector, timeout = '60s') => ({ kind: 'waitFor', selector, timeout });
const click = (selector) => ({ kind: 'click', selector });
const pause = (ms) => check(`new Promise((r) => setTimeout(() => r(true), ${ms}))`);
const reached = (id) => check(`fetch('/?tabbed_artist_reached=${id}', { credentials: 'same-origin' }).then((r) => r.status === 204)`);

const ALL = ['extrachill.com', 'extrachill.link', 'artist.extrachill.com', 'community.extrachill.com', 'events.extrachill.com', 'shop.extrachill.com'];
const SLUG = 'hollow-pines';
const EDIT = `http://extrachill.link/${SLUG}/edit`;
const PUBLIC = `http://extrachill.link/${SLUG}`;

const step = (id, { url, viewport = '1280x900', steps, auth = true }) => ({
  command: 'wordpress.browser-actions',
  allowFailure: true,
  metadata: { kind: 'journey-browser-step', step: id },
  args: [
    `url=${url}`,
    `route-host=${new URL(url).hostname}`,
    'network-policy=block',
    `allow-host=${ALL.join(',')}`,
    `viewport=${viewport}`,
    ...(auth ? ['auth=wordpress-admin', 'auth-user-id=801'] : []),
    'step-timeout=90s',
    'timeout=300s',
    'capture=steps,console,errors,network,screenshot,dom-snapshot',
    `steps-json=${JSON.stringify(steps)}`,
  ],
});

const openLayout = [
  nav(EDIT),
  wait('.ec-editor', '90s'),
  click(".ec-lpe-tabs [role=tab]:has-text('Layout')"),
  wait('.ec-lpe-layout__builder:not([disabled])', '60s'),
];

// Apply one suggested tab from the "+" menu.
const addSuggested = (name) => [
  click("button[aria-label='Add tab']"),
  wait("[aria-label='Suggested tabs']", '30s'),
  shot(`suggestions-before-${name.toLowerCase()}`),
  click(`[aria-label='Suggested tabs'] button:has-text('${name}')`),
  pause(2500),
  shot(`layout-after-${name.toLowerCase()}`),
];

const publicTab = (tab, viewport, label) =>
  step(`public-${label}`, {
    url: `${PUBLIC}/${tab}`,
    viewport,
    auth: false,
    steps: [nav(`${PUBLIC}/${tab}`), pause(1500), shot(`public-${label}`), reached(`public_${label.replace(/-/g, '_')}`)],
  });

const steps = [
  // First session: create the artist and its Link Page (same doors as the
  // musician onboarding journey).
  step('create-artist-and-page', {
    url: 'http://artist.extrachill.com/create-artist/',
    steps: [
      nav('http://artist.extrachill.com/create-artist/'),
      wait('#ec-artist-name'),
      { kind: 'fill', selector: '#ec-artist-name', value: 'Hollow Pines' },
      click("button[type='submit']:has-text('Create Artist Profile')"),
      wait('[data-link-page-setup-state="create"]', '90s'),
      shot('artist-created-link-page-cta'),
      click('[data-link-page-setup-state="create"] button[type="submit"]'),
      wait('.ec-editor', '90s'),
      shot('editor-first-open'),
      reached('create_artist_and_page'),
    ],
  }),
  // What a musician sees before doing anything: is there any hint that tabs
  // exist, and what does the Layout panel say?
  step('layout-first-look', {
    url: EDIT,
    steps: [
      ...openLayout,
      shot('layout-empty'),
      click("button[aria-label='Add tab']"),
      wait("[aria-label='Add a tab']", '30s'),
      shot('add-tab-open'),
      reached('layout_first_look'),
    ],
  }),
  step('layout-mobile-first-look', {
    url: EDIT,
    viewport: '390x844',
    steps: [...openLayout, shot('layout-mobile'), reached('layout_mobile_first_look')],
  }),
  // Build the page from the suggestions, one tab at a time. A new artist page
  // already starts with Links (and News when the artist has a term binding).
  step('build-tabs-from-suggestions', {
    url: EDIT,
    steps: [
      ...openLayout,
      ...addSuggested('Shows'),
      ...addSuggested('Shop'),
      ...addSuggested('News'),
      shot('layout-four-tabs'),
      reached('build_tabs_from_suggestions'),
    ],
  }),
  // Inspect each tab's editor view, then try the source picker for a blog.
  step('inspect-tabs-and-sources', {
    url: EDIT,
    steps: [
      ...openLayout,
      ...['Shows', 'Shop', 'News'].flatMap((name) => [
        click(`.ec-lpe-tab-bar button:has-text('${name}')`),
        pause(1000),
        shot(`editor-tab-${name.toLowerCase()}`),
      ]),
      click("button:has-text('Add section')"),
      wait('.ec-lpe-source-picker', '30s'),
      shot('source-picker'),
      click(".ec-lpe-source-card:has-text('RSS')"),
      pause(800),
      shot('rss-connect-form'),
      reached('inspect_tabs_and_sources'),
    ],
  }),
  // A musician who has never heard of RSS pastes their Bandcamp / Substack.
  step('connect-blog-without-feed-url', {
    url: EDIT,
    steps: [
      ...openLayout,
      click("button:has-text('Add section')"),
      wait('.ec-lpe-source-picker', '30s'),
      click(".ec-lpe-source-card:has-text('RSS')"),
      wait("form[aria-label^='Connect'], [aria-label^='Connect'] input", '30s'),
      { kind: 'fill', selector: "[aria-label^='Connect'] input >> nth=0", value: 'https://hollowpines.bandcamp.com' },
      shot('rss-bandcamp-filled'),
      click("[aria-label^='Connect'] button.button-primary"),
      pause(4000),
      shot('rss-bandcamp-result'),
      reached('connect_blog_without_feed_url'),
    ],
  }),
  // Where would they go to sell a shirt? Follow the Shop tab's own cues.
  step('find-how-to-sell', {
    url: EDIT,
    steps: [
      ...openLayout,
      click(".ec-lpe-tab-bar button:has-text('Shop')"),
      pause(1000),
      shot('shop-tab-editor'),
      nav('http://artist.extrachill.com/manage-artist/'),
      pause(2000),
      shot('manage-artist'),
      nav('http://shop.extrachill.com/'),
      pause(2000),
      shot('shop-home-as-artist'),
      reached('find_how_to_sell'),
    ],
  }),
  // The page fans see, every tab, desktop and phone.
  publicTab('', '1280x900', 'root-desktop'),
  publicTab('', '390x844', 'root-mobile'),
  publicTab('shows', '390x844', 'shows-mobile'),
  publicTab('shop', '390x844', 'shop-mobile'),
  publicTab('news', '390x844', 'news-mobile'),
];

const journey = {
  schema: 'extrachill-network/journey/v1',
  id: 'musician-builds-tabbed-page',
  title: 'Self-serve: an ordinary musician builds a Links / Shows / Shop / News page',
  description:
    'With link_page_tabs opened to everyone, a brand-new musician with no shows, products, or coverage tries to build a tabbed Link Page from the editor alone. Exploratory: captures what they see at each step and what persisted.',
  sites: ALL,
  runtimeEnv: { WP_AGENT_RUNTIME: '1' },
  fixtureMuPlugins: ['self-serve-fixture.php'],
  seed: { codeFile: 'seed.php', timeoutMs: 120000 },
  grade: { codeFile: 'grade.php', timeoutMs: 120000 },
  steps,
};
writeFileSync(out, `${JSON.stringify(journey, null, 2)}\n`);
console.log('wrote', out, steps.length, 'steps');
