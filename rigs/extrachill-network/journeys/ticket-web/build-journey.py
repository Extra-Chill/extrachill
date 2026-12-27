#!/usr/bin/env python3
"""Generate the committed browser contract for ticket-web."""
import json
from pathlib import Path

EVENTS, SHOP, ARTIST, LINK = HOSTS = ('events.extrachill.com', 'shop.extrachill.com', 'artist.extrachill.com', 'extrachill.link')
SELLER, BUYER = 26001, 26002
steps = []


def js(code):
    return dict(kind='evaluate', expression='(async () => {' + code + '})()')


def nav(host, path):
    return dict(kind='navigate', url='http://' + host + path, waitFor='load')


def route(host, key):
    return nav(host, '/?ticket_web=go&surface=' + key)


def click(selector):
    return dict(kind='click', selector=selector)


def fill(selector, value):
    return dict(kind='fill', selector=selector, value=value)


def pause(ms=1000):
    return dict(kind='waitFor', waitFor='duration', duration=f'{ms}ms')


def visible(selector, timeout='60s'):
    return dict(kind='waitFor', selector=selector, timeout=timeout)


def shot(name):
    return dict(kind='screenshot', name=name)


def observe(label, code):
    return js('const value = await (async () => {' + code + '})();'
              'const body = JSON.stringify({label:' + json.dumps(label) + ',value});'
              '''// Retry storage only; never replay the UI action or the observation.
for (let attempt = 0; attempt < 3; attempt++) {
  const response = await fetch('/?ticket_web=observe', {method:'POST', body});
  if (response.ok && await response.json() === true) return;
  if (response.status !== 503) break;
}
throw Error('Evidence write failed');''')


def step(label, host, actions, user=None):
    args = [f'url=http://{host}/', 'route-host=' + ','.join(HOSTS), 'allow-host=' + ','.join(HOSTS),
            'network-policy=block', 'viewport=390x844', 'is-mobile=true', 'has-touch=true',
            'step-timeout=90s', 'timeout=480s', 'capture=steps,console,errors,network,screenshot']
    if user:
        args += ['auth=wordpress-admin', f'auth-user-id={user}']
    steps.append(dict(command='wordpress.browser-actions', allowFailure=True,
                      metadata=dict(kind='journey-browser-step', step=label),
                      args=args + ['steps-json=' + json.dumps(actions)]))


SURFACE = '''
// Listing ticket offers load after the cached page; read the cards once they settle.
for (let i = 0; i < 150 && document.querySelector('.data-machine-events-wrapper[aria-busy="true"]'); i++) await new Promise(r => setTimeout(r, 100));
const title = 'Ticket Web Band at Ticket Web Room';
const form = document.querySelector('[data-ticket-checkout]');
const panel = form?.closest('details'); if (panel && !panel.open) panel.querySelector('summary')?.click();
const main = document.querySelector('main') || document.body;
const anchors = root => [...root.querySelectorAll('a[href]')].map(a => ({text:a.innerText.trim(), url:a.href}));
const mainLinks = [...main.querySelectorAll('a[href]')];
// Listing rows may prefix the title with date and venue ("Dec 19 — Room — <title>").
const titleLink = mainLinks.find(a => a.innerText.trim() === title || a.querySelector('.extrch-link-page-link-text')?.innerText.trim() === title)
  || (surface === 'event' ? undefined : mainLinks.find(a => a.innerText.includes(title)));
const card = surface === 'event' ? main : titleLink?.closest('.data-machine-event-item, article, li');
const entities = [];
const collect = node => {
  if (!node || typeof node !== 'object') return;
  if ([node['@type']].flat().includes('Event') && node.name === title) entities.push(node);
  Object.values(node).forEach(collect);
};
for (const script of document.querySelectorAll('script[type="application/ld+json"]')) {
  try { collect(JSON.parse(script.textContent)); } catch (_) {}
}
const og = Object.fromEntries([...document.querySelectorAll('meta[property^="og:"]')].map(m => [m.getAttribute('property'),m.content]));
// Repeat the exact anonymous URL, not a cache-busted variant. A HIT here proves the page was cacheable.
const response = await fetch(location.href, {credentials:'omit', cache:'reload'});
const image = surface === 'event' && og['og:image'] ? await new Promise(resolve => {
  const probe = new Image(); probe.onload = () => resolve(true); probe.onerror = () => resolve(false);
  probe.src = og['og:image']; setTimeout(() => resolve(false), 8000);
}) : null;
return {url:location.href, responseUrl:response.url, status:response.status, cache:response.headers.get('X-Extrachill-Cache'),
  body:main.innerText.slice(0,4500), text:(card || main).innerText.slice(0,2500), eventLink:titleLink?.href,
  links:anchors(card || main).filter(a => /ticket|show|room|band|event|pass/i.test(a.text)).slice(0,40),
  buy:!!form || !![...(card || main).querySelectorAll('button,summary')].find(b => /buy tickets|get tickets/i.test(b.innerText)),
  formEvent:form?.dataset.event, entities, og, image};
'''


