import json
PAGE = "http://extrachill.com/photo-contest-night/"
def observe(label, js):
    return {"kind": "evaluate", "expression": "(async()=>{let v;try{v=await (async()=>(" + js + "))()}catch(e){v='ERR:'+e.message}try{await fetch('/?ec_photo_contest_observe=1',{method:'POST',headers:{'content-type':'application/json'},credentials:'same-origin',keepalive:true,body:JSON.stringify({label:" + json.dumps(label) + ",url:location.href,value:v})})}catch(e){}return true})()"}
def shot(n): return {"kind": "screenshot", "name": n}
def wait(ms): return {"kind": "waitFor", "waitFor": "duration", "duration": f"{ms}ms"}
C = ".extrachill-blocks-photo-contest-container"
LAYOUT = """(()=>{const q=s=>document.querySelector(s);const r=e=>e?Math.round(e.getBoundingClientRect().top+scrollY):null;const form=q('.extrachill-blocks-photo-contest-form');const cards=[...document.querySelectorAll('.extrachill-blocks-photo-contest-entry')];return {viewportH:innerHeight,pageH:document.documentElement.scrollHeight,formTop:r(form),formAboveFold:form?r(form)<innerHeight:false,ctaTop:r(q('.extrachill-blocks-photo-contest-cta')),galleryTop:r(q('.extrachill-blocks-photo-contest-grid')),entryCards:cards.length,entryNames:cards.map(c=>(c.querySelector('.extrachill-blocks-photo-contest-entry-name')||{}).textContent),notices:[...document.querySelectorAll(C+' .notice')].map(n=>n.textContent.trim()).slice(0,5),focused:!!q('.extrachill-blocks-photo-contest-focused'),seeAll:!!q('.extrachill-blocks-photo-contest-see-all'),h3:[...document.querySelectorAll(C+' h3')].map(h=>h.textContent.trim())}})()""".replace("C+'", "'" + C)
F = ".extrachill-blocks-photo-contest-form"
D = "dialog[open]"
UPLOAD_BUTTON = F + " .extrachill-blocks-photo-contest-upload"
# Photo-first entry: the page "Upload your costume photo" button opens the
# camera roll; choosing a file opens the entry modal with the email, name and
# Instagram fields. A file chooser cannot be driven from steps-json, so the
# persona taps the button and the camera-roll pick is set on the file input it
# opens, which fires the same change event the phone does. The form keeps the
# picked File in its own state and clears the input right after the change
# (so the same photo can be re-picked), so `files` reads 0 afterwards by
# design: `picked` is the count on the input when the change fired, and the
# step waits for the modal preview, which only renders from the stored File.
UPLOAD = """(async()=>{const c=document.createElement('canvas');c.width=900;c.height=1200;const x=c.getContext('2d');x.fillStyle='#F25B30';x.fillRect(0,0,900,1200);x.fillStyle='#17304D';x.font='bold 90px sans-serif';x.fillText('PHONE COSTUME '+Date.now(),40,600);const b=await new Promise(r=>c.toBlob(r,'image/jpeg',0.85));const f=new File([b],'IMG_4821.jpg',{type:'image/jpeg'});const i=document.querySelector('dialog[open] .extrachill-blocks-photo-contest-file')||document.querySelector('.extrachill-blocks-photo-contest-form .extrachill-blocks-photo-contest-file');if(!i)return {fileInput:false};const d=new DataTransfer();d.items.add(f);i.files=d.files;const picked=i.files.length;i.dispatchEvent(new Event('change',{bubbles:true}));for(let n=0;n<50&&!document.querySelector('dialog[open] .extrachill-blocks-photo-contest-preview');n++)await new Promise(r=>setTimeout(r,100));return {fileInput:true,picked,files:i.files.length,modalOpen:!!document.querySelector('dialog[open] form'),emailField:!!document.querySelector('dialog[open] input[type=email]'),preview:!!document.querySelector('dialog[open] .extrachill-blocks-photo-contest-preview')}})()"""
TOKEN = """(()=>{const f=document.querySelector('dialog[open] form')||document.querySelector('.extrachill-blocks-photo-contest-form');if(!f)return {form:false};let i=f.querySelector('input[name="cf-turnstile-response"]');const had=!!i;if(!i){i=document.createElement('input');i.type='hidden';i.name='cf-turnstile-response';f.appendChild(i)}i.value='rig-solved-widget-token';return {form:true,widgetContainer:!!f.querySelector('.cf-turnstile'),hadTokenInput:had}})()"""
# Waits (inside the page, not a step timeout) for the submit to resolve: the
# page entry card or an error, then the QR image.
AFTER_SUBMIT = """(async()=>{const done=()=>document.querySelector('.extrachill-blocks-photo-contest-submitted')||document.querySelector('.extrachill-blocks-photo-contest-form .notice-error');for(let i=0;i<120&&!done();i++)await new Promise(r=>setTimeout(r,250));const qrSel='.extrachill-blocks-photo-contest-qr img,.extrachill-blocks-photo-contest-photo-qr img';for(let i=0;i<40;i++){const im=document.querySelector(qrSel);if((im&&im.complete&&im.naturalWidth>0)||document.querySelector('.extrachill-blocks-photo-contest-qr .notice-error'))break;await new Promise(r=>setTimeout(r,250))}const s=document.querySelector('.extrachill-blocks-photo-contest-submitted');const qr=document.querySelector(qrSel);const link=document.querySelector('.extrachill-blocks-photo-contest-submitted .extrachill-blocks-photo-contest-share-link');const modal=document.querySelector('dialog[open]');return {success:s?s.querySelector('h4')?.textContent.trim():null,modalHeading:modal?(modal.querySelector('h3')||{}).textContent||null:null,errors:[...document.querySelectorAll('.extrachill-blocks-photo-contest-form .notice-error')].map(n=>n.textContent.trim()),shareButtons:s?[...s.querySelectorAll('button,a')].map(b=>b.textContent.trim()).filter(Boolean):[],qrShown:!!qr,qrLoaded:qr?qr.complete&&qr.naturalWidth>0:false,qrError:(document.querySelector('.extrachill-blocks-photo-contest-qr .notice-error')||{}).textContent||null,shareLink:link?link.textContent.trim():null,myEntryInGallery:[...document.querySelectorAll('.extrachill-blocks-photo-contest-entry-name')].some(n=>/Rig Phone Entrant/.test(n.textContent))}})()"""
CLOSE_MODAL = "(()=>{const b=[...document.querySelectorAll('dialog[open] button')].find(x=>x.textContent.trim()==='Done');if(b)b.click();return !!b})()"

