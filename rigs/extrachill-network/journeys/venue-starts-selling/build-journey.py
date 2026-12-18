#!/usr/bin/env python3
"""Generate the rig's committed browser contract."""
import json
from pathlib import Path

AUTH, EVENTS, SHOP, COMMUNITY, MAIN = (f'{site}extrachill.com' for site in ('auth.', 'events.', 'shop.', 'community.', ''))
HOSTS = [AUTH, EVENTS, SHOP, COMMUNITY, MAIN]
EMAIL = 'venue-starts-selling@example.test'
PASSWORD = 'fixture-signal-room-passphrase'
VENUE = 'Signal Room Fixture'
SHOW = 'First Sale at Signal Room'
steps = []


def js(code):
    return {'kind': 'evaluate', 'expression': f'(async () => {{ {code} }})()'}


def nav(host, path):
    return {'kind': 'navigate', 'url': f'http://{host}{path}', 'waitFor': 'load'}


def link(key):
    return nav(EVENTS, '/?venue_selling=' + key)


def click(selector):
    return {'kind': 'click', 'selector': selector}


def fill(selector, value):
    return {'kind': 'fill', 'selector': selector, 'value': str(value)}


def wait(selector, timeout='30s'):
    return {'kind': 'waitFor', 'selector': selector, 'timeout': timeout}


def shot(name):
    return {'kind': 'screenshot', 'name': name}


def observe(label, expression='document.querySelector("main")?.innerText || document.body.innerText'):
    return js('const value = {text: (' + expression + ').trim().slice(0, 3500), path: location.pathname};'
              'const r = await fetch("/?venue_selling=observe", {method:"POST", body:JSON.stringify({label:'
              + json.dumps(label) + ',value})}); if (!r.ok) throw Error("Evidence sink failed");')


def step(name, host, actions, staff=None, phone=False):
    args = [f'url=http://{host}/', 'route-host=' + ','.join(HOSTS), 'allow-host=' + ','.join(HOSTS),
            'network-policy=block', 'step-timeout=90s', 'timeout=360s', 'capture=steps,console,errors,network,screenshot',
            'viewport=' + ('390x844' if phone else '1280x900')]
    if phone:
        args += ['is-mobile=true', 'has-touch=true']
    if staff:
        args += ['auth=wordpress-admin', f'auth-user-id={staff}']
    steps.append(dict(command='wordpress.browser-actions', allowFailure=True,
                      metadata=dict(kind='journey-browser-step', step=name),
                      args=args + ['steps-json=' + json.dumps(actions, ensure_ascii=False)]))


def login(host):
    return [nav(host, '/login/'), js(f'''if (document.body.classList.contains('logged-in')) return;
      const end = Date.now() + 30000;
      while (!document.querySelector('#loginform') && Date.now() < end) await new Promise(r => setTimeout(r, 150));
      const form = document.querySelector('#loginform');
      if (!form) throw Error('Login form did not appear');
      for (const [selector, value] of [['#user_login', {json.dumps(EMAIL)}], ['#user_pass', {json.dumps(PASSWORD)}]]) {{
        const input = form.querySelector(selector);
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', {{bubbles:true}}));
      }}
      form.querySelector('[type=submit]').click();'''), wait('body.logged-in', '60s')]


step('register-and-claim', AUTH, [nav(AUTH, '/login/'), click('a[href="#tab-register"]'), fill('#extrachill_email', EMAIL),
     fill('#extrachill_password', PASSWORD), fill('#extrachill_password_confirm', PASSWORD),
     observe('signup-form'), click('input[name=extrachill_register]'), wait('body.logged-in, #extrachill-onboarding-form', '60s'),
     nav(AUTH, '/'), wait('body.logged-in'), observe('signup')] + login(EVENTS) + [
     nav(EVENTS, '/venue/signal-room-fixture/'), observe('venue-found'),
     click('.venue-workspace-disclosure summary'), click('[data-venue-workspace-action] a'),
     wait('#venue-claim-select'), js(f'''const select = document.querySelector('#venue-claim-select');
     const option = [...select.options].find(o => o.textContent.trim() === {json.dumps(VENUE)});
     if (!option) throw Error('Venue not listed'); select.value = option.value;
     select.dispatchEvent(new Event('change', {{bubbles:true}}));'''), click('button:has-text("Submit claim")'),
     wait('text=Thanks! We\'ll review your claim', '45s'), observe('claim'), shot('01-claim')])

