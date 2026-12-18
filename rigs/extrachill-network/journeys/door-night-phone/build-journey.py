#!/usr/bin/env python3
"""Generate journey.json for door-night-phone (extrachill#2362).

Run from this directory: python3 build-journey.py > journey.json

Every browser step is one phone: 390x844 with touch (one 360x780 pass),
door staff in dark mode. What each phone SAW is posted to the sandbox
evidence sink (door-fixture.php, `?ec_door_observe=1`) so grade.php can
hold it against the passes and check-ins tables.
"""

import json

HOST = "events.extrachill.com"
BASE = "http://" + HOST
DOOR = BASE + "/events/door-night-little-stranger-damn-skippy/guest-list/"

OWNER, MANAGER, STAFF, OFF, NEW = 2361, 2362, 2363, 2364, 2365

# Shared page helpers, inlined into every observation (a navigation wipes
# window state, so nothing can be installed once).
H = r"""
const Q=(s,r)=>(r||document).querySelector(s);
const QA=(s,r)=>[...(r||document).querySelectorAll(s)];
const T=e=>e?(e.innerText||e.textContent||'').replace(/\s+/g,' ').trim():'';
const vis=e=>!!e&&e.getClientRects().length>0&&getComputedStyle(e).visibility!=='hidden';
const rgb=c=>{const m=String(c).match(/[\d.]+/g)||[0,0,0,0];return {r:+m[0],g:+m[1],b:+m[2],a:m[3]===undefined?1:+m[3]}};
const lum=c=>{const f=v=>{v/=255;return v<=0.03928?v/12.92:Math.pow((v+0.055)/1.055,2.4)};return 0.2126*f(c.r)+0.7152*f(c.g)+0.0722*f(c.b)};
const bgOf=e=>{for(let n=e;n&&n.nodeType===1;n=n.parentElement){const c=rgb(getComputedStyle(n).backgroundColor);if(c.a>0.5)return c}const b=rgb(getComputedStyle(document.body).backgroundColor);return b.a>0.5?b:(matchMedia('(prefers-color-scheme: dark)').matches?{r:0,g:0,b:0,a:1}:{r:255,g:255,b:255,a:1})};
const opOf=e=>{let o=1;for(let n=e;n&&n.nodeType===1;n=n.parentElement){o*=+getComputedStyle(n).opacity}return o};
const contrast=e=>{if(!e)return null;const s=getComputedStyle(e);const bg=bgOf(e);const t=rgb(s.color);const a=t.a*opOf(e);const m={r:t.r*a+bg.r*(1-a),g:t.g*a+bg.g*(1-a),b:t.b*a+bg.b*(1-a)};const L1=lum(m),L2=lum(bg);return {ratio:Math.round(((Math.max(L1,L2)+0.05)/(Math.min(L1,L2)+0.05))*100)/100,fontPx:parseFloat(s.fontSize),weight:s.fontWeight,color:s.color,bg:'rgb('+bg.r+','+bg.g+','+bg.b+')',opacity:Math.round(opOf(e)*100)/100}};
const rows=()=>QA('.ec-door-list__row').filter(vis);
const rowName=r=>T(Q('.ec-door-list__name',r));
const rowInfo=r=>{if(!r)return null;const btns=QA('button,summary,a',r).filter(vis);const state=btns.find(b=>/checked in/i.test(T(b)))||Q('.ec-door-list__count',r);return {name:rowName(r),status:T(Q('.ec-door-list__status',r)),text:T(r),buttons:btns.map(b=>T(b)),disabled:btns.filter(b=>b.disabled).map(b=>T(b)),in:r.hasAttribute('data-door-in'),check:vis(Q('.ec-door-list__check',r)),title:(QA('[title]',r).map(x=>x.title).join(' | ')||null),stateContrast:contrast(state),nameContrast:contrast(Q('.ec-door-list__name',r)),statusContrast:contrast(Q('.ec-door-list__status',r)),rowContrast:contrast(r)}};
const rowFor=n=>rows().find(r=>rowName(r).replace(/^\W+/,'')===n)||rows().find(r=>rowName(r).includes(n));
const header=()=>{const c=Q('[data-door-count="all"]');const t=Q('.ec-door-header__title');return {title:T(t),titleTop:t?Math.round(t.getBoundingClientRect().top):null,when:T(Q('[data-host-screen-when]')),status:T(Q('[data-guest-list-status]')),count:T(c),in:c?+c.dataset.in:null,total:c?+c.dataset.total:null,setupLink:!!Q('[data-door-setup-link]'),filterStatus:T(Q('[data-door-list-filter-status]')),filterStatusContrast:contrast(Q('[data-door-list-filter-status]'))}};
const sections=()=>QA('[data-door-section]').map(s=>{const c=Q('[data-door-count="section"]',s);return {name:T(Q('.ec-door-section__name',s)),count:T(c),in:c?+c.dataset.in:null,total:c?+c.dataset.total:null,hidden:s.hidden,open:s.open,rows:QA('.ec-door-list__row',s).length}});
const find=q=>{const i=Q('.ec-door-header__search');if(!i)return false;i.value=q;i.dispatchEvent(new Event('input',{bubbles:true}));return true};
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
const armDoor=()=>{if(!window.fetch.__dnp){const f=window.fetch;const w=function(u){if(!String(u&&u.url||u).includes('redeem-event-pass'))return f.apply(this,arguments);window.__dnpSent=(window.__dnpSent||0)+1;const p=f.apply(this,arguments);const d=()=>{window.__dnpDone=(window.__dnpDone||0)+1};p.then(d,d);return p};w.__dnp=1;window.fetch=w}window.__dnpMark=window.__dnpSent||0;return true};
const doorBusy=()=>QA('.ec-door-list__row').filter(vis).some(r=>QA('.ec-door-list__redeem,[data-door-undo]',r).some(b=>vis(b)&&b.disabled));
const doorSettle=async ms=>{const t=Date.now();while(Date.now()-t<(ms||30000)){const sent=(window.__dnpSent||0)-(window.__dnpMark||0);const open=(window.__dnpSent||0)-(window.__dnpDone||0);if((sent>0||Date.now()-t>1500)&&open<=0&&!doorBusy()){await sleep(150);if(!doorBusy())return true}await sleep(100)}return false};
const classesInCss=()=>{const s=new Set();const walk=rules=>{for(const r of rules){if(r.selectorText)(r.selectorText.match(/\.[A-Za-z0-9_-]+/g)||[]).forEach(c=>s.add(c.slice(1)));if(r.cssRules)walk(r.cssRules)}};for(const sh of document.styleSheets){try{walk(sh.cssRules)}catch(e){}}return s};
const audit=(scope)=>{const root=Q(scope||'main')||document.body;const W=document.documentElement.clientWidth;const over=QA('*',root).filter(e=>vis(e)&&e.getBoundingClientRect().right>W+1&&getComputedStyle(e).position!=='fixed').slice(0,8).map(e=>({tag:e.tagName.toLowerCase(),cls:String(e.className||'').slice(0,80),right:Math.round(e.getBoundingClientRect().right),text:T(e).slice(0,40)}));const taps=QA('a[href],button,input:not([type=hidden]),select,textarea,summary,[role=button],[role=switch]',root).filter(e=>vis(e)&&!e.closest('[hidden]')).map(e=>{const r=e.getBoundingClientRect();return {tag:e.tagName.toLowerCase(),text:(T(e)||e.getAttribute('aria-label')||e.placeholder||e.type||'').slice(0,40),cls:String(e.className||'').slice(0,60),w:Math.round(r.width),h:Math.round(r.height)}}).filter(t=>t.w>0&&(t.h<44||t.w<44));const css=classesInCss();const used=new Set();QA('[class]',root).forEach(e=>String(e.className.baseVal!==undefined?e.className.baseVal:e.className).split(/\s+/).filter(Boolean).forEach(c=>used.add(c)));return {width:W,scrollWidth:document.documentElement.scrollWidth,overflow:document.documentElement.scrollWidth>W+1,overflowing:over,smallTaps:taps,errors:(window.__ecDoorErrors||[]).slice(0,10),unstyledClasses:[...used].filter(c=>!css.has(c)).sort(),dark:matchMedia('(prefers-color-scheme: dark)').matches,bodyBg:getComputedStyle(document.body).backgroundColor}};
"""


