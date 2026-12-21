#!/usr/bin/env python3
"""Generate the rig contract. Only site entry points and sandbox tools use direct navigation."""
import json
from pathlib import Path

EVENTS, SHOP, AUTH, MAIN, COMMUNITY = (
    'events.extrachill.com', 'shop.extrachill.com', 'auth.extrachill.com',
    'extrachill.com', 'community.extrachill.com',
)
HOSTS = ','.join((EVENTS, SHOP, AUTH, MAIN, COMMUNITY))
EMAIL = 'mira-fan-tickets@example.invalid'
STEPS = []
FORM = '[data-ticket-checkout]'
SHOW = 'Harbor Satellites Live'


def js(code):
    return {'kind': 'evaluate', 'expression': '(async()=>{' + code + '})()'}


def nav(url):
    return {'kind': 'navigate', 'url': url, 'waitFor': 'load'}


def pause(ms=750):
    return {'kind': 'waitFor', 'waitFor': 'duration', 'duration': f'{ms}ms'}


def click(selector):
    return {'kind': 'click', 'selector': selector}


def follow(selector):
    # A click that navigates returns before the next document exists; let the
    # new page load before anything reads it.
    return [click(selector), pause(1500)]


def fill(selector, value):
    return {'kind': 'fill', 'selector': selector, 'value': value}


def link(text):
    return f'a:visible:text-is({json.dumps(text)}) >> nth=0'


def fixture(host, query):
    return f'http://{host}/?fan_tickets={query}'


# Every screen capture records visible text, not HTML or its JSON-LD/scripts.
SCREEN = '''const root = document.querySelector('main') || document.body;
const visible = el => !!el?.getClientRects().length && getComputedStyle(el).visibility === 'visible';
const form = document.querySelector('[data-ticket-checkout]');
const screen = {url:location.href, width:innerWidth, text:root.innerText,
  loggedIn:document.body.classList.contains('logged-in'), checkout:visible(form),
  buy:visible(form?.closest('details')?.querySelector('summary')),
  event:form?.dataset.event, quantity:form?.elements.quantity?.value,
  available:form?.elements.quantity?.max, pass:document.querySelector('.ec-rsvp-pass__code')?.innerText,
  technical:/\\b(?:rest_[a-z_]+|ticket_[a-z_]+|WP_Error)\\b|[\\[{]\\s*"(?:code|message|data)"\\s*:/i.test(document.body.innerText)};
'''


def observe(label, code='return screen;'):
    return js(SCREEN + 'const value = await (async()=>{' + code + '})();'
              "const r = await fetch('/?fan_tickets=observe', {method:'POST', body:JSON.stringify({label:"
              + json.dumps(label) + ",value})}); if (!r.ok) throw Error('Observation not stored');")


def screen(label, code='return screen;'):
    return [observe(label, code), {'kind': 'screenshot', 'name': label}]


def step(name, actions, host=EVENTS, phone=True):
    STEPS.append({'command': 'wordpress.browser-actions', 'allowFailure': True,
                  'metadata': {'kind': 'journey-browser-step', 'step': name},
                  'args': [f'url=http://{host}/', f'route-host={HOSTS}', f'allow-host={HOSTS}',
                           'network-policy=block', f'viewport={"390x844" if phone else "1280x900"}',
                           *(['is-mobile=true', 'has-touch=true'] if phone else []),
                           'step-timeout=90s', 'timeout=450s', 'capture=steps,errors,network,screenshot',
                           'steps-json=' + json.dumps(actions)]})


def listing(label, title=SHOW):
    # Look at the card before following its link. A title link is not a ticket CTA.
    return screen(label, f"const title = {json.dumps(title)};" + '''
// Listing ticket offers load after the cached page; read the cards once they settle.
for (let i = 0; i < 150 && document.querySelector('.data-machine-events-wrapper[aria-busy="true"]'); i++) await new Promise(r => setTimeout(r, 100));
const a = [...root.querySelectorAll('a')].find(a => visible(a) && a.innerText.trim() === title);
const card = a?.closest('.data-machine-event-item, article, li') || a?.parentElement;
const cta = [...(card?.querySelectorAll('a,button') || [])].find(el => visible(el) && /(?:buy|get) tickets|^tickets$/i.test(el.innerText.trim()));
const ctaPrice = cta && /(?:\\$|USD\\s*)20\\.00\\b/i.test(card.innerText);
return {...screen, showLink:a?.href, card:card?.innerText, cta:cta?.innerText, ctaLink:cta?.href, ctaPrice};
''')


def open_form():
    return js("const panel = document.querySelector('details:has([data-ticket-checkout])'); if (panel && !panel.open) panel.querySelector('summary').click();")


def snapshot(show, label, origin=''):
    return observe(label, f"return (await fetch('{origin}/?fan_tickets=snapshot&show={show}', {{cache:'no-store'}})).json();")


