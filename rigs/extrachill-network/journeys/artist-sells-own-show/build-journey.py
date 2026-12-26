#!/usr/bin/env python3
"""Generate the browser contract consumed by the network rig."""
import json
from pathlib import Path

LINK = 'extrachill.link'
ARTIST = 'artist.extrachill.com'
SHOP = 'shop.extrachill.com'
EVENTS = 'events.extrachill.com'
SITES = [LINK, ARTIST, SHOP, EVENTS, 'extrachill.com', 'community.extrachill.com', 'auth.extrachill.com']
EMAIL = 'signalroomtour@example.test'
PASSWORD = 'signalroom-tour-pass-248'
BANDMATE = ('signalroombass@example.test', 'signalroom-bass-pass-913')
REVIEWER = 26041
TITLE = 'Far Signal Tour at Signal Room'
FORM = '.ec-event-submission__form'


def nav(host, path):
    return dict(kind='navigate', url=f'http://{host}{path}', waitFor='load')


def click(selector):
    return dict(kind='click', selector=selector)


def fill(selector, value):
    return dict(kind='fill', selector=selector, value=value)


def wait(selector):
    return dict(kind='waitFor', selector=selector, timeout='90s')


def evaluate(body):
    return dict(kind='evaluate', expression='(async()=>{' + body + '})()')


def observe(label, expression):
    return evaluate('const value = (' + expression + ');'
                    "return (await fetch('/?artist_show=observe', {method:'POST',body:JSON.stringify({label:"
                    + json.dumps(label) + ',value})})).ok;')


def screenshot(name):
    return dict(kind='screenshot', name=name)


def step(name, host, actions, admin=False, phone=False, staff=None):
    args = [f'url=http://{host}/', 'route-host=' + ','.join(SITES), 'allow-host=' + ','.join(SITES),
            'network-policy=block', 'viewport=' + ('390x844' if phone else '1280x900'), 'step-timeout=120s', 'timeout=720s',
            'capture=steps,console,errors,network,screenshot,dom-snapshot']
    if admin or staff:
        args += ['auth=wordpress-admin', f'auth-user-id={staff or 1}']
    if phone:
        args += ['is-mobile=true', 'has-touch=true']
    return dict(command='wordpress.browser-actions', allowFailure=True,
                metadata=dict(kind='journey-browser-step', step=name),
                args=args + ['steps-json=' + json.dumps(actions)])