step('staff-approves-claim', EVENTS, [link('claims'), wait(f'li:has-text("{VENUE}") button:has-text("Approve")'), observe('claims-screen'),
     click(f'li:has-text("{VENUE}") button:has-text("Approve")'),
     {'kind': 'expect', 'selector': f'li:has-text("{VENUE}") button:has-text("Approve")', 'state': 'hidden', 'timeout': '45s'},
     observe('approved', 'String(![...document.querySelectorAll("button")].some(b => b.innerText.trim() === "Approve" && b.closest("li")?.innerText.includes("Signal Room Fixture")))'), shot('02-approved')], staff=26031)

PAYOUT_ENTRY = 'a:text-is("Set up payouts"), a:text-is("Connect payouts"), button:text-is("Set up payouts"), button:text-is("Connect payouts")'
WORKSPACE = '.ec-venue-settings__shell'
TICKET_PANEL = f'{WORKSPACE} .ec-panel-header__title:text-is("Ticket sales")'
# Payout status loads from Shop after the sales list renders; every outcome
# (ready, not ready, unknown) renders one of these messages.
PAYOUT_STATUS = f'{WORKSPACE} :text-matches("Payouts are ready|Payouts aren.t set up yet|Could not confirm payout status")'

step('venue-settings-before-payouts', EVENTS, login(SHOP) + login(EVENTS) + [link('settings'),
     wait(WORKSPACE), wait(f'{WORKSPACE} .ec-panel-header__title:text-is("Claim your venue"), {TICKET_PANEL}, {WORKSPACE} .ec-panel-header__title:text-is("Memberships")'),
     observe('workspace'), shot('03-before-payouts'), click(PAYOUT_ENTRY),
     wait('.ec-asm__payments'), observe('payout-entry')])

step('connect-payouts', EVENTS, login(SHOP) + login(EVENTS) + [link('settings'), click(PAYOUT_ENTRY),
     click('#ec-asm-seller-agreement'), click('button:has-text("Connect payouts")'),
     click('button:has-text("Finish payout setup")'), wait('body.logged-in'), observe('stripe-return'),
     link('settings'), wait(TICKET_PANEL), wait(PAYOUT_STATUS), observe('payouts-connected'), shot('04-connected')])

step('submit-show', EVENTS, login(EVENTS) + [nav(EVENTS, '/submit/'),
     js(f'''for (const [field, value] of [['contact_name', {json.dumps(VENUE)}], ['contact_email', {json.dumps(EMAIL)}]]) {{
       const input = document.querySelector(`[name=${{field}}]`); if (input?.offsetWidth) input.value = value;
     }}'''), fill('[name=event_title]', SHOW), js('''const date = document.querySelector('[name=event_date]');
     date.valueAsNumber = Math.floor(Date.now() / 86400000 + 21) * 86400000;
     date.dispatchEvent(new Event('input', {bubbles:true})); date.dispatchEvent(new Event('change', {bubbles:true}));'''), fill('[name=event_time]', '20:00'),
     fill('[name=venue_name]', VENUE), click(f'.ec-event-submission__venue-suggestion:has-text("{VENUE}")'),
     fill('[name=notes]', 'A local concert at the Signal Room.'),
     # Cloudflare's api.js cannot load in the egress-blocked sandbox; write the
     # solved-widget token it would add (as anonymous-event-submission does).
     # The server accepts it through the product's Turnstile bypass seam.
     js('''const form = document.querySelector('.ec-event-submission__form');
     let token = form.querySelector('input[name="cf-turnstile-response"]');
     if (!token) { token = document.createElement('input'); token.type = 'hidden'; token.name = 'cf-turnstile-response'; form.appendChild(token); }
     token.value = 'rig-solved-widget-token';'''),
     click('.ec-event-submission__form button[type=submit]'),
     # Record whatever the status line settles on, success or error, as evidence.
     js('''const status = document.querySelector('.ec-event-submission__status'); const end = Date.now() + 60000;
     while (Date.now() < end && (!status.textContent.trim() || status.textContent.includes('Sending'))) await new Promise(r => setTimeout(r, 200));'''),
     observe('show-submission', 'document.querySelector(".ec-event-submission__status").innerText'), shot('05-show-submitted')])

