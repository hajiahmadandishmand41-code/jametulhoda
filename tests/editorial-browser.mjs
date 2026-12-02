// Read-only browser checks. Set BROWSER_EXECUTABLE if Chromium is externally provided.
import {chromium} from '@playwright/test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
const base=(process.env.TEST_BASE_URL||'http://127.0.0.1:8080').replace(/\/$/,'');
const browser=await chromium.launch({executablePath:process.env.BROWSER_EXECUTABLE||undefined,args:['--no-sandbox','--disable-dev-shm-usage']});
let checks=0;
const check=(ok,label)=>{assert.ok(ok,label); checks++;};
fs.mkdirSync('test-results',{recursive:true});
try {
 const context=await browser.newContext();
 const page=await context.newPage(); const errors=[]; const bad=[];
 page.on('pageerror',e=>errors.push(String(e)));
 page.on('response',r=>{if(r.status()>=400 && !new URL(r.url()).pathname.startsWith('/uploads/')) bad.push(`${r.status()} ${r.url()}`);});
 for(const path of ['/','/news','/articles']) {
  for(const width of [360,768,1440]) {
   await page.setViewportSize({width,height:950});
   const response=await page.goto(base+path,{waitUntil:'load'});
   check(response.status()===200,`HTTP ${path} ${width}`);
   check(await page.locator('html').getAttribute('dir')==='rtl','RTL');
   check(await page.locator('main').count()===1,'one main landmark');
   check(!await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),`no overflow ${path} ${width}`);
   check(await page.locator('.jhd-card-gallery').count()===0,'no card mosaic');
   const images=await page.locator('.jhd-card').evaluateAll(cards=>cards.map(c=>c.querySelectorAll('img').length));
   check(images.every(n=>n<=1),'one image per card');
   if(path==='/' && width===360) {
    const menu=page.locator('#menuToggle');
    const menuBox=await menu.boundingBox();
    check(Boolean(menuBox && menuBox.x<=14),'mobile hamburger is on the physical left edge');
    await menu.click();
    await page.waitForFunction(()=>{
     const drawer=document.getElementById('siteDrawer');
     const rect=drawer?.getBoundingClientRect();
     return drawer?.classList.contains('open') && rect && Math.abs(rect.left)<3;
    });
    check(true,'RTL mobile drawer opens from the physical left edge');
    await page.locator('#drawerClose').click();
   }
   if(path==='/') {
    check(await page.locator('.jhd-about').count()===0,'no obsolete introduction');
    check(await page.locator('.jhd-about-strip--green').count()===1,'forest green identity strip');
    for(const key of ['popular','latest']) check(await page.locator(`[data-home-section="${key}"] .jhd-card`).count()<=3,'max three '+key);
    if(width===1440) {
     for(const label of ['اخبار','مقالات']) check(await page.locator('.jhd-navbar-desktop').getByRole('link',{name:label,exact:true}).count()===1,'unique menu '+label);
    }
   }
   await page.screenshot({path:`test-results/editorial-${path==='/'?'home':path.slice(1)}-${width}.png`,fullPage:true});
  }
 }
 await page.goto(base+'/news',{waitUntil:'load'});
 // Cards stretch their visible title link (.stretched-link) over the whole
 // card by design, so the media anchor is deliberately untabbable and is
 // never the element a click reaches — the stretched link is. Click the way
 // a user clicks instead of bypassing the overlay with force:true.
 const firstCard=page.locator('.jhd-card').first();
 const mediaLink=firstCard.locator('a.jhd-card-media');
 const target=await mediaLink.getAttribute('href');
 const overlap=firstCard.locator('a.stretched-link');
 check(await overlap.getAttribute('href')===target,'media and title links point to the same content');
 await overlap.click(); await page.waitForLoadState('load');
 check(new URL(page.url()).pathname!=='/news','card title link navigates to actual content');
 check(await page.locator('.jhd-article').count()===1,'article outer frame');
 check(await page.locator('.jhd-article > .jhd-prose').count()===1,'article text is inside its own frame');
 check(await page.locator('.jhd-reading-progress').count()===1,'reading progress appears on article pages');
 check(await page.locator('dialog[open],.jhd-lightbox.is-open').count()===0,'no unexpected popup');
 for(const link of await page.locator('.jhd-post-nav-wrap a, [aria-labelledby="related-heading"] a').evaluateAll(a=>[...new Set(a.map(x=>x.href))])) {
  const r=await context.request.get(link); check(r.status()===200,'related/neighbour destination '+link);
 }
 check(errors.length===0,'no JavaScript errors: '+errors.join('\n'));
 check(bad.length===0,'no failed non-upload resources: '+bad.join('\n'));
 console.log(`${checks} editorial browser checks passed; screenshots in test-results/.`);
} finally {await browser.close();}
