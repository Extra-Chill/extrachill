"""Generate the new-contributor Studio journey (run from any cwd)."""
import json
from pathlib import Path

S = 'http://studio.extrachill.com/'
TAB = '.ec-tabs__tab:has-text("%s")'
MOUNTED = '[data-ec-studio-root][data-ec-studio-mounted="true"]'
# The editor canvas is an iframe.
CANVAS = 'iframe[name="editor-canvas"] >> internal:control=enter-frame >> '
BODY = CANVAS + '.block-editor-default-block-appender__content, [data-type="core/paragraph"]'


def nav(url=S): return {'kind': 'navigate', 'url': url, 'waitFor': 'networkidle'}
def wait(sel): return {'kind': 'waitFor', 'selector': sel}
def click(sel): return {'kind': 'click', 'selector': sel}
def shot(name): return {'kind': 'screenshot', 'name': name}
def pause(ms): return {'kind': 'evaluate', 'expression': f'new Promise(r=>setTimeout(()=>r(true),{ms}))'}


def text(sel='main, #main, body'):
    return {'kind': 'evaluate', 'expression': f'(document.querySelector({json.dumps(sel)})?.innerText||"").slice(0,4000)'}


def step(name, steps, user=731, viewport='1280x900'):
    args = [f'url={S}', 'route-host=studio.extrachill.com,extrachill.com', 'network-policy=block',
            'allow-host=studio.extrachill.com,extrachill.com', f'viewport={viewport}', 'step-timeout=60s',
            'timeout=400s', 'capture=steps,console,errors,network,screenshot,dom-snapshot']
    if user:
        args += ['auth=wordpress-admin', f'auth-user-id={user}']
    args.append('steps-json=' + json.dumps(steps))
    return {'command': 'wordpress.browser-actions', 'allowFailure': True,
            'metadata': {'kind': 'journey-browser-step', 'step': name}, 'args': args}


ARTICLES = '.ec-studio-my-articles'
SUBMITTED = ARTICLES + ' tr:has-text("My First Show at the Pour House"):has(td:text-is("In review"))'
PUBLISHED = ARTICLES + ' tr:has(a:text-is("Dog Days Turned the Royal American Into a Sweatbox")):has(td:text-is("Published")):has(td:text-is("37"))'

first = [nav(), wait(MOUNTED), pause(1000), shot('d01-first-open'), text(),
         click('button:has-text("I agree")'), wait(TAB % 'Blog'), pause(5000), shot('d02-blog-empty'), text(),
         # Submit straight after typing, before autosave has made a draft.
         click(BODY + ' >> nth=0'),
         {'kind': 'type', 'selector': CANVAS + '[data-type="core/paragraph"] >> nth=0', 'value': 'I walked in not knowing the opener and walked out a fan.'},
         {'kind': 'fill', 'selector': '#ec-studio-compose-title', 'value': 'My First Show at the Pour House'},
         shot('d04-written'), click('button:has-text("Submit for Review")'),
         wait('text=Submitted for review. You can find it in My Articles.'), shot('d05-submitted'), text(),
         click(TAB % 'My Articles'), wait(SUBMITTED), wait(PUBLISHED), shot('d06-my-articles'), text()]
tabs = [nav(), wait(MOUNTED)]
tabs += [{'kind': 'evaluate', 'expression': "(()=>{[...document.querySelectorAll('button')].find(b=>/I agree/.test(b.textContent))?.click();return true})()"}, wait(TAB % 'Transcribe')]
for i, t in enumerate(['Transcribe', 'QR Codes', 'Network'], 7):
    tabs += [click(TAB % t), pause(5000), shot(f'd{i:02d}-{t.lower().replace(" ", "-")}'), text()]
for i, t in enumerate(['Growth', 'Retention', 'Conversion'], 10):
    tabs += [click(TAB % t), pause(4000), shot(f'd{i}-network-{t.lower()}'), text()]
tabs += [{'kind': 'select', 'selector': 'select:has(option[value="mine"])', 'value': 'mine'}, pause(4000),
         shot('d13-my-posts'), text()]
blank = [nav(), wait(TAB % 'Blog'), pause(4000),
         {'kind': 'fill', 'selector': '#ec-studio-compose-title', 'value': 'A Title and Nothing Else'},
         click('button:has-text("Submit for Review")'), pause(5000), shot('d03-submit-without-body'), text()]
review = [nav(S + '?tab=review'), wait(MOUNTED), pause(4000), shot('d14-review'), text(),
          nav(S + '?tab=socials'), wait(MOUNTED),
          wait('.ec-studio-pane--socials:has-text("To ask for it, contact Chris Huber or Chris Gardner.")'),
          shot('d15-socials-link'), text()]
phone = [nav(S + '?tab=my-articles'), wait(SUBMITTED), wait(PUBLISHED), shot('m01-my-articles'), text(),
         {'kind': 'evaluate', 'assert': True, 'expression': "document.documentElement.scrollWidth <= document.documentElement.clientWidth"}]
journey = {
    'schema': 'extrachill-network/journey/v1', 'id': 'studio-new-contributor',
    'title': 'A first-day contributor who has never used WordPress works in Studio',
    'description': 'Signed out, then as a new team member with no extra grants: agree to the guidelines, write and submit a first article, find it in My Articles alongside the view count for a published article, explore the other tabs, and open My Articles on a phone.',
    'sites': ['studio.extrachill.com', 'extrachill.com'], 'runtimeEnv': {'WP_AGENT_RUNTIME': '1'},
    'seed': {'codeFile': 'seed.php', 'timeoutMs': 180000},
    'grade': {'codeFile': 'grade.php', 'timeoutMs': 120000},
    'steps': [step('signed-out', [nav(), pause(1500), shot('d00-signed-out'), text()], None),
              step('first-article', first), step('tabs-and-stats', tabs), step('review-and-socials', review),
              step('blank-article', blank),
              step('phone', phone, viewport='390x844')],
}
Path(__file__).with_name('journey.json').write_text(json.dumps(journey, indent=2) + '\n')