def observe(label, body):
    """An evaluate step that records `body`'s value under `label`."""
    expr = (
        "(async()=>{" + H + "let v;try{v=await (async()=>{" + body + "})()}catch(e){v='ERR:'+e.message}"
        "try{await fetch('/?ec_door_observe=1',{method:'POST',headers:{'content-type':'application/json'},credentials:'same-origin',"
        "body:JSON.stringify({label:" + json.dumps(label) + ",url:location.href,value:v})})}catch(e){}return true})()"
    )
    return {"kind": "evaluate", "expression": expr}


def js(body):
    return {"kind": "evaluate", "expression": "(async()=>{" + H + body + "})()"}


def nav(url, wait=None):
    out = [{"kind": "navigate", "url": url, "waitFor": "load"}]
    if wait:
        out.append({"kind": "waitFor", "selector": wait, "timeout": "20s"})
    out.append(pause(800))
    return out


def go(key, wait=None):
    return nav(BASE + "/?ec_door_go=" + key, wait)


def pause(ms):
    return {"kind": "waitFor", "waitFor": "duration", "duration": f"{ms}ms"}


def shot(name, full=False):
    return {"kind": "screenshot", "name": name, "fullPage": full}


def fill(selector, value):
    return {"kind": "fill", "selector": selector, "value": value}


SEARCH = ".ec-door-header__search"
REDEEM = ".ec-door-list__row:visible .ec-door-list__redeem:visible >> nth=0"


def typed(name):
    """Door staff type a name into Find a name, as a phone keyboard would."""
    return [fill(SEARCH, name), pause(400)]


# A door tap is settled (extrachill#2438) once every redeem-event-pass
# request it sent has answered and no visible row's Check in or Undo is
# still disabled for an in-flight request. armDoor() counts the requests;
# it must run on the page before the tap. Bounded at 30s: a tap that never
# settles is observed as it stands and graded as a finding.
ARM = js("return armDoor()")


def settle(ms=30000):
    return js(f"return await doorSettle({ms})")


def tap_redeem(times=1):
    out = []
    for _ in range(times):
        out += [ARM, {"kind": "click", "selector": REDEEM}, settle()]
    return out


# Tap the first visible Check in, if there is one.
SOFT_REDEEM = "armDoor();const b=QA('.ec-door-list__row .ec-door-list__redeem').find(vis);if(b)b.click();return !!b"

def until(cond, ms=30000):
    """Poll `cond` (a JS expression) every 100ms, up to `ms`."""
    return js(f"const t=Date.now();while(Date.now()-t<{ms}){{if({cond})return true;await sleep(100)}}return false")


# A form post or link that leaves the page (extrachill#2651): mark the page
# before the tap, then wait for a document without the mark, so nothing is
# read from the page being left or one still rendering. If no navigation
# ever starts, the mark drops after 45s and the page is observed as it is.
LEAVE = "document.documentElement.setAttribute('data-dnp-stale','');setTimeout(()=>document.documentElement.removeAttribute('data-dnp-stale'),45000);"