STUB = """(()=>{window.__rigShared=null;window.__rigCopied=null;try{Object.defineProperty(navigator,'share',{configurable:true,value:async d=>{window.__rigShared=d}})}catch(e){}try{Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async t=>{window.__rigCopied=t}}})}catch(e){}return !!navigator.share})()"""
# Phone share sheet first; then the same phone without a share sheet, where
# the panel re-renders (it ticks every second) to offer "Copy my link".
SHARE = """(async()=>{const s=document.querySelector('.extrachill-blocks-photo-contest-submitted');if(!s)return null;const btns=()=>[...s.querySelectorAll('button,a')];const by=re=>btns().find(b=>re.test(b.textContent.trim()));const labels=btns().map(b=>b.textContent.trim()).filter(Boolean);const sh=by(/^Share/);if(sh){sh.click();await new Promise(r=>setTimeout(r,500))}try{Object.defineProperty(navigator,'share',{configurable:true,value:undefined})}catch(e){}let cp=null;for(let i=0;i<12&&!cp;i++){await new Promise(r=>setTimeout(r,250));cp=by(/^Copy/)}if(cp){cp.click();await new Promise(r=>setTimeout(r,500))}const link=(s.querySelector('.extrachill-blocks-photo-contest-share-link')||{}).textContent||null;return {buttons:labels,nativeShareButton:!!sh,shared:window.__rigShared,copied:window.__rigCopied,copiedLabel:cp?cp.textContent.trim():null,link:link&&link.trim()}})()"""
OG = """(async()=>{const l=document.querySelector('.extrachill-blocks-photo-contest-submitted .extrachill-blocks-photo-contest-share-link');if(!l)return null;const u=l.textContent.trim().replace(/^https:/,'http:');const r=await fetch(u,{credentials:'omit'});const d=new DOMParser().parseFromString(await r.text(),'text/html');const m=p=>(d.querySelector('meta[property="'+p+'"]')||{}).content||null;const mine=[...document.querySelectorAll('.extrachill-blocks-photo-contest-entry')].find(c=>/Rig Phone Entrant/.test(c.textContent));return {status:r.status,ogImage:m('og:image'),ogTitle:m('og:title'),ogDescription:m('og:description'),entryImage:mine?(mine.querySelector('img')||{}).src:null}})()"""
# detailsStep: the entry modal is asking for a photo and name again.
RETURN = """(()=>{const C=document.querySelector('.extrachill-blocks-photo-contest-container');const txt=C?C.innerText:'';const panels=[...document.querySelectorAll('.extrachill-blocks-photo-contest-share')].map(p=>p.closest('.extrachill-blocks-photo-contest-entry,.card,.notice,.extrachill-blocks-photo-contest-submitted')||p);const mine=panels.find(p=>/Rig Phone Entrant/.test(p.textContent));const modal=document.querySelector('dialog[open]');return {yourEntryText:/your entry|you're in|already entered/i.test(txt+(modal?modal.innerText:'')),myPanel:!!mine,myVotes:mine?((mine.querySelector('.vote-number')||{}).textContent||null):null,entryForm:!!document.querySelector('.extrachill-blocks-photo-contest-form'),uploadButton:!!document.querySelector('.extrachill-blocks-photo-contest-form .extrachill-blocks-photo-contest-upload'),detailsStep:!!document.querySelector('dialog[open] input[autocomplete="name"]'),modalHeading:modal?(modal.querySelector('h3')||{}).textContent||null:null,errors:[...document.querySelectorAll('.extrachill-blocks-photo-contest-form .notice-error')].map(n=>n.textContent.trim())}})()"""
ENTRANT_EMAIL = "rig-phone-entrant@example.test"
entrant = [
    {"kind": "navigate", "url": PAGE, "waitFor": "load"},
    {"kind": "waitFor", "selector": UPLOAD_BUTTON},
    wait(1000),
    {"kind": "evaluate", "expression": STUB},
    observe("entrant-landing", LAYOUT),
    shot("e01-landing"),
    {"kind": "click", "selector": UPLOAD_BUTTON},
    observe("entrant-file-set", UPLOAD),
    {"kind": "waitFor", "selector": D + " input[type=\"email\"]"},
    shot("e02-details-step"),
    {"kind": "fill", "selector": D + " input[type=\"email\"]", "value": ENTRANT_EMAIL},
    {"kind": "fill", "selector": D + " input[autocomplete=\"name\"]", "value": "Rig Phone Entrant"},
    {"kind": "fill", "selector": D + " input[placeholder=\"Instagram handle (optional)\"]", "value": "@rigphone"},
    observe("entrant-turnstile", TOKEN),
    shot("e03-filled"),
    {"kind": "click", "selector": D + " form button[type=\"submit\"]"},
    observe("entrant-after-submit", AFTER_SUBMIT),
    shot("e04-after-submit"),
    {"kind": "evaluate", "expression": CLOSE_MODAL},
    wait(300),
    {"kind": "evaluate", "expression": "(()=>{const e=document.querySelector('.extrachill-blocks-photo-contest-submitted');if(e)e.scrollIntoView();return true})()"},
    shot("e05-share-panel"),
    observe("entrant-share-actions", SHARE),
    observe("entrant-share-preview", OG),
    {"kind": "navigate", "url": PAGE, "waitFor": "load"},
    {"kind": "waitFor", "selector": ".extrachill-blocks-photo-contest-grid"},
    wait(1000),
    observe("entrant-returns-same-phone", RETURN),
    shot("e06-returns-same-phone"),
]
# Another phone: the only way back in is the entry modal, which opens after a
# photo. The persona picks a photo, types only their email and is observed
# there (entrant-other-phone); then completes the modal to see whether the
# product hands back the existing entry.
other_phone = [
    {"kind": "navigate", "url": PAGE, "waitFor": "load"},
    {"kind": "waitFor", "selector": UPLOAD_BUTTON},
    wait(1000),
    observe("entrant-other-phone-landing", RETURN),
    {"kind": "click", "selector": UPLOAD_BUTTON},
    observe("entrant-other-phone-file-set", UPLOAD),
    {"kind": "waitFor", "selector": D + " input[type=\"email\"]"},
    {"kind": "fill", "selector": D + " input[type=\"email\"]", "value": ENTRANT_EMAIL},
    observe("entrant-other-phone", RETURN),
    shot("e07-other-phone-email-only"),
    {"kind": "fill", "selector": D + " input[autocomplete=\"name\"]", "value": "Rig Phone Entrant"},
    observe("entrant-other-phone-turnstile", TOKEN),
    {"kind": "click", "selector": D + " form button[type=\"submit\"]"},
    observe("entrant-other-phone-after-submit", AFTER_SUBMIT),
    observe("entrant-other-phone-after-email", RETURN),
    shot("e08-other-phone-after-submit"),
]
PICK = """(async()=>{const cfg=JSON.parse(document.querySelector('.extrachill-blocks-photo-contest-config').textContent);const r=await fetch('/wp-json/extrachill/v1/content-blocks/photo-contest/entries?post_id='+cfg.postId+'&contest_id='+encodeURIComponent(cfg.contestId));const j=await r.json();const list=Array.isArray(j)?j:(j.entries||[]);const e=list.find(x=>/Mothman/.test(x.display_name))||list[0];sessionStorage.setItem('rigShare',e?e.share_url:'');return {status:r.status,count:list.length,share:e?e.share_url:null}})()"""
GO = "(()=>{const u=sessionStorage.getItem('rigShare');if(u)location.assign(u.replace(/^https:/,'http:'));return !!u})()"
VOTE_STATE = """(()=>{const cards=[...document.querySelectorAll('.extrachill-blocks-photo-contest-entry')];return {focused:!!document.querySelector('.extrachill-blocks-photo-contest-focused'),cards:cards.map(c=>({name:(c.querySelector('.extrachill-blocks-photo-contest-entry-name')||{}).textContent,votes:(c.querySelector('.vote-number')||{}).textContent,button:(c.querySelector('.extrachill-blocks-photo-contest-vote-button')||{}).textContent,disabled:(c.querySelector('.extrachill-blocks-photo-contest-vote-button')||{}).disabled,emailPrompt:!!c.querySelector('dialog[open] input[type="email"]')})),notices:[...document.querySelectorAll('.extrachill-blocks-photo-contest-container .notice')].map(n=>n.textContent.trim()),entryForm:!!document.querySelector('.extrachill-blocks-photo-contest-form')}})()"""
voter = [
    {"kind": "navigate", "url": PAGE, "waitFor": "load"},
    {"kind": "waitFor", "selector": C},
    observe("voter-pick-share", PICK),
    {"kind": "evaluate", "expression": GO},
    wait(2000),
    {"kind": "waitFor", "selector": ".extrachill-blocks-photo-contest-vote-button"},
    wait(1000),
    observe("voter-focused-landing", LAYOUT),
    observe("voter-focused-state", VOTE_STATE),
    shot("v01-friend-link-landing"),
    {"kind": "click", "selector": ".extrachill-blocks-photo-contest-vote-button"},
    {"kind": "waitFor", "selector": D + " input[placeholder=\"Enter your email to vote\"]"},
    observe("voter-after-first-tap", VOTE_STATE),
    shot("v02-email-prompt"),
    {"kind": "fill", "selector": D + " input[placeholder=\"Enter your email to vote\"]", "value": "rig-friend-voter@example.test"},
    {"kind": "click", "selector": D + " form button[type=\"submit\"]"},
    wait(3000),
    observe("voter-after-vote", VOTE_STATE),
    shot("v03-after-vote"),
    {"kind": "evaluate", "expression": "(()=>{const b=document.querySelector('.extrachill-blocks-photo-contest-vote-button');if(b&&!b.disabled)b.click();return true})()"},
    wait(2000),
    observe("voter-repeat-attempt", VOTE_STATE),
    {"kind": "evaluate", "expression": "(()=>{const a=document.querySelector('.extrachill-blocks-photo-contest-see-all a')||document.querySelector('.extrachill-blocks-photo-contest-see-all');if(a){a.click();return true}return false})()"},
    wait(2000),
    {"kind": "waitFor", "selector": ".extrachill-blocks-photo-contest-grid .extrachill-blocks-photo-contest-vote-button >> nth=0"},
    wait(1000),
    observe("voter-gallery", LAYOUT),
    observe("voter-gallery-state", VOTE_STATE),
    shot("v04-see-all-gallery"),
    {"kind": "evaluate", "expression": "(()=>{const b=[...document.querySelectorAll('.extrachill-blocks-photo-contest-vote-button')].find(x=>!x.disabled);if(b){b.scrollIntoView({block:'center'});b.click();return b.closest('.extrachill-blocks-photo-contest-entry').querySelector('.extrachill-blocks-photo-contest-entry-name').textContent}return null})()"},
    wait(3000),
    observe("voter-second-entry-one-tap", VOTE_STATE),
    shot("v05-second-vote"),
    {"kind": "evaluate", "expression": "[...document.querySelectorAll('.vote-number')].some(n=>Number(n.textContent)>0)", "assert": True},
]
def step(name, steps):
    return {"command": "wordpress.browser-actions", "allowFailure": True, "metadata": {"kind": "journey-browser-step", "step": name},
            "args": [f"url={PAGE}", "route-host=extrachill.com", "network-policy=block", "allow-host=extrachill.com", "viewport=390x844",
                     "step-timeout=60s", "timeout=300s", "capture=steps,console,errors,network,screenshot,dom-snapshot", "steps-json=" + json.dumps(steps)]}
