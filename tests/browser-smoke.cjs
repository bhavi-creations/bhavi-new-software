// Optional Chrome/Edge smoke checks, using Node's built-in WebSocket and CDP.
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const assert = require('node:assert/strict');
const [browserPath, baseUrl, password] = process.argv.slice(2);
const storage = path.resolve(__dirname, '../storage');
fs.mkdirSync(storage, { recursive: true });
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'bhavi-browser-'));
const browser = spawn(browserPath, ['--headless=new', '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--in-process-gpu', ...(process.env.BHAVI_BROWSER_NO_SANDBOX === '1' ? ['--no-sandbox'] : []), '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'], env: { ...process.env, SystemDrive: process.env.SystemDrive || path.parse(os.homedir()).root.slice(0, 2), ProgramData: process.env.ProgramData || path.join(path.parse(os.homedir()).root, 'ProgramData'), LOCALAPPDATA: process.env.LOCALAPPDATA || path.join(os.homedir(), 'AppData', 'Local'), APPDATA: process.env.APPDATA || path.join(os.homedir(), 'AppData', 'Roaming') } });
let browserErrors = '';
browser.stderr.on('data', data => { browserErrors = (browserErrors + data).slice(-4000); });
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let socket, messageId = 0;
const pending = new Map();
async function command(method, params = {}) {
  const id = ++messageId;
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => { pending.delete(id); reject(new Error('Browser command timed out: ' + method)); }, 15000);
    pending.set(id, { resolve: value => { clearTimeout(timer); resolve(value); }, reject: error => { clearTimeout(timer); reject(error); } });
    socket.send(JSON.stringify({ id, method, params }));
  });
}
async function evaluate(expression) {
  const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
  return result.result.value;
}
async function waitFor(expression) {
  for (let i = 0; i < 120; i++) {
    try { if (await evaluate(expression)) return; } catch {}
    await delay(100);
  }
  throw new Error('Browser wait timed out: ' + expression);
}
async function navigate(route) {
  const destination = new URL(route, `${baseUrl}/`).href;
  await command('Page.navigate', { url: destination });
  await waitFor(`location.href === ${JSON.stringify(destination)} && document.readyState === "complete"`);
}
async function login(username, dashboard, loginPassword = password) {
  await navigate('login.php');
  await waitFor('Boolean(document.querySelector("#username"))');
  await evaluate(`document.querySelector('#username').value=${JSON.stringify(username)}; document.querySelector('#password').value=${JSON.stringify(loginPassword)}; document.querySelector('form').requestSubmit(); true`);
  await waitFor(`location.pathname.endsWith(${JSON.stringify(dashboard)}) && document.readyState === 'complete' && Boolean(document.querySelector('.portal-topbar'))`);
}
async function screenshot(filename, width, height) {
  await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 800 });
  await delay(150);
  const result = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
  fs.writeFileSync(path.join(storage, filename), Buffer.from(result.data, 'base64'));
}
(async () => {
  try {
    const portFile = path.join(profile, 'DevToolsActivePort');
    let port;
    for (let i = 0; i < 150; i++) {
      try {
        const lines = fs.readFileSync(portFile, 'utf8').trim().split('\n');
        if (/^\d+$/.test(lines[0]) && lines[1]?.startsWith('/devtools/')) { port = lines[0]; break; }
      } catch (error) {
        if (!['ENOENT', 'EBUSY', 'EACCES', 'EPERM'].includes(error.code)) throw error;
      }
      await delay(100);
    }
    if (!port) throw new Error('Headless browser did not start. ' + browserErrors);
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const target = targets.find(item => item.type === 'page');
    socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { socket.addEventListener('open', resolve, { once: true }); socket.addEventListener('error', reject, { once: true }); });
    socket.addEventListener('message', event => {
      const message = JSON.parse(event.data);
      if (!pending.has(message.id)) return;
      const request = pending.get(message.id); pending.delete(message.id);
      message.error ? request.reject(new Error(message.error.message)) : request.resolve(message.result);
    });
    socket.addEventListener('close', () => {
      for (const request of pending.values()) request.reject(new Error('Browser disconnected before checks completed. ' + browserErrors));
      pending.clear();
    });
    await command('Page.enable');
    await login('client.test', 'client-dashboard.php', 'Client-New-Password');
    for (const route of ['client-dashboard.php','client-details.php','client-payments.php','client-reports.php?month=2026-10']) {
      await navigate(route);
      for (const width of [1440,768,390,320]) {
        await screenshot(route.split('.')[0]+'-'+width+'.png',width,900);
        assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true,route+' overflow at '+width);
      }
    }
    await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await evaluate("document.querySelector('[data-report-preview]').dispatchEvent(new PointerEvent('pointerenter',{pointerType:'mouse'})); true");
    assert.equal(await evaluate("document.querySelector('.cp-hover-preview').textContent.includes('Two revisions')"),true);
    await evaluate("document.querySelector('[data-report-preview]').click(); true");
    assert.equal(await evaluate("document.querySelector('dialog[open]').textContent.includes('Client approval')"),true);
    await evaluate("document.querySelector('[data-close-dialog]').click(); true");
    await evaluate("document.querySelector('.signout').requestSubmit(); true");
    await waitFor("location.pathname.endsWith('login.php')");
    await login('manager.test', 'manager-dashboard.php');
    await screenshot('manager-dashboard.png', 1440, 1000);
    assert.equal(await evaluate("document.querySelector('.role-badge').textContent"), 'Manager');
    await navigate('admin-employees.php');
    await evaluate("document.querySelector('[data-dialog]').click(); true");
    assert.equal(await evaluate("document.querySelector('dialog[open]').textContent.includes('Username')"), true);
    await evaluate("document.querySelector('dialog[open] [data-close-dialog]').click(); true");
    assert.equal(await evaluate("Boolean(document.querySelector('dialog[open]'))"), false);
    assert.equal(await evaluate('document.querySelectorAll("img[src^=\'employee-photo.php\']").length > 0'), true);
    await navigate('add-client.php');
    const clientProfileUrl = await evaluate("[...document.querySelectorAll('table tbody tr')].find(row=>row.textContent.includes('Shared Client Updated')).querySelector('a[href^=\"client-profile.php?id=\"]').getAttribute('href')");
    await navigate(clientProfileUrl);
    assert.equal(await evaluate("document.body.textContent.includes('PRIVATE-PACKAGE-TEST') && document.body.textContent.includes('3,900.00')"), true);
    await screenshot('client-profile.png', 1440, 1100);
    await screenshot('client-profile-mobile.png', 390, 844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
    await command('Emulation.setDeviceMetricsOverride', {width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await navigate('admin-client-work-report.php');
    const reportClient = await evaluate("[...document.querySelector('[name=client_id]').options].find(o=>o.textContent==='Credential client').value");
    await navigate('admin-client-work-report.php?client_id='+reportClient+'&date=2026-10-15');
    assert.equal(await evaluate("document.querySelectorAll('.client-report-calendar .icon-button').length"),1);
    await evaluate("document.querySelector('[data-dialog]').click(); true");
    assert.equal(await evaluate("document.querySelector('dialog[open]')?.id==='calendar-day-2026-10-15' && document.querySelector('dialog[open]').textContent.includes('Two revisions')"),true);
    await evaluate("document.querySelector('dialog[open] [data-close-dialog]').click(); true");
    await screenshot('client-work-report.png',1440,1100);
    await screenshot('client-work-report-mobile.png',390,844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
    await command('Emulation.setDeviceMetricsOverride', {width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await navigate('admin-add-client.php');
    await evaluate("document.querySelector('[data-add-row=social]').click(); true");
    assert.equal(await evaluate("document.querySelectorAll('#social-link-rows input[type=password]').length"),2);
    assert.equal(await evaluate("document.querySelectorAll('[name=client_type] option').length"),2);
    await evaluate("document.querySelector('#payment_total').value='10000'; document.querySelector('#payment-rows input[type=number]').value='2000'; document.querySelector('#payment_total').dispatchEvent(new Event('input', {bubbles:true})); true");
    assert.equal(await evaluate("document.querySelector('#remaining-preview').textContent"), 'INR 8,000.00');
    await evaluate("document.querySelector('[data-add-row=payment]').click(); true");
    assert.equal(await evaluate("document.querySelectorAll('#payment-rows .repeat-row').length"), 2);
    await evaluate("document.querySelector('#payment-rows .repeat-row:last-child [data-remove-row]').click(); true");
    assert.equal(await evaluate("document.querySelectorAll('#payment-rows .repeat-row').length"), 1);
    await screenshot('client-payment-form.png', 1440, 1100);
    await navigate('admin-employees.php');
    const employeeEditUrl = await evaluate("document.querySelector('a[href^=\"admin-add-employee.php?id=\"]').getAttribute('href')");
    const employeeProfileUrl = await evaluate("[...document.querySelectorAll('table tbody tr')].find(row=>row.textContent.includes('website.test')).querySelector('a[href^=\"employee-profile.php?id=\"]').getAttribute('href')");
    await navigate(employeeEditUrl);
    await evaluate("document.querySelector('#salary-rows input[type=number]').value='14000'; document.querySelector('[name=benefit_pf]').checked=true; document.querySelector('[name=benefit_esi]').checked=true; document.querySelector('#salary-rows input[type=number]').dispatchEvent(new Event('input', {bubbles:true})); true");
    assert.equal(await evaluate("document.querySelector('#salary-preview').textContent.includes('13,107.50')"), true);
    await evaluate("document.querySelector('[name=benefit_other]').checked=true; document.querySelector('#other_benefit_amount').value='500.25'; document.querySelector('#other_benefits').value='Travel allowance'; document.querySelector('#other_benefit_amount').dispatchEvent(new Event('input', {bubbles:true})); true");
    assert.equal(await evaluate("!document.querySelector('#other-benefits-field').hidden && document.querySelector('#salary-preview').textContent.includes('13,607.75') && document.querySelector('#other_benefits').required"), true);
    await evaluate("document.querySelector('[name=benefit_other]').checked=false; document.querySelector('[name=benefit_other]').dispatchEvent(new Event('change', {bubbles:true})); true");
    assert.equal(await evaluate("document.querySelector('#other-benefits-field').hidden && document.querySelector('#other_benefit_amount').disabled && !document.querySelector('#other_benefits').required && document.querySelector('#salary-preview').textContent.includes('13,107.50')"), true);
    await evaluate("document.querySelector('[name=benefit_other]').checked=true; document.querySelector('[name=benefit_other]').dispatchEvent(new Event('change', {bubbles:true})); true");
    await evaluate("document.querySelector('[data-add-row=salary]').click(); true");
    assert.equal(await evaluate("document.querySelectorAll('#salary-rows .repeat-row').length"), 2);
    await screenshot('employee-salary-form.png', 1440, 1100);
    await screenshot('employee-salary-form-mobile.png', 390, 844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
    await command('Emulation.setDeviceMetricsOverride', {width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await navigate(employeeProfileUrl);
    await evaluate("document.querySelector('#other_benefit_amount').value='500.25'; document.querySelector('#other_benefits').value='Travel allowance'; document.querySelector('#other_benefit_amount').dispatchEvent(new Event('input', {bubbles:true})); true");
    assert.equal(await evaluate("document.querySelector('#current-benefits-preview').textContent.includes('13,607.75')"), true);
    await evaluate("document.querySelector('#current-benefits-form').requestSubmit(); true");
    await waitFor("document.readyState==='complete' && document.body.textContent.includes('Benefits saved.')");
    assert.equal(await evaluate("document.querySelector('.benefits-note').textContent.includes('500.25') && document.querySelector('.benefits-note').textContent.includes('Travel allowance') && document.querySelector('#other_benefit_amount').value==='500.25'"), true);
    await screenshot('employee-benefits-management.png', 1440, 1100);
    await screenshot('employee-benefits-management-mobile.png', 390, 844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
    await command('Emulation.setDeviceMetricsOverride', {width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await navigate('manager-leave-requist.php');
    assert.equal(await evaluate('Boolean(document.querySelector("input[value=\'delete_leave\']"))'), true);
    await navigate('manager-dailywork.php');
    await evaluate("document.querySelector('[data-range-preset]').value='week'; document.querySelector('[data-range-preset]').dispatchEvent(new Event('change')); true");
    const dates = await evaluate("[document.querySelector('[name=from_date]').value,document.querySelector('[name=to_date]').value]");
    assert.equal((new Date(dates[1]) - new Date(dates[0])) / 86400000, 6);
    await evaluate("const select=document.querySelector('[data-filter-department]'); select.value=Array.from(select.options).find(option=>option.textContent==='Website').value; select.dispatchEvent(new Event('change')); true");
    await waitFor("location.search.includes('department=') && document.readyState === 'complete'");
    await waitFor("!Array.from(document.querySelector('#employee').options).some(option=>option.textContent==='Employee seo')");
    const reportFilters = await evaluate("['department','employee','from_date','to_date'].map(id=>document.getElementById(id).value)");
    assert.equal(await evaluate("document.querySelector('[data-view-work-report]').tagName"), 'A');
    await evaluate("document.querySelector('[data-view-work-report]').click(); true");
    await waitFor("location.pathname.endsWith('manager-work-details.php') && document.readyState==='complete'");
    assert.equal(await evaluate("document.querySelector('h1').textContent==='Daily work details' && document.querySelectorAll('.work-report-entry').length>0 && document.body.textContent.includes('Time spent') && document.body.textContent.includes('Remark')"),true);
    await screenshot('daily-work-details.png',1440,1100);
    await screenshot('daily-work-details-mobile.png',390,844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
    await evaluate("document.querySelector('[data-back-to-reports]').click(); true");
    await waitFor("location.pathname.endsWith('manager-dailywork.php') && document.readyState==='complete'");
    assert.deepEqual(await evaluate("['department','employee','from_date','to_date'].map(id=>document.getElementById(id).value)"),reportFilters);
    await navigate('manager-monthly-design-report.php');
    assert.equal(await evaluate("document.querySelector('h1').textContent==='Work report' && document.body.textContent.includes('Posters') && document.body.textContent.includes('Reels / Videos') && document.body.textContent.includes('Campaign video')"),true);
    await screenshot('monthly-design-report.png',1440,1100);
    await screenshot('monthly-design-report-mobile.png',390,844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'),true);
    await evaluate("document.querySelector('.signout').requestSubmit(); true");
    await waitFor("location.pathname.endsWith('login.php') && Boolean(document.querySelector('#username'))");
    await login('website.test', 'website-employee-dashboard.php');
    await command('Network.deleteCookies',{name:'bhavi_portal',url:baseUrl+'/'});
    await navigate('website-employee-dashboard.php');
    assert.equal(await evaluate("document.querySelector('.role-badge').textContent"),'Employee');
    await evaluate("document.querySelector('[data-attendance-date]').dataset.attendanceDate='2000-01-01'; document.dispatchEvent(new Event('visibilitychange')); true");
    assert.equal(await evaluate("document.querySelector('.attendance-control [name=action]').value==='login' && !document.querySelector('[data-attendance-logout]') && document.querySelector('[data-attendance-card] strong').textContent==='Not logged in'"),true);
    await navigate('website-employee-dashboard.php');
    await screenshot('employee-dashboard.png', 1440, 1100);
    assert.equal(await evaluate("document.querySelector('.role-badge').textContent"), 'Employee');
    await navigate('employee-profile.php');
    assert.equal(await evaluate("document.body.textContent.includes('13,607.75')"), true);
    assert.equal(await evaluate("document.querySelector('.benefits-note').textContent.includes('500.25') && document.querySelector('.benefits-note').textContent.includes('Travel allowance') && !document.querySelector('#current-benefits-form')"), true);
    assert.equal(await evaluate("document.body.textContent.includes('website.test') && document.body.textContent.includes('Guardian number') && document.body.textContent.includes('Role / job title')"), true);
    await screenshot('employee-own-salary.png', 1440, 1100);
    await screenshot('employee-own-salary-mobile.png', 390, 844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
    await command('Emulation.setDeviceMetricsOverride', {width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await navigate('admin-employees.php');
    assert.equal(await evaluate("document.querySelectorAll('table tbody tr').length === 1 && !document.body.textContent.includes('Employee seo')"), true);
    assert.equal(await evaluate("Boolean(document.querySelector('a[href^=\"employee-profile.php?id=\"]'))"), true);
    await navigate(clientProfileUrl);
    assert.equal(await evaluate("document.body.textContent.includes('Pinterest') && !document.body.textContent.includes('PRIVATE-PACKAGE-TEST') && !document.body.textContent.includes('3,900.00')"), true);
    await navigate('employee-assigned-work.php');
    const assignedDateUrl = await evaluate("document.querySelector('#assigned-work a[href*=assignment_date]').getAttribute('href')");
    await navigate(assignedDateUrl);
    assert.equal(await evaluate("document.querySelectorAll('#assigned-work input[type=radio]').length >= 2"), true);
    assert.equal(await evaluate("document.querySelector('[name=time_spent_hours]').value"), '6 hours 15 min');
    await evaluate("document.querySelector('[name=time_spent_hours]').value='24:00'; document.querySelector('#assigned-work form').requestSubmit(); true");
    await waitFor("location.search.includes('assignment_date=') && document.readyState==='complete' && document.querySelector('[name=time_spent_hours]')?.value==='24 hours'");
    await navigate(assignedDateUrl);
    assert.equal(await evaluate("document.querySelector('[name=time_spent_hours]').value"), '24 hours');
    await navigate('employee-daily-work.php');
    assert.equal(await evaluate("document.querySelector('#client_id').required"), false);
    assert.equal(await evaluate("document.querySelector('[name=website_new_count]').required"), false);
    assert.equal(await evaluate("Boolean(document.querySelector('#assigned-work'))"), false);
    assert.equal(await evaluate("document.querySelector('[name=time_spent_hours]').type"), 'text');
    await screenshot('employee-daily-work.png', 1440, 1000);
    await navigate('manager-notification.php');
    assert.equal(await evaluate("document.querySelectorAll('.notification-day').length >= 2"), true);
    assert.equal(await evaluate("document.querySelector('.notification-day').open"), false);
    await evaluate("document.querySelector('.notification-day summary').click(); true");
    assert.equal(await evaluate("document.querySelector('.notification-day').open"), true);
    await screenshot('notifications-by-day.png', 1440, 1000);
    await navigate('my-leave-requests.php');
    assert.equal(await evaluate("document.body.textContent.includes('Please complete the handover <today>')"), true);
    await screenshot('employee-mobile.png', 390, 844);
    await evaluate("document.querySelector('.menu-toggle').click(); true");
    assert.equal(await evaluate("document.querySelector('.portal-sidebar').classList.contains('open')"), true);
    assert.equal(await evaluate("document.documentElement.scrollWidth <= innerWidth"), true);
    await evaluate("document.querySelector('.signout').requestSubmit(); true");
    await waitFor("location.pathname.endsWith('login.php') && Boolean(document.querySelector('#username'))");
    await login('design_video.test', 'design-employee-dashboard.php');
    await navigate('employee-daily-work.php');
    assert.deepEqual(await evaluate("Array.from(document.querySelector('[data-daily-task] select').options).slice(1).map(option=>option.textContent)"), ['Poster','Video Editing','Carousel']);
    assert.equal(await evaluate("document.querySelector('[data-remove-daily-task]').disabled"), true);
    await evaluate("document.querySelector('[data-add-daily-task]').click(); document.querySelector('[data-add-daily-task]').click(); document.querySelectorAll('[data-remove-daily-task]')[1].click(); document.querySelector('[data-add-daily-task]').click(); true");
    assert.equal(await evaluate("document.querySelector('[name=task_count]').value"), '3');
    assert.equal(await evaluate("const controls=Array.from(document.querySelectorAll('[data-daily-work-form] [id]')); new Set(controls.map(control=>control.id)).size===controls.length"), true);
    await evaluate("document.querySelectorAll('[data-daily-task]').forEach((task,index)=>{task.querySelector('[name$=\"[work_type]\"]').value=['poster','video_editing','carousel'][index]; task.querySelector('[name$=\"[task_title]\"]').value='Browser creative task '+index; task.querySelector('[name$=\"[time_spent_hours]\"]').value=['45 min','02:30','1.25'][index]; task.querySelector('textarea').value='Browser saved remark '+index;}); true");
    await screenshot('creative-daily-work.png', 1440, 1100);
    await screenshot('creative-daily-work-mobile.png', 390, 844);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
    await evaluate("document.querySelector('[data-daily-work-form]').requestSubmit(); true");
    await waitFor("location.pathname.endsWith('employee-work-history.php') && new URLSearchParams(location.search).get('range') === 'day' && document.readyState==='complete'");
    assert.equal(await evaluate("document.body.textContent.includes('Browser creative task 2') && document.body.textContent.includes('2 hours 30 min') && document.body.textContent.includes('Video Editing') && document.body.textContent.includes('Browser saved remark 1')"), true);
    for (const width of [320, 390]) {
      await command('Emulation.setDeviceMetricsOverride', { width, height: 844, deviceScaleFactor: 1, mobile: true });
      assert.equal(await evaluate(`Array.from(document.querySelectorAll('.sw-day')).every(day => {
        const cell = day.getBoundingClientRect();
        return Array.from(day.querySelectorAll('small span')).every(label => {
          const range = new Range();
          range.selectNodeContents(label);
          const text = range.getBoundingClientRect();
          return text.left >= cell.left - 1 && text.right <= cell.right + 1;
        });
      })`), true, `Work history date labels fit at ${width}px`);
      assert.equal(await evaluate("getComputedStyle(document.querySelector('.sw-entry-row')).display === 'grid' && document.querySelector('.sw-task-cell').checkVisibility() && document.querySelector('.sw-actions').getBoundingClientRect().right <= document.querySelector('.sw-sheet').getBoundingClientRect().right"), true, `Work history task and actions fit at ${width}px`);
    }
    const previousDay = await evaluate("document.querySelector('.sw-day.active').previousElementSibling.href");
    await navigate(previousDay);
    assert.equal(await evaluate("new URLSearchParams(location.search).get('range') === 'day' && !document.querySelector('.sw-sheet').textContent.includes('Browser creative task 2')"), true, 'Another day excludes today’s work');
    await navigate(await evaluate("document.querySelector('.sw-seg a[href*=\"range=week\"]').href"));
    assert.equal(await evaluate("document.querySelector('.sw-sheet').textContent.includes('Browser creative task 2')"), true, 'Week view includes today’s work again');
    console.log('PASS: Browser salary benefits, live previews, highlighted employee notes, client profiles, creative task add/remove/submit, time persistence and mobile layouts.');
  } finally {
    if (socket) socket.close();
    browser.kill();
    await new Promise(resolve => { if (browser.exitCode !== null) resolve(); else { browser.once('exit', resolve); setTimeout(resolve, 5000); } });
    const resolvedProfile = path.resolve(profile);
    const resolvedTemp = path.resolve(os.tmpdir());
    if (resolvedProfile.startsWith(resolvedTemp + path.sep) && path.basename(resolvedProfile).startsWith('bhavi-browser-')) { try { fs.rmSync(resolvedProfile, { recursive: true, force: true, maxRetries: 5, retryDelay: 250 }); } catch (error) { console.warn('Temporary browser profile cleanup:', error.code); } }
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