step('staff-publishes-show', EVENTS, [link('review'),
     # The classic or block editor may own the edit screen depending on DME.
     wait('#publish, .editor-post-publish-button__button, button:has-text("Switch to draft")'),
     js('if (!document.body.innerText.includes("Switch to draft") && document.querySelector("#original_post_status")?.value !== "publish") document.querySelector("#publish, .editor-post-publish-button__button")?.click();'),
     js('const end = Date.now() + 5000; while (Date.now() < end) { const button = document.querySelector(".editor-post-publish-panel .editor-post-publish-button"); if (button) { button.click(); break; } if (document.querySelector("#message.updated") || document.body.innerText.includes("Switch to draft")) break; await new Promise(r => setTimeout(r, 100)); }'),
     # Block editor 6.6+ confirms with a snackbar and no longer offers "Switch to draft".
     wait('#message.updated, .editor-post-publish-panel__postpublish, .components-snackbar:has-text("published"), button:has-text("Switch to draft")'), observe('published')], staff=26031)

FORM = '#ec-ticket-setup'

def stripe_boundary(key):
    # Keep the real form, validation, request and response; route only the known
    # fake Stripe destination to the local provider screen before any egress
    # (the sandbox serves no HTTPS, and the product only redirects to HTTPS).
    return js('''const send = window.fetch.bind(window);
window.fetch = async (...args) => {
  const response = await send(...args);
  if (!String(args[0].url || args[0]).includes('/events/tickets/checkout') || !response.ok) return response;
  const result = await response.clone().json();
  const stripe = new URL(result.checkout_url);
  if (stripe.origin !== 'https://checkout.stripe.com' || !/^\\/c\\/pay\\/cs_ticket_night_\\d+$/.test(stripe.pathname)) return response;
  location.assign('http://shop.extrachill.com/?KEY=checkout&session=' + stripe.pathname.split('/').pop());
  // Navigation is now in progress; don't let product JS go to the live host.
  return new Promise(() => {});
};'''.replace('KEY', key))



def name(field):
    return f'{FORM} [name="{field}"]'


def tier(index, field):
    return name(f'ticket_types[{index}][{field}]')


def code(field):
    return name(f'ticket_codes[0][{field}]')


def offer(price, quantity):
    return [js(f'''const select = document.querySelector({json.dumps(name('ticket_seller'))});
    const seller = [...select.options].find(o => o.textContent.includes({json.dumps(VENUE)}));
    if (!seller) throw Error('Venue missing from ticket seller list'); select.value = seller.value;
    const enabled = document.querySelector({json.dumps(name('tickets_enabled'))}); if (!enabled.checked) enabled.click();'''),
            fill(name('ticket_quantity'), quantity), fill(tier(0, 'name'), 'GA'), fill(tier(0, 'price'), price),
            click(f'{FORM} button:has-text("Save tickets")')]


for label, price, qty in [('zero-price', '0', 5), ('negative-price', '-1', 5), ('zero-quantity', '20', 0)]:
    result = wait(f'{FORM} input:invalid') if label == 'negative-price' else wait('.notice-success, .notice-error, #error-page')
    step(label, EVENTS, login(EVENTS) + [link('setup'), wait(FORM)] + offer(price, qty) + [result,
         observe(label, '''[...document.querySelectorAll('#ec-ticket-setup input:invalid')].map(el => el.validationMessage).join(' ') || document.body.innerText'''), shot(label)])

step('configure-tickets', EVENTS, login(EVENTS) + [link('setup'), wait(FORM),
     fill(tier(1, 'name'), 'VIP'), fill(tier(1, 'price'), '40'), click(tier(1, 'hidden')),
     fill(code('code'), 'SIGNAL25'),
     fill(code('value'), 25), fill(code('max_uses'), 2)] + offer('20', 5) + [
     wait('.notice-success:has-text("Tickets saved")'), observe('offer-saved'), shot('06-configured')])