def left(ready="body"):
    return [
        {"kind": "waitFor", "selector": "html:not([data-dnp-stale]) " + ready, "timeout": "55s"},
        {"kind": "waitFor", "waitFor": "load"},
    ]


def step(name, user, actions, viewport="390x844", dark=False, timeout="420s"):
    args = [
        "url=" + BASE + "/",
        "route-host=" + HOST,
        "allow-host=" + HOST,
        "network-policy=block",
        "viewport=" + viewport,
        "is-mobile=true",
        "has-touch=true",
    ]
    if user:
        args += ["auth=wordpress-admin", f"auth-user-id={user}"]
    if dark:
        args.append('browser-environment-json={"colorScheme":"dark"}')
    args += [
        "step-timeout=60s",
        "timeout=" + timeout,
        "capture=steps,console,errors,network,screenshot",
        "steps-json=" + json.dumps(actions),
    ]
    return {
        "command": "wordpress.browser-actions",
        "allowFailure": True,
        "metadata": {"kind": "journey-browser-step", "step": name},
        "args": args,
    }


DOOR_WAIT = ".ec-door-list"
# What the Venue Settings page shows a door staffer: its tabs, the Door
# panel's shows, and the size of each show's Check in link.
DOOR_TAB_SEEN = (
    "const shows=QA('[data-door-show]');"
    "return {url:location.href,tabs:QA('[role=tab],.ec-venue-settings__tabs button,nav button').filter(vis).map(T).slice(0,12),"
    "shows:shows.map(s=>{const a=Q('a',s);const r=a?a.getBoundingClientRect():null;return {text:T(s),tonight:/tonight/i.test(T(s)),href:a?a.href:null,link:r?{w:Math.round(r.width),h:Math.round(r.height),top:Math.round(r.top+scrollY)}:null}}),"
    "notices:QA('.notice').filter(vis).map(T).slice(0,4),body:T(Q('main')||document.body).slice(0,400),audit:audit()}"
)
ROW_OF = "return rowInfo(rowFor({n}))"
# Where a search's answer lands (extrachill#2409): the first visible row, or
# the Not on the list notice, must sit fully inside the 390x844 viewport.
FOLD = (
    "const box=e=>{if(!e||!vis(e))return null;const r=e.getBoundingClientRect();return {top:Math.round(r.top),bottom:Math.round(r.bottom),height:Math.round(r.height)}};"
    "const s=Q('.ec-door-header__search');const t=Q('[data-door-scan-toggle]');"
    "return {query:s?s.value:null,viewportH:innerHeight,scrollY:Math.round(scrollY),search:box(s),scanButton:box(t),sameRow:!!(s&&t&&vis(t)&&Math.abs(s.getBoundingClientRect().top-t.getBoundingClientRect().top)<24),"
    "scanFieldVisible:vis(Q('#ec-door-scan')),firstRow:rows()[0]?Object.assign({name:rowName(rows()[0])},box(rows()[0])):null,notOnList:box(Q('[data-door-list-filter-status]'))}"
)

steps = []

# 1. Open the show from a link, then from Venue Settings > Door.
steps.append(step("door-opens-show", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    observe("p01-first-look", "return {header:header(),sections:sections(),rows:rows().length,scan:!!Q('[data-door-scan]'),firstRowTop:rows()[0]?Math.round(rows()[0].getBoundingClientRect().top):null,viewportH:innerHeight,audit:audit()}"),
    shot("p01-door-first-look"),
    *go("venuesettings"),
    js("for(let i=0;i<40&&!Q('[data-door-show]');i++){await sleep(500)}const s=Q('[data-door-show]');if(s)s.scrollIntoView({block:'center'});return !!s"),
    pause(500),
    observe("p01-door-tab", DOOR_TAB_SEEN),
    shot("p01-venue-settings-door-tab"),
    js(LEAVE + "const s=QA('[data-door-show]').find(x=>/tonight/i.test(T(x)))||QA('[data-door-show]')[0];const a=s&&Q('a',s);if(a)a.click();return !!a"),
    *left(),
    observe("p01-from-door-tab", "return {url:location.href,door:!!Q('.ec-door-list'),header:header()}"),
], dark=True))

# 2. Search.
searches = [
    ("riv", "partial"), ("rivera", "last-name"), ("jose", "accent-free"), ("José", "accent"),
    ("o'brien", "apostrophe"), ("o\u2019brien", "smart-apostrophe"), ("obrien", "no-apostrophe"),
    ("Sam Rivra", "typo"), ("Zed Nobody", "no-match"), ("", "cleared"), ("Featherstonehaugh", "long-name"),
]
search_actions = [*nav(DOOR, DOOR_WAIT)]
for query, label in searches:
    search_actions += [
        js(f"find({json.dumps(query)});return true"),
        pause(400),
        observe(f"p02-search-{label}", (f"return {{query:'',visibleCount:rows().length,header:header(),sections:sections().filter(s=>!s.hidden).map(s=>s.name)}}" if label == "cleared" else f"return {{query:{json.dumps(query)},visible:rows().map(rowInfo),header:header(),sections:sections().filter(s=>!s.hidden).map(s=>s.name),audit:audit()}}")),
    ]
    if label in ("last-name", "no-match", "smart-apostrophe", "no-apostrophe", "long-name", "typo"):
        search_actions.append(shot(f"p02-search-{label}"))
steps.append(step("door-search", STAFF, search_actions, dark=True))