j = {
  "schema": "extrachill-network/journey/v1",
  "id": "photo-contest-night",
  "title": "Photo contest night: entrant on a phone, then a friend voting from a share link",
  "description": "Two phone-sized personas walk a live extrachill/photo-contest page. (1) An entrant at the venue taps 'Upload your costume photo', picks a camera-roll photo, and in the entry modal adds email, name and Instagram handle, then submits through the real multipart upload and the Turnstile-guarded extrachill/v1 submit route, then lands on the share panel with their personal link and in-person QR. (2) A friend, at the venue or not, opens an entrant's personal share link, votes with an email, cannot double-vote, then taps 'See all entries' and votes for a second costume with the remembered email. (3) The entrant shares through the phone share sheet and Copy Link, the link unfurls with their photo, and they come back later (same phone, then another phone where they try to get back in with their email through the photo-first modal) to find their entry and live votes. The grade checks REST answers, stored entries and vote counts against what each persona saw.",
  "origin": {"repository": "Extra-Chill/extrachill-content-blocks", "issue": "Extra-Chill/extrachill-content-blocks#38"},
  "sites": ["extrachill.com"],
  "fixtureMuPlugins": ["sandbox-fixture.php"],
  "seed": {"codeFile": "seed.php", "timeoutMs": 180000},
  "grade": {"codeFile": "grade.php", "timeoutMs": 120000},
  "steps": [step("entrant-at-venue", entrant), step("friend-voter", voter), step("entrant-checks-in-later", other_phone)],
}
open("journey.json", "w").write(json.dumps(j, indent=2) + "\n")