for buyer in ('Door', 'Refund'):
    key = buyer.lower()
    step(f'{key}-buyer-pays', EVENTS, [link('show'), stripe_boundary('venue_selling'), click('details:has([data-ticket-checkout]) summary'),
         observe(f'{key}-offer', 'document.querySelector("[data-ticket-checkout]").closest("details").innerText'),
         fill('[data-ticket-checkout] [name=name]', f'{buyer} Buyer'),
         fill('[data-ticket-checkout] [name=email]', f'{key}-signal-buyer@example.test'),
         click('[data-ticket-checkout] [name=terms_accepted]'), fill('[data-ticket-checkout] [name=quantity]', 0),
         click('[data-ticket-checkout] button[type=submit]'),
         observe(f'{key}-invalid-quantity', 'document.querySelector("[data-ticket-checkout] [name=quantity]").validationMessage'),
         fill('[data-ticket-checkout] [name=quantity]', 1), click('[data-ticket-checkout] button[type=submit]'),
         wait('button:has-text("Pay test order")'), observe(f'{key}-total'), click('button:has-text("Pay test order")'),
         wait('text=Your tickets are on the way'), observe(f'{key}-return'), shot(f'07-{key}-bought')], phone=True)

# Shop's totals load after the sales list; observe once they settle, whatever they show.
TOTALS_SETTLED = js('const end = Date.now() + 45000; while (document.querySelector(\'[data-sales-totals="loading"]\') && Date.now() < end) await new Promise(r => setTimeout(r, 250));')
step('seller-sees-sales', EVENTS, login(EVENTS) + [link('settings'), wait(f'h3:has-text("{SHOW}")'), TOTALS_SETTLED,
     observe('sales', f'[...document.querySelectorAll("h3")].find(h => h.innerText.includes({json.dumps(SHOW)})).parentElement.innerText'), shot('08-sales')])

step('cannot-disable-with-sales', EVENTS, login(EVENTS) + [link('setup'), click(name('tickets_enabled')),
     click(f'{FORM} button:has-text("Save tickets")'), wait('.notice-success, .notice-error, #error-page'), observe('disable-with-sales'), shot('09-sales-outstanding')])
step('edit-price-after-sale', EVENTS, login(EVENTS) + [link('setup')] + offer('22', 5) + [wait('.notice-success:has-text("Tickets saved")'), observe('edit-price')])
step('member-denied-finances', EVENTS, [link('settings'), wait('text=Only people who manage'),
     observe('member-finances', '''document.querySelector('.ec-venue-settings__shell').innerText +
       '\\nRefund controls: ' + document.querySelectorAll('.ec-venue-settings__shell button.button-danger').length'''),
     shot('10-member-finances')], staff=26032)
step('phone-check-in', EVENTS, login(EVENTS) + [link('door'),
     click('tr:has-text("Door Buyer") .ec-door-list__redeem, li:has-text("Door Buyer") .ec-door-list__redeem'),
     wait('[data-door-count=all][data-in="1"]'), observe('door-count', 'document.querySelector("[data-door-count=all]").innerText'),
     shot('11-door')], phone=True)
step('refund-other-buyer', EVENTS, login(EVENTS) + [link('settings'), wait('tr:has-text("Refund Buyer")'),
     js('window.confirm = () => true;'), click('tr:has-text("Refund Buyer") button:has-text("Refund")'),
     wait('tr:has-text("Refund Buyer"):has-text("Refunded")'), observe('refund'), shot('12-refund')])

journey = dict(schema='extrachill-network/journey/v1', id='venue-starts-selling', title='Venue Starts Selling',
               description='A new venue owner claims a scraped venue, sets up payouts, and sells and manages the first tickets.',
               sites=HOSTS, runtimeEnv={'WP_AGENT_RUNTIME': '1'},
               fixtureMuPlugins=['../ticket-night/loopback.php', '../ticket-night/stripe.php', 'browser.php'],
               seed=dict(codeFile='seed.php', timeoutMs=120000), grade=dict(codeFile='grade.php', timeoutMs=120000), steps=steps)
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2, ensure_ascii=False) + '\n')
