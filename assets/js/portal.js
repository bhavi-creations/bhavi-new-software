document.querySelectorAll('[data-dialog]').forEach(button => button.addEventListener('click', () => {
  const dialog = document.getElementById(button.dataset.dialog);
  if (dialog) dialog.showModal();
}));
document.querySelectorAll('[data-close-dialog]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
document.querySelectorAll('dialog').forEach(dialog => dialog.addEventListener('click', event => {
  if (event.target === dialog) {
    const rect = dialog.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
  }
}));
document.querySelectorAll('form[data-confirm]').forEach(form => form.addEventListener('submit', event => {
  if (!window.confirm(form.dataset.confirm)) event.preventDefault();
}));
document.addEventListener('click', event => {
  const button = event.target.closest('[data-password-toggle]');
  if (!button) return;
  const input = document.getElementById(button.dataset.passwordToggle);
  if (!input) return;
  const show = input.type === 'password';
  input.type = show ? 'text' : 'password';
  button.setAttribute('aria-pressed', String(show));
  button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  button.title = show ? 'Hide password' : 'Show password';
});
(() => {
  const sidebar = document.getElementById('portalSidebar');
  const menu = document.querySelector('.menu-toggle');
  if (!sidebar || !menu) return;
  const close = sidebar.querySelector('.sidebar-close');
  const main = document.querySelector('.portal-main');
  const compact = window.matchMedia('(max-width: 1180px)');
  const setSidebar = open => {
    const wasOpen = sidebar.classList.contains('open');
    sidebar.classList.toggle('open', open);
    document.body.classList.toggle('sidebar-open', open);
    menu.setAttribute('aria-expanded', String(open));
    sidebar.inert = compact.matches && !open;
    main.inert = open;
    if (open) close.focus({ preventScroll: true });
    else if (wasOpen && compact.matches) menu.focus({ preventScroll: true });
  };
  setSidebar(false);
  compact.addEventListener('change', () => setSidebar(false));
  menu.addEventListener('click', () => setSidebar(true));
  close.addEventListener('click', () => setSidebar(false));
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && sidebar.classList.contains('open')) setSidebar(false);
  });
  document.addEventListener('click', event => {
    if (sidebar.classList.contains('open') && !sidebar.contains(event.target) && !menu.contains(event.target)) setSidebar(false);
  });

  const search = sidebar.querySelector('.nav-search input');
  if (!search) return;
  search.parentElement.hidden = false;
  const nav = document.getElementById('portalNav');
  const sections = [...nav.querySelectorAll('.nav-section')];
  const links = [...nav.querySelectorAll('a')];
  const empty = nav.querySelector('.nav-empty');
  const current = nav.querySelector('[aria-current="page"]');
  const revealCurrent = () => current?.scrollIntoView({ block: 'nearest' });
  revealCurrent();
  window.addEventListener('resize', () => {
    if (!search.value && !sidebar.contains(document.activeElement)) revealCurrent();
  });
  let previous;
  const filterMenu = () => {
    const query = search.value.trim().toLowerCase();
    // Allow matches in multiple groups, then restore the user's open group.
    if (query && !previous) {
      previous = sections.filter(section => section.open);
      sections.forEach(section => section.removeAttribute('name'));
    }
    for (const link of links) {
      const group = link.closest('details')?.querySelector('summary span').textContent || '';
      const label = link.querySelector('span').textContent;
      link.hidden = !label.toLowerCase().includes(query) && !group.toLowerCase().includes(query);
    }
    for (const section of sections) {
      section.hidden = !section.querySelector('a:not([hidden])');
      if (query) section.open = !section.hidden;
      else if (previous) section.open = previous.includes(section);
    }
    if (!query && previous) {
      sections.forEach(section => section.setAttribute('name', 'portal-nav'));
      previous = null;
    }
    empty.hidden = links.some(link => !link.hidden);
    nav.scrollTop = 0;
    if (!query) revealCurrent();
  };
  search.addEventListener('input', filterMenu);
  search.addEventListener('keydown', event => {
    if (!search.value) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      search.value = '';
      filterMenu();
    } else if (event.key === 'Enter' && search.value.trim()) {
      links.find(link => !link.hidden)?.click();
    }
  });
  for (const section of sections) {
    section.querySelector('summary').addEventListener('click', () => requestAnimationFrame(() => {
      if (section.open) section.scrollIntoView({ block: section.offsetHeight > nav.clientHeight ? 'start' : 'nearest' });
    }));
  }
})();
document.querySelectorAll('[data-department-select]').forEach(department => {
  const employee = document.getElementById(department.dataset.departmentSelect);
  const update = () => {
    Array.from(employee.options).forEach(option => {
      option.hidden = Boolean(option.dataset.department && department.value && department.value !== 'all' && option.dataset.department !== department.value);
      option.disabled = option.hidden;
    });
    if (employee.selectedOptions[0]?.disabled) employee.value = '';
  };
  department.addEventListener('change', update);
  update();
});
document.querySelectorAll('[data-range-preset]').forEach(select => {
  const from = document.querySelector('[name="from_date"]');
  const to = document.querySelector('[name="to_date"]');
  const allDates = select.form.querySelector('[name="all_dates"]');
  if (select.dataset.allDates === '1') select.value = 'all';
  if (allDates) {
    from.disabled = select.value === 'all';
    from.required = select.value !== 'all';
    to.disabled = select.value === 'all';
    to.required = select.value !== 'all';
  }
  select.addEventListener('change', () => {
    const from = document.querySelector('[name="from_date"]');
    const to = document.querySelector('[name="to_date"]');
    const allDates = select.form.querySelector('[name="all_dates"]');
    const isAllDates = select.value === 'all';
    if (allDates) allDates.value = isAllDates ? '1' : '0';
    if (from) { from.disabled = isAllDates; from.required = !isAllDates; }
    if (to) { to.disabled = isAllDates; to.required = !isAllDates; }
    if (select.value === 'custom' || isAllDates) return;
    const end = new Date(select.dataset.today + 'T12:00:00');
    const start = new Date(end);
    if (select.value === 'week') start.setDate(end.getDate() - 6);
    if (select.value === 'month') start.setDate(1);
    const format = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    from.value = format(start); to.value = format(end);
  });
});
document.querySelectorAll('[data-filter-department]').forEach(select => select.addEventListener('change', () => {
  select.form.querySelector('[name="employee"]').value = '';
  select.form.requestSubmit();
}));