# A solved Turnstile widget leaves this hidden field in its form.
TOKEN = "const form=FORM;let i=form.querySelector('[name=cf-turnstile-response]');if(!i){i=document.createElement('input');i.type='hidden';i.name='cf-turnstile-response';form.appendChild(i)}i.value='rig-solved-widget-token';"
# Listing ticket buttons load after the cards; the calendar is aria-busy until then.
LISTING_READY = evaluate("for (let i = 0; i < 150 && document.querySelector('.data-machine-events-wrapper[aria-busy=\"true\"]'); i++) await new Promise(r => setTimeout(r, 100));")
seller_picker = "({url:location.href,event:document.querySelector('#ec-ticket-setup-page')?.dataset.eventId,options:Array.from(document.querySelectorAll('#ec-ticket-setup-page select[name=ticket_seller] option'),o=>({value:o.value,text:o.textContent.trim()})),text:document.querySelector('main')?.innerText.slice(0,1500)})"
# The ticket ability called straight from the browser, as a bandmate could with
# their session: sell the bandmate's own show, then re-price the artist's show,
# both as the artist. Records only each response's status and error code.
SELL_AS_ARTIST = """await (async () => {
  const targets = await (await fetch('/?artist_show=targets')).json();
  const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
  const offer = {tickets_enabled: true, ticket_quantity: 10, ticket_types: [{name: 'General admission', price_minor: 500}]};
  const attempt = async (event) => {
    const response = await fetch('/wp-json/wp-abilities/v1/abilities/extrachill/set-event-perk/run', {method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/json', 'X-WP-Nonce': nonce},
      body: JSON.stringify({input: {event: String(event), ticket_seller: {type: 'artist', id: targets.artist}, ...offer}})});
    const body = await response.json().catch(() => null);
    return {status: response.status, code: body?.code ?? null};
  };
  return {targets, own_show: await attempt(targets.bandmate_event), artist_show: targets.show ? await attempt(targets.show) : null};
})()"""
steps = [step('artist-onboards-and-submits', LINK, [
    nav(LINK, '/join'), wait('#extrachill_email'),
    fill('#extrachill_email', EMAIL), fill('#extrachill_password', PASSWORD),
    fill('#extrachill_password_confirm', PASSWORD),
    # Simulate the unavailable CAPTCHA provider: the network-blocked widget
    # never mints a token, so hand the form one like a solved widget would.
    evaluate(TOKEN.replace('FORM', "document.querySelector('#extrachill_email').form")),
    click('input[name=extrachill_register]'), wait('#onboarding-username'),
    fill('#onboarding-username', 'signalroomtour'), click('#onboarding-submit'),
    wait('#ec-artist-name'), fill('#ec-artist-name', 'Far Signal Tour'),
    click("button[type=submit]:has-text('Create Artist Profile')"),
    wait('[data-link-page-setup-state="create"]'),
    click('[data-link-page-setup-state="create"] button[type=submit]'), wait('.ec-editor'),
    click(".ec-lpe-tabs [role=tab]:has-text('Links')"), click("button:has-text('Add Section')"),
    click("button:has-text('Add Link') >> nth=-1"),
    fill('input[aria-label="Link title"] >> nth=-1', 'Listen to Far Signal Tour'),
    fill('input[aria-label="Link URL"] >> nth=-1', 'https://farsignaltour.bandcamp.com'),
    click("button:has-text('Save changes')"), wait("button:text-is('Saved')"),
    observe('link-editor', "({url:location.href,link:document.querySelector('.ec-editor__header a')?.href})"),
    screenshot('01-artist-link-editor'),
    nav(SHOP, '/manage/'), click("[role=tab]:has-text('Payments')"),
    wait('#ec-asm-seller-agreement'), observe('payout-start', "document.querySelector('.ec-asm__stripe').innerText"),
    click('#ec-asm-seller-agreement'), click("button:has-text('Connect payouts')"),
    click("button:has-text('Finish test payout setup')"), wait('#ec-shop-manager-root'),
    click("[role=tab]:has-text('Payments')"), wait(".ec-asm__stripe-status li:has-text('Can receive payments: yes')"),
    observe('payout-ready', "document.querySelector('.ec-asm__stripe-status').innerText"), screenshot('02-payouts-ready'),
    nav(ARTIST, '/manage-artist/'), click("[role=tab]:has-text('Shows')"), click("a:text-is('Add a show')"),
    wait(FORM), fill(FORM + ' [name=event_title]', TITLE),
    evaluate("const input=document.querySelector('input[name=event_date]');input.value=await (await fetch('/?artist_show=date')).json();input.dispatchEvent(new Event('change',{bubbles:true}));"),
    fill(FORM + ' [name=event_time]', '20:00'), fill(FORM + ' [name=venue_name]', 'Signal Room DIY'),
    click('.ec-event-submission__venue-suggestion:has-text("Signal Room DIY")'),
    fill(FORM + ' [name=event_lineup]', 'Far Signal Tour'),
    # Simulate the unavailable CAPTCHA provider, not the submission request.
    evaluate(TOKEN.replace('FORM', "document.querySelector('.ec-event-submission__form')")),
    click(FORM + ' button[type=submit]'),
    wait(FORM + ':not(.is-loading) .ec-event-submission__status:not(:empty)'),
    observe('submission', "document.querySelector('.ec-event-submission__status').innerText"),
    screenshot('03-submission-receipt'),
]), step('seller-picker-control', EVENTS, [
    nav(EVENTS, '/?artist_show=control'), observe('control-seller-picker', seller_picker),
    screenshot('04-ticket-seller-picker-control'),
], admin=True), step('fan-opens-public-link-page', LINK, [
    nav(LINK, '/?artist_show=public-link'),
    observe('phone-link', "({url:location.href,width:innerWidth,link:Array.from(document.links).find(a=>a.textContent.includes('Listen to Far Signal Tour'))?.href})"),
    screenshot('05-public-link-page-phone'),
], phone=True)]



