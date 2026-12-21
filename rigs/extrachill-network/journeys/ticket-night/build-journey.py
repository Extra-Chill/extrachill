#!/usr/bin/env python3
"""Generate journey.json; the rig consumes the committed contract, not Python."""
import json
from pathlib import Path

EVENTS = 'events.extrachill.com'
SHOP = 'shop.extrachill.com'
OWNER = 201
BUYER = 2574
steps = []


def js(code):
    return {'kind': 'evaluate', 'expression': '(async () => {' + code + '})()'}


def nav(key, show='main'):
    return {'kind': 'navigate', 'url': f'http://{EVENTS}/?ticket_night={key}&show={show}', 'waitFor': 'load'}


def pause(ms=900):
    return {'kind': 'waitFor', 'waitFor': 'duration', 'duration': f'{ms}ms'}


def shot(name):
    return {'kind': 'screenshot', 'name': name}


def observe(label, code):
    return js('const value = await (async () => {' + code + '})();'
              "const r = await fetch('/?ticket_night=observe', {method:'POST', body:JSON.stringify({label:"
              + json.dumps(label) + ",value})}); return r.ok;")


def step(name, host, actions, user=None):
    args = ['url=http://' + host + '/', 'route-host=' + host + ',' + (SHOP if host == EVENTS else EVENTS),
            'allow-host=' + EVENTS + ',' + SHOP, 'network-policy=block', 'viewport=390x844',
            'is-mobile=true', 'has-touch=true', 'step-timeout=120s', 'timeout=360s',
            'capture=steps,console,errors,network,screenshot']
    if user:
        args += ['auth=wordpress-admin', f'auth-user-id={user}']
    steps.append({'command': 'wordpress.browser-actions', 'allowFailure': True,
                  'metadata': {'kind': 'journey-browser-step', 'step': name},
                  'args': args + ['steps-json=' + json.dumps(actions, ensure_ascii=False)]})


step('seller-setup', EVENTS, [js("await fetch('/?ticket_night=probe'); return true;"), nav('setup'), observe('setup-url', 'return location.href + " " + document.title;'), observe('setup-form', "return !!document.querySelector('#ec-ticket-setup-page form');"), js('''
const form = document.querySelector('#ec-ticket-setup-page form');
if (!form) return false;
const value = (key, v) => {const field = form.elements.namedItem(key); if (field) field.value = v;};
const check = key => {const field = form.elements.namedItem(key); if (field) field.checked = true;};
check('tickets_enabled'); value('ticket_quantity', '5');
for (const [i, name, price] of [[0,'GA','20'],[1,'VIP','40']]) {
  value(`ticket_types[${i}][name]`, name); value(`ticket_types[${i}][price]`, price);
}
check('ticket_types[1][hidden]');
value('ticket_codes[0][code]', 'NIGHT25'); value('ticket_codes[0][kind]', 'percent');
value('ticket_codes[0][value]', '25'); value('ticket_codes[0][max_uses]', '2');
const seller = form.elements.ticket_seller;
const fixture = await (await fetch('/?ticket_night=data')).json();
seller.value = 'venue:' + fixture.venue;
form.requestSubmit(); return true;
'''), pause(1600), shot('01-ticket-setup')], OWNER)

step('anonymous-phone-checkout', EVENTS, [nav('show'), observe('phone-offer', '''
const form = document.querySelector('[data-ticket-checkout]');
const panel = form?.closest('details'); if (panel) panel.open = true;
return {form:!!form, text:panel?.innerText, width:innerWidth};
'''), shot('02-phone-offer'), js('''
const form = document.querySelector('[data-ticket-checkout]');
if (!form) return false;
form.elements.name.value = 'Phone Buyer';
form.elements.email.value = 'phone-ticket-night@example.invalid';
form.elements.quantity.value = '4';
form.elements.terms_accepted.checked = true;
// Observe the real response before the product JS follows the fenced Stripe URL.
const send = window.fetch.bind(window);
// Bridged Shop requests boot several PHP children, so wait for the real response.
let observed;
const done = new Promise(resolve => { observed = resolve; });
window.fetch = async (...args) => {
  const result = await send(...args);
  if (String(args[0].url || args[0]).includes('/events/tickets/checkout')) {
    await send('/?ticket_night=observe', {method:'POST', body:JSON.stringify({label:'phone-checkout',value:{status:result.status,body:await result.clone().json()}})});
    observed(true);
  }
  return result;
};
form.requestSubmit();
return await Promise.race([done, new Promise(resolve => setTimeout(() => resolve('timeout'), 60000))]);
''')])


def checkout(show, changes=None, signed_in=False):
    return f'''
const fixture = await (await fetch('/?ticket_night=data&show={show}')).json();
const payload = {{event:fixture.event, name:'Ticket Night Buyer', email:'{show}-ticket-night@example.invalid', quantity:1, ticket_type:'ga', terms_accepted:true, ...{json.dumps(changes or {}, ensure_ascii=False)}}};
const response = await fetch('/wp-json/extrachill/v1/events/tickets/checkout', {{method:'POST',
  credentials:{json.dumps('same-origin' if signed_in else 'omit')}, headers:{{'Content-Type':'application/json'{", 'X-WP-Nonce':fixture.nonce" if signed_in else ''}}}, body:JSON.stringify(payload)}});
return {{status:response.status, body:await response.json(), user:fixture.user}};
'''