document.querySelectorAll('[data-expires-at]').forEach(notification => {
  const expireAt = Date.parse(notification.dataset.expiresAt);
  if (!Number.isFinite(expireAt)) return;
  const expire = () => {
    const remaining = expireAt - Date.now();
    if (remaining > 0) {
      window.setTimeout(expire, Math.min(remaining, 2147483647));
      return;
    }
    const day = notification.closest('.notification-day');
    notification.remove();
    if (day) {
      const count = day.querySelector('[data-notification-day-count]');
      const remainingDayNotifications = day.querySelectorAll('.notification-link').length;
      if (count) count.textContent = `${remainingDayNotifications} notifications`;
      if (!remainingDayNotifications) day.remove();
    }
    const feed = document.querySelector('.employee-notification-feed');
    if (feed) {
      const count = feed.closest('.employee-notifications').querySelector('[data-notification-count]');
      const remainingNotifications = feed.querySelectorAll('.employee-notification-card').length;
      if (count) count.textContent = remainingNotifications;
      if (!remainingNotifications) {
        const empty = document.createElement('p');
        empty.className = 'muted';
        empty.textContent = 'No recent notifications. New messages stay here for 24 hours.';
        feed.replaceWith(empty);
      }
    }
  };
  expire();
});

// Reset only the attendance display at midnight in the portal's timezone.
// Portal authentication and yesterday's unfinished record stay intact.
(() => {
  const attendance = document.querySelector('form.sidebar-attendance[data-attendance-date]');
  if (!attendance) return;
  function refreshDay() {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {timeZone:'Asia/Kolkata',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()).map(part => [part.type,part.value]));
    const day = parts.year + '-' + parts.month + '-' + parts.day;
    if (attendance.dataset.attendanceDate === day) return;
    attendance.dataset.attendanceDate = day;
    attendance.querySelector('[name="action"]').value = 'login';
    attendance.querySelector('[data-attendance-time]')?.remove();
    attendance.querySelector('button span').textContent = 'Attendance login';
    const card = document.querySelector('[data-attendance-card]');
    if (card) {
      card.querySelector('strong').textContent = 'Not logged in';
      card.querySelector('p').textContent = 'Click “Attendance login” in the menu to start your day';
      card.querySelector('[data-attendance-logout]')?.remove();
    }
  }
  document.addEventListener('visibilitychange',refreshDay);
  setInterval(refreshDay,30000);
  refreshDay();
})();