def go(key, host=EVENTS):
    """Navigation helper: lands on a real product screen that checks its own permissions."""
    return nav(host, '/?artist_show=' + key)


# The login form already holds `form`; reuse it for the solved-widget token.
LOGIN_TOKEN = TOKEN.replace('const form=FORM;', '')


def login(host, email=EMAIL, password=PASSWORD):
    return [nav(host, '/login/'), evaluate(f"""if (document.body.classList.contains('logged-in')) return;
      const end = Date.now() + 30000;
      while (!document.querySelector('#loginform') && Date.now() < end) await new Promise(r => setTimeout(r, 150));
      const form = document.querySelector('#loginform');
      if (!form) throw Error('Login form did not appear');
      for (const [selector, value] of [['#user_login', {json.dumps(email)}], ['#user_pass', {json.dumps(password)}]]) {{
        const input = form.querySelector(selector);
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', {{bubbles:true}}));
      }}
      {{ {LOGIN_TOKEN} }}
      form.querySelector('[type=submit]').click();"""), wait('body.logged-in')]


def settle(ms=1500):
    return evaluate(f'await new Promise(r => setTimeout(r, {ms}));')


# What a person reads on the page, plus every link they could follow.
PAGE = ("({url:location.href,text:(document.querySelector('main')||document.body).innerText.slice(0,4000),"
        "links:Array.from(document.querySelectorAll('main a[href], .ec-link-page a[href], .extrch-link-page-container a[href], a.button-1, a.button-2'),a=>({text:a.innerText.trim().slice(0,120),url:a.href})).slice(0,80)})")
SETUP = '#ec-ticket-setup'