# 3 + threat model. Check in under pressure, counting taps after typing.
loop = [*nav(DOOR, DOOR_WAIT)]
loop += [*typed("Renée Dubois"), *tap_redeem(1),
         observe("p03-single", "return {row:" + ROW_OF.format(n='"Renée Dubois"')[7:] + ",taps:1,header:header()}"),
         shot("p03-single-checked-in")]
loop += [*typed("Morgan Ellis"), *tap_redeem(1),
         observe("p03-buyer-one-of-four", "return {row:rowInfo(rows()[0]),taps:1,header:header()}"),
         shot("p03-four-ticket-buyer-one-in"),
         *tap_redeem(3),
         observe("p03-buyer-rest", "return {row:rowInfo(rows()[0]),taps:3,header:header()}")]
loop += [*typed("Jake Turner"), *tap_redeem(3),
         observe("p03-plus-two", "return {row:rowInfo(rows()[0]),visible:rows().map(rowName),taps:3,header:header()}"),
         shot("p03-plus-two")]
for name, label in [("Greer Molina", "wholly"), ("Owner Friend Lee", "owner-list"), ("Skippy Roadie Ray", "band")]:
    loop += [*typed(name), *tap_redeem(1),
             observe(f"p03-section-{label}", f"return {{row:rowInfo(rowFor({json.dumps(name)})),taps:1,section:(rows()[0]&&rows()[0].closest('[data-door-section]'))?T(Q('.ec-door-section__name',rows()[0].closest('[data-door-section]'))):null}}")]
# Threat model: already in, same name, band, not on the list.
loop += [*typed("Already In Avery"),
         observe("t-already-in", "return {row:rowInfo(rowFor('Already In Avery')),taps:0,text:T(rows()[0])}"),
         observe("t-fold-already-in", FOLD),
         shot("t-already-in-avery")]
loop += [*typed("Casey Quinn"),
         observe("t-already-in-wholly", "return {row:rowInfo(rowFor('Casey Quinn')),taps:0}"),
         shot("t-already-in-wholly-ticket")]
loop += [*typed("Sam Rivera"),
         observe("t-same-name", "return {rows:rows().map(rowInfo),taps:0}"),
         shot("t-same-name-sam-rivera")]
loop += [*typed("Door Test Band"),
         observe("t-band", "return {visible:rows().map(rowInfo),filterStatus:header().filterStatus,taps:0}"),
         shot("t-with-the-band")]
loop += [*typed("Bassist Bea"),
         observe("t-band-member", "return {row:rowInfo(rows()[0]),bandCount:(T(document.body).match(/Door Test Band[^\\n]{0,40}?\\d+ of \\d+/)||[null])[0]}")]
loop += [*typed("Zed Nobody"),
         observe("t-not-on-list", "return {visible:rows().length,header:header(),taps:0}"),
         observe("t-fold-not-on-list", FOLD),
         shot("t-not-on-the-list")]
loop.append(observe("p03-loop-audit", "find('');return audit()"))
steps.append(step("door-check-in-loop", STAFF, loop, dark=True))

# 4. Double tap and two phones.
PHONE_B = "await fetch('/?ec_door_phone_b='+encodeURIComponent({n}),{{credentials:'same-origin'}})"
dbl = [*nav(DOOR, DOOR_WAIT)]
dbl += [*typed("Double Tap Dana"),
        js("armDoor();const b=Q('.ec-door-list__row:not([style*=\"none\"]) .ec-door-list__redeem');if(!b)return false;b.click();b.click();return true"),
        settle(),
        observe("p04-double-tap", "return {row:rowInfo(rowFor('Double Tap Dana')),header:header()}")]
dbl += [*typed("Venue Regular Pat"),
        js("armDoor();const b=rows()[0]&&Q('.ec-door-list__redeem',rows()[0]);if(!b)return false;b.click();b.click();return true"),
        settle(),
        observe("p04-double-tap-owner-list", "return {row:rowInfo(rows()[0])}")]
dbl += [*typed("Two Phones Taylor"),
        js(PHONE_B.format(n='"Two Phones Taylor"') + ";return true"),
        *tap_redeem(1),
        observe("p04-second-phone", "return {row:rowInfo(rowFor('Two Phones Taylor')),header:header()}"),
        shot("p04-second-phone-already-in")]
dbl += [*typed("Sam Riviera"),
        js("armDoor();const b=rows()[0]&&Q('.ec-door-list__redeem',rows()[0]);await Promise.all([" + PHONE_B.format(n='"Sam Riviera"') + ",Promise.resolve(b&&b.click())]);return true"),
        settle(),
        observe("p04-same-moment", "return {row:rowInfo(rowFor('Sam Riviera'))}")]
steps.append(step("door-double-tap-two-phones", STAFF, dbl, dark=True))

# 5 + 6. Mis-tap and walk-up. Only owners and managers may add a walk-up
# (extrachill#2408): door staff get "Not on the list" and no add button.
WALK_UP = "Walk Up Wanda"
WALK_UP_SEEN = (
    "const b=Q('[data-door-walk-up]');"
    "return {visible:rows().length,filterStatus:header().filterStatus,"
    "walkUp:{present:!!b,visible:vis(b)&&!b.hidden,label:T(b)},"
    "addForm:QA('form').filter(vis).some(f=>Q('input[name=name],input[name=names],textarea',f))}"
)
steps.append(step("door-mistap-walkup", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    *typed("Mistap Morgan"),
    observe("p05-before", "return {visible:rows().map(rowName)}"),
    *tap_redeem(1),
    observe("p05-mistap", "const r=rows();return {visible:r.map(rowInfo),undo:r.some(x=>/undo|not in|uncheck|check out/i.test(T(x)))||QA('button,a,summary').some(b=>vis(b)&&/undo|uncheck/i.test(T(b)))}"),
    shot("p05-mistap-no-undo"),
    # 6a. Door staff can't add a walk-up (extrachill#2408): only "Not on
    # the list", and the [data-door-walk-up] button is absent or hidden.
    *typed(WALK_UP),
    observe("p06-walk-up-staff", WALK_UP_SEEN),
    shot("p06-walk-up-staff-not-on-list"),
], dark=True))