// Wish popup (bottom corner): ✕ closes it for this visit; the next waiting wish slides in.
// Wishes get a burst of sprinkles; warnings show in red.
(() => {
  const dock = document.querySelector('[data-wish-dock]');
  if (!dock) return;
  const canvas = dock.querySelector('[data-wish-sprinkles]');
  const ctx = canvas.getContext('2d');
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  let pieces = [], frame = 0;
  const resize = () => { canvas.width = window.innerWidth; canvas.height = window.innerHeight; };
  const sprinkle = danger => {
    if (reduce) return;
    resize();
    const colors = danger ? ['#d92d20', '#f04438', '#fda29b', '#b42318'] : ['#d6ad48', '#e2bf62', '#1769d2', '#f04438', '#12b76a', '#7a5af8', '#ffffff'];
    const card = dock.querySelector('.wish-card:not([hidden])')?.getBoundingClientRect();
    const ox = card ? card.left + card.width / 2 : canvas.width - 180, oy = card ? card.top + 20 : canvas.height - 300;
    pieces = Array.from({length: danger ? 60 : 160}, () => ({
      x: danger ? ox : Math.random() * canvas.width, y: danger ? oy : -20 - Math.random() * canvas.height * 0.5,
      vx: danger ? (Math.random() - 0.5) * 9 : (Math.random() - 0.5) * 2.5, vy: danger ? -Math.random() * 8 - 2 : Math.random() * 3 + 2,
      size: Math.random() * 6 + 4, rot: Math.random() * Math.PI, spin: (Math.random() - 0.5) * 0.3,
      color: colors[Math.floor(Math.random() * colors.length)], life: 0
    }));
    cancelAnimationFrame(frame);
    const tick = () => {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      pieces = pieces.filter(p => p.y < canvas.height + 30 && p.life < 420);
      pieces.forEach(p => {
        p.life++; p.vy += danger ? 0.25 : 0.03; p.x += p.vx; p.y += p.vy; p.rot += p.spin;
        ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.rot); ctx.fillStyle = p.color;
        ctx.fillRect(-p.size / 2, -p.size / 4, p.size, p.size / 2); ctx.restore();
      });
      if (pieces.length) frame = requestAnimationFrame(tick); else ctx.clearRect(0, 0, canvas.width, canvas.height);
    };
    tick();
  };
  const showCurrent = () => {
    const card = dock.querySelector('.wish-card:not([hidden])');
    if (!card) { dock.remove(); return; }
    card.classList.remove('is-in'); void card.offsetWidth; card.classList.add('is-in');
    sprinkle(card.dataset.tone === 'danger');
  };
  dock.addEventListener('click', event => {
    const close = event.target.closest('[data-wish-close]');
    if (!close) return;
    const card = close.closest('.wish-card');
    const body = new FormData(); body.append('csrf', dock.dataset.csrf); body.append('id', card.dataset.wish);
    fetch('wish-seen.php', {method: 'POST', body, credentials: 'same-origin'}).catch(() => {});
    card.classList.add('is-out');
    setTimeout(() => {
      card.remove();
      const next = dock.querySelector('.wish-card[hidden]');
      if (next) next.hidden = false;
      showCurrent();
    }, 220);
  });
  window.addEventListener('resize', () => { if (pieces.length) resize(); });
  setTimeout(showCurrent, 350);
})();