def matrix(phase):
    for label, host, navigation in (
        ('event', EVENTS, route(EVENTS, 'event')), ('calendar', EVENTS, nav(EVENTS, '/all/')),
        ('city', EVENTS, route(EVENTS, 'city')), ('venue', EVENTS, route(EVENTS, 'venue')),
        ('artist', ARTIST, route(ARTIST, 'artist')), ('link', LINK, route(LINK, 'link')),
        ('near', EVENTS, nav(EVENTS, '/near-me/?lat=32.7765&lng=-79.9311')),
    ):
        key = f'{phase}-{label}'
        step(key, host, [navigation, pause(), observe(key, f'const surface = {json.dumps(label)};' + SURFACE), shot(key)])
    step(phase + '-machine', EVENTS, [nav(EVENTS, '/'), observe(phase + '-machine', '''
const f = await (await fetch('/?ticket_web=manifest')).json();
const feed = await fetch('/wp-json/extrachill/v1/partner/events', {headers:{'X-Extrachill-Partner-Key':f.partnerKey}});
const data = await feed.json().catch(() => ({}));
const sitemap = await fetch('/wp-sitemap-upcoming-1.xml');
const xml = new DOMParser().parseFromString(await sitemap.text(), 'application/xml');
const urls = [...xml.querySelectorAll('url > loc')].map(n => n.textContent);
const state = await (await fetch('/?ticket_web=state')).json();
return {event:f.event, venue:f.venue, feedStatus:feed.status, feedVenue:data.venue?.url,
  partner:data.events?.find(e => e.id === f.id), sitemapStatus:sitemap.status, sitemapURL:urls.find(u => u === f.event), state};
''')])


matrix('initial')
setup = '#ec-ticket-setup-page form'
step('seller-edits-price', EVENTS, [route(EVENTS, 'setup'), shot('price-before-edit'),
     fill(setup + ' input[name="ticket_types[0][price]"]', '30'), click(setup + ' button[type=submit]'), pause(),
     observe('price-edit', 'return {url:location.href,text:document.querySelector("#ec-ticket-setup-page")?.innerText};'), shot('price-after-edit')], SELLER)
matrix('repriced')

form = 'form[data-ticket-checkout]'
step('buyer-going', EVENTS, [route(EVENTS, 'event'), click('.ec-attendance__button'), pause(2500),
     observe('going', '''return {pressed:document.querySelector('.ec-attendance__button')?.getAttribute('aria-pressed'),
text:document.querySelector('.ec-attendance')?.innerText};'''), shot('going')], BUYER)
step('buyer-checkout', EVENTS, [route(EVENTS, 'event'), click('summary:has-text("Buy tickets")'),
     fill(form + ' input[name=name]', 'Ticket Web Buyer'), fill(form + ' input[name=email]', 'ticket-web-buyer@example.invalid'),
     click(form + ' input[name=terms_accepted]'), shot('checkout-copy'), observe('checkout', '''
const form = document.querySelector('[data-ticket-checkout]');
const text = form.closest('details').innerText;
const send = window.fetch.bind(window);
let report;
const done = new Promise(resolve => { report = resolve; });
window.fetch = async (...args) => {
  const response = await send(...args);
  if (String(args[0].url || args[0]).includes('/events/tickets/checkout') && !(response.status === 403 && (await response.clone().json().catch(() => ({}))).code === 'rest_cookie_invalid_nonce')) {
    const value = await response.clone().json().catch(() => ({}));
    report({status:response.status,url:value.checkout_url,code:value.code,text});
    // Let evidence persistence finish before product JS navigates off the rig.
    await new Promise(resolve => setTimeout(resolve, 1800));
  }
  return response;
};
form.querySelector('button[type=submit]').click();
return await Promise.race([done, new Promise(resolve => setTimeout(() => resolve({timeout:true,text}), 60000))]);
''')], BUYER)
step('stripe-completes', SHOP, [nav(SHOP, '/'), observe('completed', "return await (await fetch('/?ticket_web=complete',{method:'POST'})).json();")], SELLER)
step('buyer-returns', SHOP, [nav(SHOP, '/?ticket_web=return'), observe('buyer-return', '''
return {url:location.href,text:(document.querySelector('main') || document.body).innerText.slice(0,3500)};
'''), shot('buyer-return')], BUYER)
matrix('sold-out')

