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


def step(name, host, actions, admin=False, phone=False):
    args = [f'url=http://{host}/', 'route-host=' + ','.join(SITES), 'allow-host=' + ','.join(SITES),
            'network-policy=block', 'viewport=' + ('390x844' if phone else '1280x900'), 'step-timeout=120s', 'timeout=720s',
            'capture=steps,console,errors,network,screenshot,dom-snapshot']
    if admin:
        args += ['auth=wordpress-admin', 'auth-user-id=1']
    if phone:
        args += ['is-mobile=true', 'has-touch=true']
    return dict(command='wordpress.browser-actions', allowFailure=True,
                metadata=dict(kind='journey-browser-step', step=name),
                args=args + ['steps-json=' + json.dumps(actions)])


# A solved Turnstile widget leaves this hidden field in its form.
TOKEN = "const form=FORM;let i=form.querySelector('[name=cf-turnstile-response]');if(!i){i=document.createElement('input');i.type='hidden';i.name='cf-turnstile-response';form.appendChild(i)}i.value='rig-solved-widget-token';"
seller_picker = "({url:location.href,event:document.querySelector('#ec-ticket-setup-page')?.dataset.eventId,options:Array.from(document.querySelectorAll('#ec-ticket-setup-page select[name=ticket_seller] option'),o=>({value:o.value,text:o.textContent.trim()})),text:document.querySelector('main')?.innerText.slice(0,1500)})"
steps = [step('artist-onboards-and-submits', LINK, [
    nav(LINK, '/join'), wait('#extrachill_email'),
    fill('#extrachill_email', EMAIL), fill('#extrachill_password', 'signalroom-tour-pass-248'),
    fill('#extrachill_password_confirm', 'signalroom-tour-pass-248'),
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
    nav(EVENTS, '/?artist_show=own-show'), observe('own-seller-picker', seller_picker),
]), step('seller-picker-control', EVENTS, [
    nav(EVENTS, '/?artist_show=control'), observe('control-seller-picker', seller_picker),
    screenshot('04-ticket-seller-picker-control'),
], admin=True), step('fan-opens-public-link-page', LINK, [
    nav(LINK, '/?artist_show=public-link'),
    observe('phone-link', "({url:location.href,width:innerWidth,link:Array.from(document.links).find(a=>a.textContent.includes('Listen to Far Signal Tour'))?.href})"),
    screenshot('05-public-link-page-phone'),
], phone=True)]

journey = dict(schema='extrachill-network/journey/v1', id='artist-sells-own-show', title='Artist sells their own show',
               description='A new artist creates a Link Page, connects payouts, and submits a show at an independent venue. A separate operator control probes the ticket seller picker.',
               sites=SITES, runtimeEnv={'WP_AGENT_RUNTIME': '1'},
               fixtureMuPlugins=['../ticket-night/loopback.php', '../ticket-night/stripe.php', 'browser.php'],
               seed=dict(codeFile='seed.php', timeoutMs=120000), steps=steps,
               grade=dict(codeFile='grade.php', timeoutMs=120000))
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2) + '\n')