def snapshot(show, label):
    return observe(label, f"return await (await fetch('/?ticket_night=snapshot&show={show}', {{method:'POST'}})).json();")


def deliver(show, stage, label=None):
    return observe(label or f'{show}-{stage}', f"return await (await fetch('/?ticket_night=deliver&show={show}&stage={stage}', {{method:'POST'}})).json();")


step('complete-and-replay', SHOP, [snapshot('main', 'pending'), deliver('main', 'complete'), deliver('main', 'complete', 'main-replay')], OWNER)
step('return-and-pass', EVENTS, [nav('return'), observe('success-page', "return document.body.innerText.includes('Your tickets are on the way');"),
                               shot('04-return'), nav('pass'), pause(4000), observe('pass-page', '''
const hop = await fetch('/?ticket_night=pass&show=main', {redirect:'manual', credentials:'include'}).catch(e => null);
const target = await fetch('/?ticket_night=pass&show=main', {credentials:'include'}).catch(e => null);
return {code: !!document.querySelector('.ec-rsvp-pass__code'), url: location.href, title: document.title,
  redirected: target ? {status: target.status, url: target.url, redirected: target.redirected} : null, hop: hop ? hop.type + ':' + hop.status : null,
  pass_nodes: document.querySelectorAll('[class*=rsvp-pass]').length, text: (document.querySelector('main')?.innerText || document.body.innerText).slice(0, 500)};
'''), shot('04-pass')])
step('door-check-in', EVENTS, [nav('door'), js("[...document.querySelectorAll('.ec-door-list__redeem:not([disabled])')].find(b => b.getClientRects().length)?.click();"), pause(),
                               observe('door-check-in', "const count = () => Number(document.querySelector('[data-door-count=all]')?.dataset.in || 0); const end = Date.now() + 15000; while (!count() && Date.now() < end) await new Promise(r => setTimeout(r, 200)); return count();"), shot('04-door')], OWNER)

checks = [
    ('hidden', 'validation', {'ticket_type':'vip'}), ('bad-code', 'validation', {'code':'INVALID'}),
    ('use-code', 'validation', {'code':'NIGHT25','ticket_type':'vip','quantity':2}),
    ('code-cap', 'validation', {'code':'NIGHT25','ticket_type':'vip'}),
    ('quantity-high', 'validation', {'quantity':11}), ('quantity-zero', 'validation', {'quantity':0}),
    ('long-ascii', 'validation', {'name':'A'*150}), ('long-cjk', 'validation', {'name':'山'*34}),
    ('no-terms', 'validation', {'terms_accepted':False}), ('past', 'past', {}),
    ('hold-last', 'validation', {'quantity':3}), ('held', 'validation', {}),
]
# Hold check comes before invalid-name probes; use a fresh offer for the latter
# so a successful bad-name request cannot make another probe pass by accident.
checks = [(label, 'names' if label.startswith('long-') else show, change) for label, show, change in checks]
step('checkout-admission', SHOP, [observe(label, checkout(show, change)) for label, show, change in checks])

stage = []
stage.extend([observe('jpy-checkout', checkout('jpy')), snapshot('jpy', 'jpy-pending')])
for show in ('seller', 'dashboard', 'won', 'lost', 'early', 'cancel'):
    stage.append(observe(show + '-checkout', checkout(show)))
    if show == 'early':
        stage.append(deliver(show, 'refund', 'early-refund'))
    if show != 'cancel':
        stage.append(deliver(show, 'complete'))
    if show == 'dashboard':
        stage.append(deliver(show, 'refund'))
    if show == 'early':
        stage.append(deliver(show, 'refund', 'early-refund-retry'))
    if show in ('won', 'lost'):
        stage.extend([deliver(show, 'dispute'), deliver(show, show)])
step('provider-events', SHOP, stage, OWNER)


def refund(show):
    return observe(show + '-seller-refund', f'''
const f = await (await fetch('/?ticket_night=data&show={show}')).json();
if (!f.session) return {{skip:'No checkout session'}};
const response = await fetch(`/wp-json/extrachill/v1/events/tickets/orders/${{f.session}}/refund`, {{method:'POST',headers:{{'X-WP-Nonce':f.nonce}}}});
return {{status:response.status, body:await response.json()}};
''')


def ticket_control(label, show, button_text, route):
    return observe(label, 'const [title, buttonText, route] = ' + json.dumps([show, button_text, route]) + ';' + '''
const heading = [...document.querySelectorAll('h3')].find(h => h.textContent.trim() === title);
const button = [...(heading?.parentElement.querySelectorAll('button') || [])].find(b => b.textContent.trim() === buttonText);
if (!button) return {status:0, error:'Ticket control not found'};
const send = window.fetch.bind(window);
const result = new Promise(resolve => {
  const timer = setTimeout(() => resolve({status:0, error:'No ticket request observed'}), 60000);
  window.fetch = async (...args) => {
    const response = await send(...args);
    if (String(args[0].url || args[0]).includes(route)) {
      clearTimeout(timer);
      resolve({status:response.status,body:await response.clone().json().catch(() => null)});
    }
    return response;
  };
});
const confirm = window.confirm;
try { window.confirm = () => true; button.click(); return await result; }
finally { window.confirm = confirm; window.fetch = send; }
''')