// Big files (long videos…) go to the server in small pieces (upload-chunk.php): no single request is too big
// for the hosting limits, and a dropped connection only repeats one piece instead of the whole video.
// bhaviChunkUpload(form, onProgress) sends every chosen file of the form that way, then swaps the file inputs
// for "__chunked_files[]" tokens, so the normal form submit carries only text. The server
// (includes/chunk-upload.php) puts the files back into $_FILES. Returns { restore() } to undo the swap.
// extraFiles supplies in-memory recordings that do not belong to a file input.
window.bhaviChunkUpload = async (form, onProgress, { extraFiles = [], maxPieceBytes = Infinity } = {}) => {
  const csrf = (form.querySelector('input[name="csrf"]') || {}).value || '';
  const pieceBytes = Math.min(Number(document.body.dataset.chunkBytes) || 2 * 1024 * 1024, maxPieceBytes);
  const inputs = [...form.querySelectorAll('input[type=file]')].filter(input => !input.disabled && input.name && input.files && input.files.length);
  const jobs = inputs.flatMap(input => [...input.files].map(file => ({ field: input.name, file }))).concat(extraFiles);
  const total = jobs.reduce((sum, job) => sum + job.file.size, 0) || 1;
  const added = [];
  const restore = () => { added.forEach(el => el.remove()); inputs.forEach(input => { input.disabled = false; }); };
  const newId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  const sendPiece = async body => {
    for (let attempt = 1; ; attempt++) {
      const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 180000);
      try {
        const response = await fetch('upload-chunk.php', { method: 'POST', body, credentials: 'same-origin', signal: controller.signal });
        const data = await response.json().catch(() => ({ error: 'The server returned an invalid answer (' + response.status + ').' }));
        if (!response.ok || data.error) {
          const error = new Error(data.error || 'Upload failed (' + response.status + ').');
          error.final = response.status >= 400 && response.status < 500 && response.status !== 408 && response.status !== 429;
          throw error;
        }
        return data;
      } catch (error) {
        if (error.final || attempt >= 8) throw error;
        await new Promise(resolve => setTimeout(resolve, Math.min(15000, 1500 * attempt))); // wait for the network, then repeat this piece
      } finally { clearTimeout(timer); }
    }
  };
  let done = 0;
  try {
    for (let i = 0; i < jobs.length; i++) {
      const { field, file } = jobs[i];
      if (!file.size) throw new Error('"' + file.name + '" is empty. Choose the file again.');
      const id = newId();
      let token = '';
      for (let offset = 0; offset < file.size;) {
        const end = Math.min(file.size, offset + pieceBytes), body = new FormData();
        body.append('csrf', csrf); body.append('upload_id', id); body.append('offset', String(offset));
        body.append('size', String(file.size)); body.append('name', file.name);
        body.append('chunk', file.slice(offset, end), 'chunk');
        const result = await sendPiece(body);
        offset = end;
        if (result.done) token = result.token;
        if (onProgress) onProgress({ loaded: done + offset, total, file, index: i, count: jobs.length });
      }
      if (!token) throw new Error('The server did not finish saving "' + file.name + '". Try again.');
      done += file.size;
      const hidden = document.createElement('input');
      hidden.type = 'hidden'; hidden.name = '__chunked_files[]'; hidden.value = token + '|' + field;
      form.appendChild(hidden); added.push(hidden);
    }
  } catch (error) { restore(); throw error; }
  inputs.forEach(input => { input.disabled = true; }); // the files are on the server now; do not send them again
  return { restore };
};
window.bhaviChunkUploadReady = () => !!(window.fetch && window.FormData && window.crypto && window.crypto.getRandomValues && window.AbortController && document.body && document.body.dataset.chunkBytes);