def enter(email=EMAIL, quantity='1'):
    return [fill(f'{FORM} [name=name]', 'Mira Rivera'), fill(f'{FORM} [name=email]', email),
            fill(f'{FORM} [name=quantity]', quantity), click(f'{FORM} [name=terms_accepted]')]


BUY = f'{FORM} button[type=submit]'


def stripe_boundary(show, double=False):
    # Keep the real form, validation, request and response; route only the known
    # fake Stripe destination to its local provider screen before any egress.
    return js(f'const show = {json.dumps(show)}; const double = {str(double).lower()};' + '''
const form = document.querySelector('[data-ticket-checkout]');
const buy = form.querySelector('button[type=submit]');
const send = window.fetch.bind(window);
window.fetch = async (...args) => {
  const response = await send(...args);
  if (!String(args[0].url || args[0]).includes('/events/tickets/checkout') || !response.ok) return response;
  const result = await response.clone().json();
  const stripe = new URL(result.checkout_url);
  if (stripe.origin !== 'https://checkout.stripe.com' || !/^\\/c\\/pay\\/cs_ticket_night_\\d+$/.test(stripe.pathname)) return response;
  location.assign('http://shop.extrachill.com/?fan_tickets=stripe&show=' + show + '&session=' + stripe.pathname.split('/').pop());
  // Navigation is now in progress; don't let product JS go to the live host.
  return new Promise(() => {});
};
if (double) { buy.click(); buy.click(); }
''')


def calendar():
    return [nav(f'http://{EVENTS}/'), *follow('a:visible[href$="/all"], a:visible[href$="/all/"] >> nth=0')]


def from_calendar(title=SHOW):
    return [*calendar(), *follow(link(title))]


for surface, name in [('calendar', None), ('venue', 'Lantern Room'), ('artist', 'Harbor Satellites')]:
    actions = calendar()
    if name == 'Lantern Room':
        actions += follow(link(name))
    elif name:
        actions += [*follow(link(SHOW)), *follow('.event-recurring-hub-link a')]
    # Click the ticket CTA if present; otherwise exercise the visible show link
    # independently so the missing CTA doesn't block the buyer cases.
    actions += listing(surface) + [js(f'const title = {json.dumps(SHOW)};' + '''
const root = document.querySelector('main') || document.body;
const a = [...root.querySelectorAll('a')].find(a => a.getClientRects().length && a.innerText.trim() === title);
const card = a?.closest('.data-machine-event-item, article, li') || a?.parentElement;
const cta = [...(card?.querySelectorAll('a,button') || [])].find(el => el.getClientRects().length && /(?:buy|get) tickets|^tickets$/i.test(el.innerText.trim()));
// With nothing to follow, mark the listing so the step records where the fan is stuck.
if (cta || a) (cta || a).click(); else document.body.dataset.fanStuck = '1';
'''), {'kind': 'waitFor', 'selector': 'body.single-data_machine_events, body[data-fan-stuck]', 'timeout': '60s'}, open_form(), *screen(surface + '-checkout')]
    step('discover-' + surface, actions)

step('validation', [*from_calendar(), open_form(), *enter('not-an-email'), click(BUY),
                    *screen('invalid-email', "const field=form.elements.email; return {...screen, invalid:field.validity.typeMismatch, focused:field===document.activeElement, message:field.validationMessage};"),
                    fill(f'{FORM} [name=email]', EMAIL), fill(f'{FORM} [name=quantity]', '5'), click(BUY),
                    *screen('invalid-quantity', "const field=form.elements.quantity; return {...screen, invalid:field.validity.rangeOverflow, focused:field===document.activeElement, message:field.validationMessage};"),
                    snapshot('main', 'after-validation', f'http://{SHOP}')])

step('pay-and-refresh', [*from_calendar(), open_form(), *enter(quantity='2'), *screen('before-stripe', "return {...screen, text:form.closest('details').innerText};"),
                         stripe_boundary('main', double=True), click('button[value=pay]'),
                         {'kind': 'waitFor', 'selector': 'text=Your tickets are on the way'},
                         *screen('success'), snapshot('main', 'after-pay', f'http://{SHOP}'),
                         js('location.reload();'), {'kind': 'waitFor', 'selector': 'text=Your tickets are on the way'},
                         *screen('success-refresh'),
                         snapshot('main', 'after-refresh', f'http://{SHOP}')])
step('open-mailed-pass', [nav(fixture(EVENTS, 'mail')), *screen('inbox'),
                          *follow('main article a[href*="guest-list"] >> nth=0'), pause(1000), *screen('pass')])

UNKNOWN = 'nobody-fan-tickets@example.invalid'
RECOVER = 'form[action*="recover-tickets"]'
# Cloudflare's api.js cannot load in the egress-blocked sandbox; write the
# solved-widget token it would add. The server accepts it through the
# product's Turnstile bypass seam.
TOKEN = js(f"const form = document.querySelector({json.dumps(RECOVER)}); let i = form.querySelector('[name=cf-turnstile-response]');"
           "if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = 'cf-turnstile-response'; form.appendChild(i); } i.value = 'rig-solved-widget-token';")