# 6b. The owner adds the walk-up from her own phone and checks them in.
steps.append(step("owner-walk-up", OWNER, [
    *nav(DOOR, DOOR_WAIT),
    *typed(WALK_UP),
    observe("p06-walk-up-owner", WALK_UP_SEEN),
    shot("p06-walk-up-owner-offer"),
    js("const b=Q('[data-door-walk-up]');if(b&&vis(b))b.click();return !!b"),
    until("QA('[data-door-walk-up-result]').some(vis)"),
    observe("p06-walk-up-added", "return {result:QA('[data-door-walk-up-result]').filter(vis).map(T),header:header()}"),
    shot("p06-walk-up-owner-added"),
    *nav(DOOR, DOOR_WAIT),
    *typed(WALK_UP),
    observe("p06-walk-up-row", "const r=rowFor(" + json.dumps(WALK_UP) + ");return {rowText:T(r)}"),
], dark=True))

# 8. Network drop and a slow network.
steps.append(step("door-bad-network", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    *typed("Network Drop Nina"),
    js("window.__realFetch=window.fetch;window.fetch=(u,o)=>String(u&&u.url||u).includes('redeem-event-pass')?Promise.reject(new TypeError('Failed to fetch')):window.__realFetch(u,o);return true"),
    *tap_redeem(1),
    observe("p08-drop", "return {row:rowInfo(rowFor('Network Drop Nina')),alerts:QA('[role=alert],.notice-error').filter(vis).map(T),header:header()}"),
    shot("p08-network-drop"),
    js("window.fetch=window.__realFetch;return true"),
    *typed("Slow Signal Sid"),
    js("window.__realFetch=window.fetch;window.fetch=(u,o)=>String(u&&u.url||u).includes('redeem-event-pass')?new Promise(r=>setTimeout(r,6000)).then(()=>window.__realFetch(u,o)):window.__realFetch(u,o);armDoor();const b=Q('.ec-door-list__redeem',rows()[0]);setTimeout(()=>b&&b.click(),0);return true"),
    # Pending: the request is out (6s left on it) and the row is busy.
    until("(window.__dnpSent||0)>(window.__dnpMark||0)&&doorBusy()", 5000),
    observe("p08-slow-pending", "return {row:rowInfo(rowFor('Slow Signal Sid')),busy:QA('button[disabled]',rows()[0]).map(T)}"),
    shot("p08-slow-network-pending"),
    settle(),
    observe("p08-slow-done", "return {row:rowInfo(rowFor('Slow Signal Sid'))}"),
], dark=True))

# 7. Counts after a reload; 10. what door staff can reach.
steps.append(step("door-counts-and-limits", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    observe("p07-after-reload", "const tally=await (await fetch('/?ec_door_tally=1',{credentials:'same-origin'})).json();const sec=sections();return {header:header(),sections:sec,sectionIn:sec.reduce((n,s)=>n+(s.in||0),0),sectionTotal:sec.reduce((n,s)=>n+(s.total||0),0),tally:tally,inRows:QA('.ec-door-list__row[data-door-in]').length,allRows:QA('.ec-door-list__row').length}"),
    shot("p07-counts-after-reload"),
    observe("p10-door-staff-view", "return {setupLink:header().setupLink,ticketSetup:/ticket setup|price/i.test(T(document.body)),removeMenus:QA('.ec-door-list__menu').length,removeFor:QA('.ec-door-list__menu').slice(0,5).map(m=>rowName(m.closest('.ec-door-list__row')))}"),
    *go("setup"),
    pause(1500),
    observe("p10-setup-direct", "return {url:location.href,setup:!!Q('#ec-guest-list-setup'),forms:QA('form').length,body:T(document.body).slice(0,300)}"),
    shot("p10-door-staff-opens-setup-link"),
], dark=True))

# 9. A switched-off staffer opens the link.
NAMES_JS = "['Morgan Ellis','Sam Rivera','Jake Turner','Venue Regular Pat','Bassist Bea'].filter(n=>T(document.body).includes(n))"
steps.append(step("door-switched-off-staff", OFF, [
    *go("door"),
    pause(1000),
    observe("p09-off-door", "return {url:location.href,door:!!Q('.ec-door-list'),checkIn:QA('.ec-door-list__redeem').length,leaked:" + NAMES_JS + ",heading:T(Q('h1')),body:T(Q('main')||document.body).slice(0,400),audit:audit()}"),
    shot("p09-switched-off-staff"),
    *go("venuesettings"),
    pause(3500),
    observe("p09-off-venue-settings", "return {shows:QA('[data-door-show]').length,body:T(Q('main')||document.body).slice(0,300)}"),
], dark=True))