def stripe_boundary(key):
    # Keep the real form, validation, request and response; route only the known
    # fake Stripe destination to the local provider screen before any egress
    # (the sandbox serves no HTTPS, and the product only redirects to HTTPS).
    return evaluate('''const send = window.fetch.bind(window);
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

CHECKOUT = '[data-ticket-checkout]'

steps.append(step('staff-publishes-show', EVENTS, [
    go('review'),
    # The classic or block editor may own the edit screen depending on DME.
    wait('#publish, .editor-post-publish-button__button, button:has-text("Switch to draft")'),
    observe('review-screen', PAGE),
    evaluate('if (!document.body.innerText.includes("Switch to draft") && document.querySelector("#original_post_status")?.value !== "publish") document.querySelector("#publish, .editor-post-publish-button__button")?.click();'),
    evaluate('const end = Date.now() + 5000; while (Date.now() < end) { const button = document.querySelector(".editor-post-publish-panel .editor-post-publish-button"); if (button) { button.click(); break; } if (document.querySelector("#message.updated") || document.body.innerText.includes("Switch to draft")) break; await new Promise(r => setTimeout(r, 100)); }'),
    # Block editor 6.6+ confirms with a snackbar and no longer offers "Switch to draft".
    wait('#message.updated, .editor-post-publish-panel__postpublish, .components-snackbar:has-text("published"), button:has-text("Switch to draft")'),
    observe('published', PAGE), screenshot('05-staff-published'),
], staff=REVIEWER))

steps.append(step('artist-sets-up-tickets', EVENTS, login(EVENTS) + [
    go('show'), observe('own-show-page', PAGE), screenshot('06-own-show-page'),
    click('a:text-is("Set up tickets")'), wait(SETUP),
    observe('own-seller-picker', seller_picker),
    evaluate(f"""const select = document.querySelector('{SETUP} [name=ticket_seller]');
      const seller = [...select.options].find(o => o.textContent.includes('Far Signal Tour'));
      if (!seller) throw Error('The artist is missing from the ticket seller list');
      select.value = seller.value; select.dispatchEvent(new Event('change', {{bubbles:true}}));
      const enabled = document.querySelector('{SETUP} [name=tickets_enabled]'); if (!enabled.checked) enabled.click();"""),
    fill(f'{SETUP} [name=ticket_quantity]', '50'),
    fill(f'{SETUP} [name="ticket_types[0][name]"]', 'General admission'),
    fill(f'{SETUP} [name="ticket_types[0][price]"]', '15'),
    click(f'{SETUP} button:has-text("Save tickets")'),
    wait('.notice-success, .notice-error, #error-page'),
    observe('tickets-saved', PAGE), screenshot('07-tickets-saved'),
]))

# The artist turns on Upcoming Shows in the Link Page editor (free, nothing to type).
steps.append(step('artist-lists-show-on-link-page', ARTIST, login(ARTIST) + [
    nav(ARTIST, '/manage-link-page/'), wait('.ec-editor'),
    evaluate("""const until = async (find) => { const end = Date.now() + 20000; let el; while (!(el = find()) && Date.now() < end) await new Promise(r => setTimeout(r, 200)); return el; };
      const tab = [...document.querySelectorAll('.ec-lpe-tabs [role=tab]')].find(t => /^links$/i.test(t.innerText.trim()));
      if (tab) tab.click();
      const row = await until(() => [...document.querySelectorAll('.ec-lpe-source-switch')].find(r => r.innerText.includes('Upcoming Shows') && !r.querySelector('input[disabled]')));
      if (!row) return;
      if (!row.querySelector('input[role=switch]').checked) row.querySelector('label').click();
      await until(() => row.querySelector('input[role=switch]').checked && !/Saving/.test(row.innerText) && /^On/.test(row.querySelector('.ec-lpe-source-switch__status')?.innerText.trim() || ''));"""),
    observe('link-layout', "({url:location.href,tabs:[...document.querySelectorAll('.ec-lpe-tabs [role=tab]')].map(t=>t.innerText.trim()),switches:[...document.querySelectorAll('.ec-lpe-source-switch')].map(r=>({label:r.querySelector('label')?.innerText.trim(),on:!!r.querySelector('input[role=switch]')?.checked,status:r.querySelector('.ec-lpe-source-switch__status')?.innerText.trim()})),text:document.querySelector('.ec-editor')?.innerText.slice(0,2500)})"),
    screenshot('08-link-page-shows'),
]))

steps.append(step('fan-discovers-and-buys', EVENTS, [
    nav(LINK, '/?artist_show=public-link'), observe('discover-link-page', PAGE), screenshot('09-link-page-phone'),
    go('profile', ARTIST), observe('discover-artist-profile', PAGE), screenshot('10-artist-profile-phone'),
    nav(EVENTS, '/venue/signal-room-diy/'), LISTING_READY, observe('discover-events-listing', PAGE), screenshot('11-events-listing-phone'),
    click(f'main a:has-text("{TITLE}") >> nth=0'), wait(f'details:has({CHECKOUT}) summary'),
    stripe_boundary('artist_show'),
    click(f'details:has({CHECKOUT}) summary'),
    observe('buyer-offer', f"({{url:location.href,text:document.querySelector('{CHECKOUT}').closest('details').innerText}})"),
    fill(f'{CHECKOUT} [name=name]', 'Phone Fan'), fill(f'{CHECKOUT} [name=email]', 'phone-fan@example.test'),
    click(f'{CHECKOUT} [name=terms_accepted]'), fill(f'{CHECKOUT} [name=quantity]', '2'),
    click(f'{CHECKOUT} button[type=submit]'),
    wait('button:has-text("Pay test order")'), observe('buyer-total', PAGE), click('button:has-text("Pay test order")'),
    wait('text=Your tickets are on the way'), observe('buyer-return', PAGE), screenshot('12-phone-paid'),
], phone=True))

# Shop totals load after the sales list; wait for them before reading the page.
TOTALS_SETTLED = evaluate("const end = Date.now() + 45000; while (document.querySelector('[data-sales-totals=\"loading\"]') && Date.now() < end) await new Promise(r => setTimeout(r, 250));")

# The artist follows their own links: Manage Artist > Shows > See ticket sales,
# then the show's Door list (extrachill#2671).
steps.append(step('artist-sees-sales-and-door', EVENTS, login(EVENTS) + [
    go('show'), observe('artist-show-after-sale', PAGE),
] + login(ARTIST) + [
    nav(ARTIST, '/manage-artist/'), click("[role=tab]:has-text('Shows')"),
    wait("a:has-text('See ticket sales')"), click("a:has-text('See ticket sales')"),
    wait('.ec-venue-settings__root h3, main .notice'), TOTALS_SETTLED,
    observe('artist-ticket-sales', PAGE), screenshot('13-artist-ticket-sales'),
    click("main a:text-is('Door list') >> nth=0"), settle(),
    observe('artist-door', PAGE), screenshot('13-artist-door'),
] + login(SHOP) + [
    nav(SHOP, '/manage/'), wait('#ec-shop-manager-root'),
    click("[role=tab]:has-text('Orders')"), settle(3000), observe('artist-shop-orders', PAGE),
    click("[role=tab]:has-text('Payments')"), settle(3000), observe('artist-shop-payments', PAGE), screenshot('14-artist-shop'),
]))

steps.append(step('artist-invites-bandmate', ARTIST, login(ARTIST) + [
    nav(ARTIST, '/manage-artist/'), click("[role=tab]:has-text('Profile Managers')"),
    wait('input[placeholder="Search users or enter email"]'),
    fill('input[placeholder="Search users or enter email"]', BANDMATE[0]), settle(800),
    click('button:has-text("Send Invite")'), wait('.ec-am__list-item:has-text("Pending"), .notice-error, [role=alert]'),
    observe('bandmate-invited', PAGE), screenshot('15-bandmate-invited'),
]))

steps.append(step('bandmate-joins', ARTIST, login(ARTIST, *BANDMATE) + [
    go('inbox', ARTIST), observe('bandmate-inbox', PAGE),
    click('main article a:has-text("Accept invitation") >> nth=-1'), settle(),
    observe('bandmate-accepted', PAGE),
    go('profile', ARTIST), observe('bandmate-show', PAGE), screenshot('16-bandmate-profile'),
] + login(SHOP, *BANDMATE) + [
    # Shop manager, or the notice explaining why it is not available.
    nav(SHOP, '/manage/'), wait('#ec-shop-manager-root, .notice >> nth=0'), settle(2000),
    evaluate("[...document.querySelectorAll('[role=tab]')].find(t => t.innerText.includes('Payments'))?.click();"), settle(3000),
    observe('bandmate-money', PAGE), screenshot('17-bandmate-shop'),
] + login(EVENTS, *BANDMATE) + [
    go('door'), settle(), observe('bandmate-door', PAGE),
    # On the show the bandmate submitted themselves, they try to sell as the
    # artist: first the seller list, then the ticket ability directly
    # (extrachill#2672). Both must refuse; the grade checks nothing was saved.
    go('bandmate-setup'), settle(), observe('bandmate-seller-picker', seller_picker), screenshot('18-bandmate-ticket-setup'),
    observe('bandmate-sell-as-artist', SELL_AS_ARTIST),
]))

journey = dict(schema='extrachill-network/journey/v1', id='artist-sells-own-show', title='Artist sells their own show',
               description='A new artist creates a Link Page, connects payouts, submits a show at an independent venue, and after editorial review sells it: ticket setup, discovery, a phone sale, sales and door, and a bandmate without finances.',
               sites=SITES, runtimeEnv={'WP_AGENT_RUNTIME': '1'},
               fixtureMuPlugins=['../ticket-night/loopback.php', '../ticket-night/stripe.php', '../ticket-night/owner-projections.php', 'browser.php'],
               seed=dict(codeFile='seed.php', timeoutMs=120000), steps=steps,
               grade=dict(codeFile='grade.php', timeoutMs=120000))
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2) + '\n')