step('venue-refunds-and-cancellation', EVENTS, [nav('venue'), pause(8000), observe('venue-dom', '''
const root = document.querySelector('.ec-venue-settings__root');
const ctx = root && document.getElementById(root.dataset.contextId);
let context = null; try { context = JSON.parse(ctx?.textContent || 'null'); } catch (e) { context = String(e); }
const errors = [];
const onError = e => errors.push(String(e.error?.stack || e.message || e.reason?.stack || e.reason || e).slice(0, 900));
window.addEventListener('error', onError); window.addEventListener('unhandledrejection', onError);
const original = [...document.scripts].find(s => s.src.includes('extrachill-events/build/venue-settings/view.js'));
if (original && root && !root.innerText.trim()) {
  const again = document.createElement('script');
  again.src = original.src + '&ticket_night_retry=1';
  if (original.type) again.type = original.type;
  await new Promise(resolve => { again.onload = again.onerror = resolve; document.body.appendChild(again); });
  await new Promise(resolve => setTimeout(resolve, 4000));
}
const consoleErrors = [];
return {errors, retried:!!original, retryText:(root?.innerText || '').slice(0,300), url:location.href, root:!!root, rootHtml:(root?.innerHTML || '').slice(0,600), main:(document.querySelector('main')?.innerText || '').slice(0,400),
  venues:context?.venues, selected:context?.selected_venue, can_access:context?.can_access, scripts:[...document.scripts].map(s => s.src).filter(s => s.includes('venue-settings'))};
'''), shot('06-venue-tickets'),
    observe('venue-tickets', "return document.body.innerText.includes('Ticket Night: Seller');"),
    # Shop's totals load after the list; read what the venue sees once they settle (graded against Shop's orders).
    observe('venue-totals', '''
const end = Date.now() + 45000;
while (document.querySelector('[data-sales-totals="loading"]') && Date.now() < end) await new Promise(r => setTimeout(r, 250));
const shows = {};
for (const key of ['main', 'dashboard', 'won', 'lost']) {
  const title = 'Ticket Night: ' + key[0].toUpperCase() + key.slice(1);
  const heading = [...document.querySelectorAll('h3')].find(h => h.textContent.trim() === title);
  shows[key] = heading ? heading.parentElement.innerText : null;
}
return shows;
'''), shot('06-venue-totals'),
    ticket_control('seller-refund-ui', 'Ticket Night: Seller', 'Refund', '/refund'), refund('main'),
    ticket_control('cancel-action', 'Ticket Night: Cancel', 'Show cancelled? Refund everyone', '/cancel-show-ticket-sales/run')], OWNER)
step('door-remove', EVENTS, [nav('door', 'remove'), observe('remove-control', '''
const button = document.querySelector('form:has([name=action][value=ec_guest_list_remove]) button[type=submit]');
return {door:!!document.querySelector('#ec-guest-list-door'), remove:!!button};
'''), js('''
const form = document.querySelector('form:has([name=action][value=ec_guest_list_remove])');
if (!form) return false;
const confirm = window.confirm;
try { window.confirm = () => true; form.requestSubmit(); }
finally { window.confirm = confirm; }
return true;
'''), pause(), shot('07-door-remove')], OWNER)
step('complete-after-cancel', SHOP, [snapshot('seller', 'seller-after-refund'), snapshot('cancel', 'cancel-before-payment'), deliver('cancel', 'complete')], OWNER)
step('account-checkout', SHOP, [observe('account-checkout', checkout('account', signed_in=True))], BUYER)
step('account-webhook', SHOP, [deliver('account', 'complete')], OWNER)
step('my-account-tickets', SHOP, [{'kind':'navigate','url':'http://shop.extrachill.com/my-account/tickets/','waitFor':'load'},
     observe('account-page', "return {ticket:document.body.innerText.includes('Ticket Night: Account'), route:location.pathname, text:(document.querySelector('.woocommerce-MyAccount-content,main')?.innerText || document.body.innerText).slice(0,600)};"), shot('08-my-tickets')], BUYER)

journey = dict(schema='extrachill-network/journey/v1', id='ticket-night', title='Ticket Night',
    description='Gardner sells, issues, checks in and refunds paid tickets with signed, local Stripe events.',
    sites=[EVENTS, SHOP], persona=dict(id='extra-chill-users/chris-gardner', version='1.0.0', file='gardner.v1.json'),
    runtimeEnv={'WP_AGENT_RUNTIME':'1'}, fixtureMuPlugins=['loopback.php','stripe.php','browser.php'],
    seed={'codeFile':'seed.php','timeoutMs':120000}, grade={'codeFile':'grade.php','timeoutMs':120000}, steps=steps)
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2, ensure_ascii=False) + '\n')