# 11. Setup on a phone.
OPEN_ALL = "QA('#ec-guest-list-setup details').forEach(d=>d.open=true);await sleep(300);"
steps.append(step("owner-setup-phone", OWNER, [
    *go("setup", "#ec-guest-list-setup"),
    observe("p11-setup-closed", "return {sections:QA('#ec-guest-list-setup > details').map(d=>({id:d.id,summary:T(Q('summary',d))})),audit:audit('#ec-guest-list-setup')}"),
    shot("p11-setup-closed"),
    js(OPEN_ALL + "return true"),
    observe("p11-setup-open", "return {audit:audit('#ec-guest-list-setup'),sections:QA('#ec-guest-list-setup details').map(d=>{const r=d.getBoundingClientRect();return {id:d.id,left:Math.round(r.left),right:Math.round(r.right),width:Math.round(r.width)}})}"),
    shot("p11-setup-all-open", True),
    js(LEAVE + "QA('#ec-guest-list-settings').forEach(d=>d.open=true);const f=Q('#ec-guest-list-management form');const b=f&&Q('button[type=submit],input[type=submit]',f);if(b)b.click();return !!b"),
    *left("#ec-guest-list-setup"),
    observe("p11-saved", "return {url:location.href,open:QA('#ec-guest-list-setup > details[open]').map(d=>d.id),notices:QA('.notice').filter(vis).map(T)}"),
    shot("p11-settings-saved"),
]))

# 12. Import list: paste, photo, Wholly Ticket spreadsheet twice, text file twice.
def upload(file_js, name, mime):
    return js(
        LEAVE + "const i=Q('#ec-import-file');if(!i)return false;const d=new DataTransfer();d.items.add(new File([" + file_js + "]," + json.dumps(name) + ",{type:" + json.dumps(mime) + "}));i.files=d.files;"
        "const f=i.closest('form');(Q('button[type=submit]',f)).click();return true"
    )


PNG = "await new Promise(r=>{const c=document.createElement('canvas');c.width=600;c.height=400;const x=c.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,600,400);x.fillStyle='#000';x.font='32px serif';['Photo Pam','Photo Pete +1'].forEach((n,k)=>x.fillText(n,40,80+k*60));c.toBlob(r,'image/png')})"
NOTICE = "return {url:location.href,notices:QA('#ec-import-list .notice, .notice').filter(vis).map(T).slice(0,4),review:(Q('#ec-import-names')||{}).value||''}"
TXT = json.dumps("Text File Tess\nText File Theo\n")
imports = [*go("setup", "#ec-import-list"),
           js(LEAVE + "Q('#ec-import-list').open=true;Q('#ec-import-names').value='Walk Up Wendy\\nPaste Paolo +1';Q('#ec-import-names').closest('form').querySelector('button[type=submit]').click();return true"),
           *left(), observe("p12-paste", NOTICE), shot("p12-paste-names"),
           *go("setup", "#ec-import-list"), upload(PNG, "IMG_2041.png", "image/png"),
           *left(), observe("p12-photo", NOTICE), shot("p12-photo-of-list")]
for n in (1, 2):
    imports += [*go("setup", "#ec-import-list"),
                upload("await (await fetch('/?ec_door_csv=1')).text()", "wholly-ticket-orders.csv", "text/csv"),
                *left(), observe(f"p12-wholly-{n}", NOTICE)]
imports.append(shot("p12-wholly-reupload"))
for n in (1, 2):
    imports += [*go("setup", "#ec-import-list"), upload(TXT, "door-names.txt", "text/plain"),
                *left(), observe(f"p12-text-{n}", NOTICE)]
imports.append(shot("p12-text-file-twice"))
steps.append(step("owner-import-list", OWNER, imports))

# 13. Team: add by email, switch someone on, they see it, switch off again.
SWITCH = LEAVE + "const b=Q('[data-team-member=\"%d\"] button[role=switch]');const was=b?b.getAttribute('aria-checked'):null;if(b)b.click();return was"
steps.append(step("owner-team", OWNER, [
    *go("setup", "#ec-guest-list-setup"),
    js("const t=Q('#ec-team');if(t)t.open=true;return !!t"),
    observe("p13-team", "return {members:QA('#ec-team [data-team-member]').map(m=>({id:m.dataset.teamMember,text:T(m)})),audit:audit('#ec-team')}"),
    shot("p13-team"),
    js("Q('#ec-team').open=true;return true"),
    fill("#ec-team-member-email", "door_night_new@example.invalid"),
    js(LEAVE + "return true"),
    {"kind": "click", "selector": "#ec-team form:has(#ec-team-member-email) button[type=submit]"},
    *left(),
    observe("p13-added", "return {url:location.href,notices:QA('.notice').filter(vis).map(T),members:QA('#ec-team [data-team-member]').map(m=>T(m))}"),
    js("Q('#ec-team')&&(Q('#ec-team').open=true);" + SWITCH % OFF),
    *left(),
    observe("p13-switched-on", "return {notices:QA('.notice').filter(vis).map(T),otto:T(Q('[data-team-member=\"%d\"]'))}" % OFF),
    shot("p13-switched-on"),
]))
steps.append(step("staff-after-switch-on", OFF, [
    *go("door"), pause(1000),
    observe("p13-off-staff-now-on", "return {door:!!Q('.ec-door-list'),rows:QA('.ec-door-list__row').length}"),
    shot("p13-staff-sees-door-after-on"),
], dark=True))
steps.append(step("new-staff-added-by-email", NEW, [
    *go("door"), pause(1000),
    observe("p13-new-staff", "return {door:!!Q('.ec-door-list'),rows:QA('.ec-door-list__row').length,body:T(Q('main')||document.body).slice(0,200)}"),
    shot("p13-new-staff-door"),
], dark=True))
steps.append(step("owner-team-switch-off", OWNER, [
    *go("setup", "#ec-guest-list-setup"),
    js("Q('#ec-team')&&(Q('#ec-team').open=true);" + SWITCH % OFF),
    *left(),
    observe("p13-switched-off", "return {notices:QA('.notice').filter(vis).map(T),otto:T(Q('[data-team-member=\"%d\"]'))}" % OFF),
]))
steps.append(step("staff-after-switch-off", OFF, [
    *go("door"), pause(1000),
    observe("p13-off-again", "return {door:!!Q('.ec-door-list'),leaked:" + NAMES_JS + ",body:T(Q('main')||document.body).slice(0,300)}"),
    shot("p13-staff-after-off-again"),
], dark=True))