def inbox():
    # Sandbox mail tools: run each site's queued mail work, then open the inbox.
    return [nav(fixture(SHOP, 'drain')), nav(fixture(EVENTS, 'mail'))]


def recover(email, label):
    return [fill(f'{RECOVER} [name=email]', email), TOKEN, *follow(f'{RECOVER} button[type=submit]'),
            *screen(label, "return {...screen, status:document.querySelector('p.notice[role=status]')?.innerText};")]


step('recover-tickets', [*from_calendar(), *follow(link('Lost your tickets?')), *screen('recover-form'),
                         *recover(UNKNOWN, 'recover-unknown'), *recover(EMAIL, 'recover-known'),
                         snapshot('main', 'after-recover-request', f'http://{SHOP}'), *inbox(), *screen('recover-inbox'),
                         snapshot('main', 'after-recover', f'http://{SHOP}')])

step('cancel-and-retry', [*from_calendar('Lantern Room Matinee'), open_form(), *enter(), stripe_boundary('cancel'), click(BUY),
                          *follow(link('Back to the show')), *screen('cancel-return'),
                          snapshot('cancel', 'after-cancel', f'http://{SHOP}'),
                          open_form(), *enter(), stripe_boundary('cancel'), click(BUY),
                          {'kind': 'waitFor', 'selector': 'button[value=pay]'},
                          *screen('cancel-retry'), snapshot('cancel', 'after-retry')])

step('expiry', [*from_calendar('Lantern Room Encore'), open_form(), *enter(quantity='2'), stripe_boundary('expire'), click(BUY),
                {'kind': 'waitFor', 'selector': 'button[value=expire]'}, snapshot('expire', 'before-expiry'), click('button[value=expire]'), *screen('stripe-expired'),
                snapshot('expire', 'after-expiry'), *follow(link('Back to the show')), open_form(), *screen('expiry-return')])

for name, title in [('sold', 'Lantern Room Late Show'), ('cancelled', 'Lantern Room Showcase'), ('past', 'Lantern Room Rewind')]:
    actions = from_calendar(title)
    if name == 'past':
        # The venue calendar lists only upcoming shows; a fan opens its
        # Past Events view and follows the show from there.
        actions = [*calendar(), *follow(link('Lantern Room')),
                   *screen('venue-upcoming', "return {...screen, pastButton:visible(document.querySelector('.data-machine-events-past-btn'))};"),
                   click('a.data-machine-events-past-btn:visible'),
                   {'kind': 'waitFor', 'selector': 'a.data-machine-events-upcoming-btn', 'timeout': '60s'},
                   *screen('venue-past'), *follow(link(title))]
    step('show-' + name, [*actions, *screen(name), snapshot(name, name + '-state', f'http://{SHOP}')])

step('desktop-signup', [nav(f'http://{SHOP}/login/'), click('a[href="#tab-register"] >> nth=0'),
                        fill('#extrachill_email', EMAIL), fill('#extrachill_password', 'Fixture-Mira-2597'),
                        fill('#extrachill_password_confirm', 'Fixture-Mira-2597'), click('input[name=extrachill_register]'),
                        {'kind': 'waitFor', 'selector': 'body.logged-in', 'timeout': '60s'},
                        *screen('signup'), nav(f'http://{SHOP}/my-account/'),
                        *screen('account'), *follow(link('Tickets')), *screen('account-tickets'), snapshot('main', 'after-signup'),
                        *follow('button[name=ec_ticket_action][value=request]'), *screen('link-requested'),
                        *inbox(), *screen('link-inbox'),
                        *follow('main article:has-text("Add your tickets") a[href*="ticket-link="] >> nth=-1'),
                        *screen('link-confirm', "const b = document.querySelector('button[name=ec_ticket_action][value=confirm]'); return {...screen, confirm:visible(b), token:!!document.querySelector('[name=ticket-link]')?.value};"),
                        *follow('button[name=ec_ticket_action][value=confirm]'), *screen('account-tickets-linked'),
                        snapshot('main', 'after-link')], SHOP, False)

journey = dict(schema='extrachill-network/journey/v1', id='fan-buys-tickets', title='A fan finds a show and buys tickets',
               description='An anonymous fan uses the real Events checkout on a phone, then signs up on desktop.',
               sites=HOSTS.split(','), persona={'id': 'extra-chill-users/anonymous-fan'}, runtimeEnv={'WP_AGENT_RUNTIME': '1'},
               fixtureMuPlugins=['../ticket-night/loopback.php', '../ticket-night/stripe.php', 'browser.php'],
               seed={'codeFile': 'seed.php', 'timeoutMs': 120000}, grade={'codeFile': 'grade.php', 'timeoutMs': 120000}, steps=STEPS)
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2) + '\n')