// Validate before sending any pieces so an incomplete report keeps the selected PDF.
document.querySelectorAll('form[data-upload-progress="work-pdf"]').forEach(form => {
  const days = form.elements.namedItem('result_days'), reason = form.elements.namedItem('result_reason');
  if (days && reason) {
    const checkResults = () => days.setCustomValidity(days.value || reason.value.trim() ? '' : 'Enter the number of days or a reason.');
    days.addEventListener('input', checkResults);
    reason.addEventListener('input', checkResults);
    checkResults();
  }
  form.addEventListener('change', event => {
    const input = event.target;
    if (input.type !== 'file') return;
    const file = input.files[0];
    input.setCustomValidity(file && (!/\.pdf$/i.test(file.name) || file.size > 100 * 1024 * 1024) ? 'Choose a PDF up to 100 MB.' : '');
    input.reportValidity();
  });
});

// Forms marked data-upload-progress (assign work, re-upload a file…): when the chosen files are big, upload them
// piece by piece with a progress bar, then submit the form normally. Small uploads keep the normal form submit.
document.querySelectorAll('form[data-upload-progress]').forEach(form => form.addEventListener('submit', async event => {
  if (event.defaultPrevented || !window.bhaviChunkUploadReady()) return;
  const files = [...form.querySelectorAll('input[type=file]')].filter(input => !input.disabled).flatMap(input => [...(input.files || [])]);
  const total = files.reduce((sum, file) => sum + file.size, 0);
  const respectServerLimit = ['work-pdf', 'chat-restore'].includes(form.dataset.uploadProgress);
  if (total < 5 * 1024 * 1024 && (!respectServerLimit || (files.length <= 20 && total < Number(document.body.dataset.chunkBytes)))) return;
  event.preventDefault();
  const submitter = event.submitter;
  const mb = bytes => bytes >= 1073741824 ? (bytes / 1073741824).toFixed(2) + ' GB' : (bytes / 1048576).toFixed(bytes < 104857600 ? 1 : 0) + ' MB';
  const box = document.createElement('div');
  box.className = 'upload-progress';
  box.setAttribute('role', 'status');
  box.innerHTML = '<div class="upload-progress-card"><strong>Uploading files…</strong><p data-up-text>Starting…</p><div class="upload-progress-bar"><span data-up-bar></span></div><small>Please keep this page open until it finishes.</small></div>';
  document.body.appendChild(box);
  const text = box.querySelector('[data-up-text]'), bar = box.querySelector('[data-up-bar]');
  const buttons = [...form.querySelectorAll('button[type=submit],button:not([type])')];
  buttons.forEach(b => { b.disabled = true; });
  let uploading = true;
  const guard = e => { if (uploading) { e.preventDefault(); e.returnValue = ''; } };
  window.addEventListener('beforeunload', guard);
  try {
    await window.bhaviChunkUpload(form, p => {
      const pct = Math.min(100, Math.floor(p.loaded / p.total * 100));
      bar.style.width = pct + '%';
      text.textContent = (p.count > 1 ? (p.index + 1) + ' of ' + p.count + ' · ' : '') + pct + '% · ' + mb(p.loaded) + ' of ' + mb(p.total);
    });
    text.textContent = 'Upload complete — saving…';
    if (submitter && submitter.name) {
      const s = document.createElement('input'); s.type = 'hidden'; s.name = submitter.name; s.value = submitter.value; form.appendChild(s);
    }
    uploading = false;
    window.removeEventListener('beforeunload', guard);
    HTMLFormElement.prototype.submit.call(form);
  } catch (error) {
    uploading = false;
    window.removeEventListener('beforeunload', guard);
    text.textContent = (error && error.message) || 'Upload stopped — check your internet connection and try again.';
    box.classList.add('is-error');
    buttons.forEach(b => { b.disabled = false; });
    setTimeout(() => box.remove(), 8000);
  }
}));