# 14. Bands: owner invites one; a band adds from its phone and hits its limit.
steps.append(step("owner-invites-band", OWNER, [
    *go("setup", "#ec-guest-list-setup"),
    js("QA('#ec-guest-list-settings,#ec-bands').forEach(d=>d.open=true);return true"),
    observe("p14-bands-before", "const f=QA('form').find(x=>Q('input[name=action][value=ec_guest_party_invite]',x));return {inviteForm:!!f,where:f?(f.closest('details')||{}).id:null}"),
    js(LEAVE + "const f=QA('form').find(x=>Q('input[name=action][value=ec_guest_party_invite]',x));if(!f)return false;const d=f.closest('details');if(d)d.open=true;Q('input[name=name]',f).value='Little Stranger';Q('input[name=email]',f).value='little-stranger@example.invalid';const a=Q('input[name=allotment]',f);if(a)a.value='4';Q('button[type=submit]',f).click();return true"),
    *left(),
    observe("p14-invited", "return {url:location.href,notices:QA('.notice').filter(vis).map(T),inviteLinks:QA('input[readonly]').map(i=>i.value).filter(v=>/invite|guest-invite/.test(v)).length}"),
    shot("p14-band-invited"),
]))
steps.append(step("band-phone", None, [
    *go("band"), pause(800),
    observe("p14-band-landing", "return {heading:T(Q('h1')),notices:QA('.notice').filter(vis).map(T),addForm:!!Q('input[name=action][value=ec_guest_party_add]'),audit:audit()}"),
    shot("p14-band-invite-page"),
    js(LEAVE + "const f=Q('input[name=action][value=ec_guest_party_add]');if(!f)return false;const form=f.form;Q('input[name=name]',form).value='Skippy Plus Paige';Q('button[type=submit]',form).click();return true"),
    *left(),
    observe("p14-band-full", "return {notices:QA('.notice').filter(vis).map(T),addForm:!!Q('input[name=action][value=ec_guest_party_add]'),requestForm:!!Q('input[name=action][value=ec_guest_party_request_spots]'),names:T(Q('#ec-guest-invite-names')&&Q('#ec-guest-invite-names').parentElement)}"),
    shot("p14-band-hits-limit"),
    js(LEAVE + "const f=Q('input[name=action][value=ec_guest_party_request_spots]');if(!f)return false;const form=f.form;const d=form.closest('details');if(d)d.open=true;Q('input[name=spots]',form).value='2';const n=Q('textarea[name=note]',form);if(n)n.value='Two more for the merch crew';Q('button[type=submit]',form).click();return true"),
    *left(),
    observe("p14-band-asked", "return {notices:QA('.notice').filter(vis).map(T)}"),
    shot("p14-band-asks-for-more"),
]))

# 15. Remove a name; the door phone stops showing it.
steps.append(step("manager-removes-name", MANAGER, [
    *nav(DOOR, DOOR_WAIT),
    *typed("Remove Me Rachel"),
    js(LEAVE + "window.confirm=()=>true;const r=rows()[0];const m=r&&Q('.ec-door-list__menu',r);if(!m)return false;m.open=true;await sleep(200);const f=Q('form',m);if(f){f.requestSubmit?f.requestSubmit():f.submit()}return true"),
    *left(),
    observe("p15-removed", "find('Remove Me Rachel');await sleep(300);return {visible:rows().map(rowName),url:location.href}"),
    shot("p15-manager-removed"),
]))
steps.append(step("door-after-remove", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    *typed("Remove Me Rachel"),
    observe("p15-door-refresh", "return {visible:rows().map(rowName),filterStatus:header().filterStatus}"),
], dark=True))

