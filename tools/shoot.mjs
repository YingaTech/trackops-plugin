// Dev tool: drive headless Chrome over the DevTools protocol and take screenshots. No dependencies (Node 22+).
//
//   node tools/shoot.mjs <url> <outDir> <width>x<height>[m] '<steps json>'
//
// "m" after the size emulates a phone (touch, mobile viewport). Steps run in order:
//   {"wait": 1500}                       pause, ms
//   {"eval": "document.querySelector('[data-full]').click()"}   run JS in the page (result is printed)
//   {"shot": "name", "full": true}       screenshot to <outDir>/<name>.png (full = whole page)
import { spawn } from 'node:child_process';
import { mkdirSync, writeFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [url, outDir, size, stepsJson = '[{"shot":"page","full":true}]'] = process.argv.slice(2);
const [, w, h, m] = size.match(/^(\d+)x(\d+)(m?)$/);
const steps = JSON.parse(stepsJson);
const CHROME = process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const port = 9300 + Math.floor(Math.random() * 600);
mkdirSync(outDir, { recursive: true });

const chrome = spawn(CHROME, ['--headless=new', '--disable-gpu', `--remote-debugging-port=${port}`,
  `--user-data-dir=${mkdtempSync(join(tmpdir(), 'shoot-'))}`, '--no-first-run', 'about:blank'], { stdio: 'ignore' });
const sleep = ms => new Promise(r => setTimeout(r, ms));

try {
  let target;
  for (let i = 0; i < 50 && !target; i++) {
    await sleep(200);
    target = await fetch(`http://127.0.0.1:${port}/json/list`).then(r => r.json()).then(l => l.find(t => t.type === 'page')).catch(() => null);
  }
  const ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise(r => ws.addEventListener('open', r));
  let id = 0;
  const pending = new Map();
  const events = [];
  ws.addEventListener('message', ev => {
    const msg = JSON.parse(ev.data);
    if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
    else if (msg.method) events.push(msg);
  });
  const send = (method, params = {}) => new Promise(r => { const n = ++id; pending.set(n, r); ws.send(JSON.stringify({ id: n, method, params })); });

  await send('Page.enable');
  await send('Runtime.enable');
  // SLOW=<ms> adds that much latency to every request, to catch loading states on camera.
  if (process.env.SLOW) {
    await send('Network.enable');
    await send('Network.emulateNetworkConditions', { offline: false, latency: +process.env.SLOW, downloadThroughput: -1, uploadThroughput: -1 });
  }
  await send('Emulation.setDeviceMetricsOverride', { width: +w, height: +h, deviceScaleFactor: 1, mobile: !!m });
  if (m) await send('Emulation.setTouchEmulationEnabled', { enabled: true });
  await send('Page.navigate', { url });
  for (let i = 0; i < 300 && !events.some(e => e.method === 'Page.loadEventFired'); i++) await sleep(100);
  await sleep(process.env.SLOW ? 300 : 2500);

  for (const s of steps) {
    if (s.wait) await sleep(s.wait);
    if (s.eval) {
      const r = await send('Runtime.evaluate', { expression: s.eval, awaitPromise: true, returnByValue: true });
      console.log('eval:', JSON.stringify(r.result?.result?.value ?? r.result?.exceptionDetails?.text ?? null));
    }
    if (s.shot) {
      const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!s.full });
      writeFileSync(join(outDir, s.shot + '.png'), Buffer.from(r.result.data, 'base64'));
      console.log('shot:', join(outDir, s.shot + '.png'));
    }
  }
  const errs = events.filter(e => e.method === 'Runtime.exceptionThrown').map(e => e.params.exceptionDetails?.exception?.description || e.params.exceptionDetails?.text);
  if (errs.length) console.log('page errors:', errs);
  ws.close();
} finally {
  chrome.kill();
}