// Live alerts on every page: new chat messages and other notifications pop up (WhatsApp-style card with the
// sender and the message, plus a screen notification when the window is not in front), and the Chat /
// Notifications badges in the sidebar update without reloading. Polls notifications-poll.php every 8 seconds.
(() => {
  const pollUrl = document.body && document.body.dataset.livePoll;
  if (!pollUrl || !window.fetch) return;
  const KEY = 'bhaviLiveNotifAt';
  let after = NaN;
  try { after = parseInt(localStorage.getItem(KEY) || '', 10); } catch (_) {}
  // The chat open on this page (chat.php?id=…), if any: its messages already show live there.
  const openChat = () => { const room = document.querySelector('[data-chat-room][data-conversation]'); return room ? Number(room.dataset.conversation) || 0 : 0; };
  // "Looking at the page" = tab visible AND the browser window in front (not minimised, no other app on top).
  const looking = () => document.visibilityState === 'visible' && document.hasFocus();
  const setBadge = (href, count) => {
    document.querySelectorAll('.portal-sidebar a[href="' + href + '"]').forEach(link => {
      if (link.closest('.sectioned-nav')) {
        let badge = link.querySelector('.nav-badge');
        if (!count) { if (badge) badge.remove(); return; }
        if (!badge) { badge = document.createElement('em'); badge.className = 'nav-badge'; link.querySelector('.nav-dot')?.remove(); link.appendChild(badge); }
        badge.textContent = count > 99 ? '99+' : String(count);
      } else {
        const label = link.querySelector('span'); if (!label) return;
        label.textContent = label.textContent.replace(/\s\(\d+\)$/, '') + (count ? ' (' + count + ')' : '');
      }
    });
  };
  // Short "ding" for a new alert. Browsers allow sound only after the user has clicked on the page once.
  const AC = window.AudioContext || window.webkitAudioContext;
  let audio = null;
  document.addEventListener('pointerdown', () => { try { if (AC && !audio) audio = new AC(); if (audio && audio.state === 'suspended') audio.resume(); } catch (_) {} }, { once: true });
  const ding = () => {
    try {
      if (!audio || audio.state !== 'running') return;
      const t = audio.currentTime;
      [880, 1320].forEach((freq, i) => {
        const o = audio.createOscillator(), g = audio.createGain(), s = t + i * 0.12;
        o.type = 'sine'; o.frequency.value = freq;
        g.gain.setValueAtTime(0.0001, s); g.gain.exponentialRampToValueAtTime(0.18, s + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, s + 0.2);
        o.connect(g); g.connect(audio.destination); o.start(s); o.stop(s + 0.22);
      });
    } catch (_) {}
  };
  // WhatsApp-style popup card: round avatar with initials, sender name, "now", the message, and Reply / Open.
  let box = null;
  const initials = name => name.split(/\s+/).filter(Boolean).slice(0, 2).map(p => p.charAt(0).toUpperCase()).join('') || '•';
  const toast = item => {
    if (!box) { box = document.createElement('div'); box.className = 'live-toasts'; box.setAttribute('role', 'status'); box.setAttribute('aria-live', 'polite'); document.body.appendChild(box); }
    const isChat = item.chat > 0 || item.title.indexOf('💬') === 0;
    const name = item.title.replace(/^💬\s*/u, '');
    const card = document.createElement('a'); card.className = 'live-toast' + (isChat ? ' is-chat' : ''); card.href = item.url;
    const avatar = document.createElement('span'); avatar.className = 'live-toast-avatar'; avatar.textContent = isChat ? initials(name.split(' · ')[0]) : '🔔'; avatar.setAttribute('aria-hidden', 'true');
    const head = document.createElement('span'); head.className = 'live-toast-head';
    const title = document.createElement('strong'); title.textContent = name;
    const when = document.createElement('small'); when.textContent = 'now';
    head.append(title, when);
    const text = document.createElement('span'); text.className = 'live-toast-msg'; text.textContent = item.message;
    const action = document.createElement('span'); action.className = 'live-toast-action'; action.textContent = isChat ? '↩ Reply' : 'Open →';
    const close = document.createElement('button'); close.type = 'button'; close.className = 'live-toast-close'; close.setAttribute('aria-label', 'Close'); close.textContent = '×';
    close.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); card.remove(); });
    const body = document.createElement('span'); body.className = 'live-toast-body'; body.append(head, text, action);
    card.append(avatar, body, close); box.prepend(card);
    while (box.children.length > 3) box.lastElementChild.remove();
    // Stays 20 s for chat (10 s for others); paused while the mouse is on it.
    let timer = setTimeout(() => card.remove(), isChat ? 20000 : 10000);
    card.addEventListener('mouseenter', () => clearTimeout(timer));
    card.addEventListener('mouseleave', () => { timer = setTimeout(() => card.remove(), 6000); });
  };
  const desktop = item => {
    try {
      if (!('Notification' in window) || Notification.permission !== 'granted') return false;
      // The tag changes with each newer message, so a chat that gets another message alerts again.
      const n = new Notification(item.title, { body: item.message, tag: 'bhavi-' + item.id + '-' + item.at, icon: 'assets/img/favicon.svg', requireInteraction: item.chat > 0 });
      n.onclick = () => { window.focus(); location.href = item.url; n.close(); };
      return true;
    } catch (_) { return false; }
  };
  // Unseen alerts show in the tab title, e.g. "(2) Chat · Bhavi", until the window is in front again.
  const baseTitle = document.title; let unseen = 0;
  const markUnseen = () => { unseen++; document.title = '(' + unseen + ') ' + baseTitle; };
  window.addEventListener('focus', () => { if (unseen) { unseen = 0; document.title = baseTitle; } });
  // "Turn on alerts" button: browsers only allow the permission prompt after a click, so show a clear button
  // until the user allows (or blocks) screen notifications. Needs https:// (or localhost).
  const canAsk = () => { try { return 'Notification' in window && window.isSecureContext && Notification.permission === 'default'; } catch (_) { return false; } };
  if (canAsk()) {
    let dismissed = false; try { dismissed = sessionStorage.getItem('bhaviAlertsLater') === '1'; } catch (_) {}
    if (!dismissed) {
      const bar = document.createElement('div'); bar.className = 'live-alerts-ask'; bar.setAttribute('role', 'region'); bar.setAttribute('aria-label', 'Message alerts');
      const text = document.createElement('span'); text.textContent = 'Get chat and message alerts on your screen, even when this tab is in the background.';
      const on = document.createElement('button'); on.type = 'button'; on.className = 'live-alerts-on'; on.textContent = '🔔 Turn on alerts';
      const later = document.createElement('button'); later.type = 'button'; later.className = 'live-alerts-later'; later.textContent = 'Later';
      on.addEventListener('click', () => {
        let answered = false;
        const done = res => {
          if (answered) return; answered = true; bar.remove();
          if (res === 'granted') { try { new Notification('Alerts are on', { body: 'New chat messages and notifications will show here.', icon: 'assets/img/favicon.svg' }); } catch (_) {} }
        };
        try { const r = Notification.requestPermission(done); if (r && r.then) r.then(done); } catch (_) { bar.remove(); }
      });
      later.addEventListener('click', () => { bar.remove(); try { sessionStorage.setItem('bhaviAlertsLater', '1'); } catch (_) {} });
      bar.append(text, on, later);
      // Shown at the top of the page content (not floating), so it never covers the top bar or the popups.
      const main = document.querySelector('.portal-content'); if (main) main.prepend(bar); else document.body.appendChild(bar);
    }
  }
  let busy = false;
  async function poll() {
    if (busy) return; busy = true;
    try {
      const r = await fetch(pollUrl + '?after=' + (Number.isFinite(after) ? after : 0), { credentials: 'same-origin', cache: 'no-store' });
      if (!r.ok) return;
      const data = await r.json(); if (!data.ok) return;
      setBadge('chat.php', Number(data.chat_unread) || 0);
      setBadge('manager-notification.php', Number(data.unread) || 0);
      if (Number.isFinite(after)) {
        let any = false;
        (data.items || []).slice().reverse().forEach(item => {
          item.chat = Number(item.chat) || 0;
          if (item.chat && item.chat === openChat() && looking()) return; // reading this chat right now
          if (!looking()) { desktop(item); markUnseen(); }
          if (document.visibilityState === 'visible') toast(item);
          any = true;
        });
        if (any && document.visibilityState === 'visible') ding();
      }
      after = Math.max(Number.isFinite(after) ? after : 0, Number(data.latest) || 0);
      try { localStorage.setItem(KEY, String(after)); } catch (_) {}
    } catch (_) {} finally { busy = false; }
  }
  poll();
  setInterval(poll, 8000);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') poll(); });
})();