# 17. A guest with a pass QR, a scanned barcode, a typed code. Taps are
# evaluate clicks, so a page without the button records that instead of
# ending the step before the rest is judged.
VERIFY_SEEN = "return {url:location.href,door:!!Q('.ec-rsvp-verify'),title:document.title,bodyClass:document.body.className,heading:T(Q('h1')),name:T(Q('.ec-rsvp-verify__name')),event:T(Q('.ec-rsvp-verify__event')),button:T(Q('.ec-rsvp-verify__redeem')),status:T(Q('.ec-rsvp-verify__status')),body:T(Q('main')||document.body).slice(0,300),audit:audit()}"
TAP_VERIFY = "const b=Q('.ec-rsvp-verify__redeem');if(b&&vis(b))b.click();return !!b"
steps.append(step("guest-pass-at-door", STAFF, [
    *go("verifyvera"), pause(800),
    observe("p17-verify", VERIFY_SEEN),
    shot("p17-verify-page"),
    js(TAP_VERIFY),
    pause(2500),
    observe("p17-verify-checked", "return {tapped:!!Q('.ec-rsvp-verify__redeem'),status:T(Q('.ec-rsvp-verify__status')),statusContrast:contrast(Q('.ec-rsvp-verify__status'))}"),
    shot("p17-verify-checked-in"),
    *go("verifyavery"), pause(800),
    observe("p17-verify-already", "return {url:location.href,heading:T(Q('h1')),status:T(Q('.ec-rsvp-verify__status')),button:!!Q('.ec-rsvp-verify__redeem'),statusContrast:contrast(Q('.ec-rsvp-verify__status')),body:T(Q('main')||document.body).slice(0,300)}"),
    shot("p17-verify-already-in"),
], dark=True))
SCAN_RESULT = "return {message:QA('[data-door-scan-result]').filter(vis).map(T),contrast:contrast(QA('[data-door-scan-result]').find(vis))}"
# Scanning sits behind one Scan button beside Find a name (extrachill#2409):
# tap Scan (it starts the camera; the Ticket code field is in the open
# panel), then type the code as a wedge scanner would.
TAP_SCAN = "const b=Q('[data-door-scan-toggle]');if(b&&vis(b))b.click();return !!b"
SCAN_PANEL = "const t=Q('[data-door-scan-toggle]');return {toggle:!!t&&vis(t),expanded:t?t.getAttribute('aria-expanded'):null,label:T(t),panel:vis(Q('[data-door-scan-panel]')),field:vis(Q('#ec-door-scan')),checkIn:QA('[data-door-scan] button[type=submit]').some(vis),camera:vis(Q('[data-door-camera]')),cameraError:T(Q('[data-door-camera-error]'))}"
SUBMIT_SCAN = "armDoor();const f=Q('[data-door-scan]');const b=f&&Q('button[type=submit]',f);if(b)b.click();return !!b"
steps.append(step("door-scan-codes", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    observe("p17-scan-closed", SCAN_PANEL),
    js(TAP_SCAN),
    until("vis(Q('[data-door-scan-panel]'))", 10000),
    observe("p17-scan-open", SCAN_PANEL),
    shot("p17-scan-open"),
    fill("#ec-door-scan", "WT-1104-1-BC"),
    js(SUBMIT_SCAN),
    settle(),
    until("!(Q('[data-door-scan] button[type=submit]')||{}).disabled"),
    observe("p17-scan-barcode", SCAN_RESULT),
    shot("p17-scan-wholly-barcode"),
    fill("#ec-door-scan", "BOGUS-12345"),
    js(SUBMIT_SCAN),
    settle(),
    until("!(Q('[data-door-scan] button[type=submit]')||{}).disabled"),
    observe("p17-scan-miss", SCAN_RESULT),
    shot("p17-scan-miss"),
], dark=True))

# Narrowest Android.
steps.append(step("door-360", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    observe("n360-door", "return {audit:audit(),header:header()}"),
    shot("n360-door"),
    *typed("Featherstonehaugh"),
    observe("n360-long-name", "return {row:rowInfo(rows()[0]),audit:audit()}"),
    shot("n360-long-name"),
    *typed("Morgan Ellis"),
    observe("n360-group-row", "return {row:rowInfo(rows()[0]),audit:audit()}"),
], viewport="360x780", dark=True))

# 16. Guest list off mid-night.
steps.append(step("manager-turns-list-off", MANAGER, [
    *go("setup", "#ec-guest-list-setup"),
    js(LEAVE + "const f=QA('form').find(x=>Q('input[name=action][value=ec_guest_list_toggle]',x));if(!f)return false;const d=f.closest('details');if(d)d.open=true;Q('button[type=submit]',f).click();return true"),
    *left(),
    observe("p16-off", "return {url:location.href,notices:QA('.notice').filter(vis).map(T),state:T(Q('#ec-guest-list-settings form'))}"),
    shot("p16-guest-list-turned-off"),
]))
steps.append(step("door-after-list-off", STAFF, [
    *nav(DOOR, DOOR_WAIT),
    observe("p16-door", "return {header:header(),rows:QA('.ec-door-list__row').length,notices:QA('.notice').filter(vis).map(T)}"),
    shot("p16-door-after-off"),
    # With the list off a name may be missing (Extra-Chill/extrachill#2386);
    # tap only when there is a Check in button, so the miss is recorded.
    *typed("Landlord Lou"), js(SOFT_REDEEM), settle(),
    observe("p16-owner-list-check-in", "return {row:rowInfo(rows()[0])}"),
    *typed("Text File Theo"), js(SOFT_REDEEM), settle(),
    observe("p16-guest-check-in", "return {row:rowInfo(rows()[0])}"),
    shot("p16-check-in-after-off"),
], dark=True))

journey = {
    "schema": "extrachill-network/journey/v1",
    "id": "door-night-phone",
    "title": "Door night on a phone: guest list check-in, every path, 390px",
    "description": "Door staff work a ~150-name guest list on a phone (390x844, touch, dark mode; one 360px pass) at a Royal-American-like venue: open the show, search (partial, last name, accents, apostrophes, typos, no match), check in singles, a 4-ticket buyer, a +2 and a name in every section, double taps and a second phone, a mis-tap, a walk-up door staff are refused and the owner adds, a dropped and a slow network, counts after a reload, and what a switched-off staffer sees. The owner and manager work Setup on a phone (every section, imports, team on/off, bands, remove, guest list off), a band fills its spots from its invite link, and a guest's pass is checked at /rsvp-verify. The threat-model paths (Already in, Not on the list, same name, with the band, taps after typing, readable in the dark) are judged for simplicity. grade.php holds every claim against the passes and check-ins tables.",
    "origin": {"repository": "Extra-Chill/extrachill", "issue": "Extra-Chill/extrachill#2362"},
    "sites": ["events.extrachill.com"],
    "fixtureMuPlugins": ["door-fixture.php"],
    "seed": {"codeFile": "seed.php", "timeoutMs": 300000},
    "grade": {"codeFile": "grade.php", "timeoutMs": 120000},
    "steps": steps,
}

print(json.dumps(journey, indent=1, ensure_ascii=False))