step('buyer-my-shows', EVENTS, [nav(EVENTS, '/my-shows/'), pause(2000), observe('my-shows', '''
const f = await (await fetch('/?ticket_web=manifest')).json();
const main = document.querySelector('main') || document.body;
const event = new URL(f.event);
const rows = [...main.querySelectorAll('.ec-concert-stats__show-link[href]')].filter(a => {
  const url = new URL(a.href);
  return a.getClientRects().length && url.host === event.host && url.pathname === event.pathname;
});
return {count:rows.length,url:location.href,text:main.innerText.slice(0,2500)};
'''), shot('my-shows')], BUYER)
step('buyer-account-pass', SHOP, [nav(SHOP, '/my-account/tickets/'), observe('account', '''
const main = document.querySelector('.woocommerce-MyAccount-content') || document.body;
return {url:location.href,text:main.innerText.slice(0,2500),links:[...main.querySelectorAll('a[href]')].map(a => ({text:a.innerText,url:a.href}))};
'''), click('a:has-text("Open pass")'), pause(1500), observe('pass', '''
return {url:location.href,code:document.querySelector('.ec-rsvp-pass__code')?.innerText,
links:[...document.querySelectorAll('main a[href],.ec-rsvp-pass__card a[href]')].map(a=>({text:a.innerText,url:a.href}))};
'''), shot('account-pass'), click('.ec-guest-list__event a'), pause(1500),
     observe('pass-to-event', '''
const response = await fetch(location.href);
return {url:location.href,status:response.status,title:document.title};
''')], BUYER)

for target, host in [('venue', EVENTS), ('artist', ARTIST)]:
    step('show-to-' + target, EVENTS, [route(EVENTS, 'event'), js(f'''
const host = {json.dumps(host)};
const label = {json.dumps('Ticket Web Room' if target == 'venue' else 'Ticket Web Band')};
// The artist link reads "<name> Profile"; match the name, not the whole label.
const a = [...document.querySelectorAll('main a[href]')].find(a => new URL(a.href).hostname === host && a.innerText.trim().startsWith(label));
if (a) {{ a.target = '_self'; a.dataset.ticketWebFollow = '1'; }}
'''), click('[data-ticket-web-follow]'), pause(2000), observe('show-to-' + target, '''
const response = await fetch(location.href);
return {url:location.href,status:response.status, title:document.title};
''')], BUYER)
cancel_button = 'button:has-text("Show cancelled? Refund everyone")'
venue_scope = '.ec-venue-settings__venue-scope'
payout_result = (venue_scope + ':not(:has([data-sales-totals="loading"])) '
                 '.ec-inline-status:is(:text("Payouts are ready"), '
                 ':text("Payouts aren’t set up yet"), :text("Could not confirm payout status"))')
# Opening Tickets starts one Shop read for payouts and totals. Let it settle
# before asking Events to cancel and Shop to refund in the shared sandbox database.
step('seller-cancels', EVENTS, [route(EVENTS, 'manage'), visible(cancel_button),
     visible(payout_result), shot('venue-tickets-before'),
     js('''window.confirm = () => true;
const send = window.fetch.bind(window);
window.ticketWebShopReads = new Set();
window.fetch = (...args) => {
  const url = String(args[0].url || args[0]);
  const request = send(...args);
  if (url.includes('/cancel-show-ticket-sales/run')) {
    window.ticketWebCancel = request.then(async response => ({
      status:response.status, body:await response.clone().json().catch(() => null)
    }), error => ({status:0, error:String(error)}));
  }
  if (url.includes('/shop/tickets/finances')) {
    const done = request.then(response => response.clone().text()).catch(() => null);
    window.ticketWebShopReads.add(done);
    done.then(() => window.ticketWebShopReads.delete(done));
  }
  return request;
};'''), click(cancel_button),
     visible(venue_scope + ' :is([role="status"], [role="alert"])[aria-live="polite"]:visible'),
     observe('cancel', '''// The notice is rendered after the mutation and sales-list reload.
// Drain the reload's Shop read before writing fixture evidence.
if (!window.ticketWebCancel) throw Error('No cancellation request observed');
const settled = Promise.all([window.ticketWebCancel, ...window.ticketWebShopReads]);
let timer;
const [response] = await Promise.race([settled, new Promise((_, reject) => {
  timer = setTimeout(() => reject(Error('Ticket sales reload did not settle')), 60000);
})]).finally(() => clearTimeout(timer));
const notice = document.querySelector('.ec-venue-settings__venue-scope :is([role="status"], [role="alert"])[aria-live="polite"]');
return {url:location.href,response,text:notice?.innerText.trim()};'''), shot('venue-tickets-after')], SELLER)
matrix('cancelled')
step('stripe-after-cancel', SHOP, [nav(SHOP, '/'), observe('refunded', "return await (await fetch('/?ticket_web=sales',{method:'POST'})).json();")], SELLER)

journey = dict(schema='extrachill-network/journey/v1', id='ticket-web', title='Ticket Web',
               description='A seller reprices and cancels one show; a fan buys its last ticket and marks Going.',
               sites=HOSTS, persona=dict(id='extra-chill-users/chris-gardner', version='2.0.0', file='gardner.v2.json'),
               runtimeEnv={'WP_AGENT_RUNTIME': '1'}, fixtureMuPlugins=['../ticket-night/loopback.php', '../ticket-night/stripe.php', '../ticket-night/owner-projections.php', 'browser.php'],
               seed=dict(codeFile='seed.php', timeoutMs=120000), grade=dict(codeFile='grade.php', timeoutMs=120000), steps=steps)
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2) + '\n')
