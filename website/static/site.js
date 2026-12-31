'use strict';
(() => {
  const { lang, root, page, text, phones } = JSON.parse(document.getElementById('data').textContent);
  const $ = (selector, from = document) => from.querySelector(selector);
  const $$ = (selector, from = document) => [...from.querySelectorAll(selector)];
  const t = (key, values = {}) => text[key].replace(/\{(\w+)\}/g, (_, name) => values[name]);
  const hex = (n) => '0x' + n.toString(16).toUpperCase().padStart(8, '0');

  // Every text from a feed goes in as text, never as HTML.
  function el(tag, attributes = {}, ...children) {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
      if (name === 'onclick') node.addEventListener('click', value);
      else if (value !== null) node.setAttribute(name, value);
    }
    node.append(...children.filter((c) => c !== null));
    return node;
  }

  function size(bytes) {
    const mb = bytes / 1048576;
    const number = (n, digits) => n.toLocaleString(lang, { maximumFractionDigits: digits, minimumFractionDigits: digits });
    return mb >= 1 ? t('mb', { n: number(mb, 1) }) : t('kb', { n: number(Math.max(1, Math.round(bytes / 1024)), 0) });
  }

  async function get(url) {
    const answer = await fetch(url, { cache: 'no-store' });
    if (!answer.ok) throw new Error(`${url}: ${answer.status}`);
    return answer.json();
  }

  // The file's own name, which V_KLay and the phone's Files show, follows the digest.
  const link = (file) => `${file.url}/${encodeURIComponent(file.name)}`;

  // ---- The chosen phone: in the address if it was linked, otherwise from the last visit.

  const find = (name) => phones.find((p) => p.name.toLowerCase() === String(name).toLowerCase());
  const saved = () => { try { return localStorage.getItem('fw89-phone'); } catch { return null; } };
  let phone = find(new URLSearchParams(location.search).get('phone')) || find(saved()) || phones[0];

  function address(changes) {
    const url = new URL(location);
    for (const [key, value] of Object.entries(changes)) {
      if (value) url.searchParams.set(key, value);
      else url.searchParams.delete(key);
    }
    history.replaceState(null, '', url);
    navigation();
  }

  function navigation() {
    // Carry a linked model through the whole visit, even with storage disabled.
    for (const a of $$('a[href^="/"]:not([data-language]):not([download])')) {
      const url = new URL(a.href);
      url.searchParams.set('phone', phone.name);
      if (a.hasAttribute('data-back')) {
        const q = new URLSearchParams(location.search).get('q');
        if (q) {
          url.searchParams.set('q', q);
          a.textContent = t('results');
        }
      }
      a.href = url.pathname + url.search + url.hash;
    }
    for (const a of $$('[data-language]')) {
      const path = location.pathname.replace(/^\/ru(?=\/|$)/, '') || '/';
      a.href = (a.lang === 'ru' ? '/ru' : '') + path + location.search + location.hash;
    }
  }

  let changed = () => {};
  function choose(name) {
    phone = find(name);
    try { localStorage.setItem('fw89-phone', phone.name); } catch { /* a private window */ }
    address({ phone: phone.name });
    changed();
  }

  function selects() {
    for (const select of $$('select[data-phone]')) {
      select.append(...phones.map((p) => el('option', { value: p.name }, p.name)));
      select.value = phone.name;
      select.addEventListener('change', () => choose(select.value));
    }
  }

  // ---- Firmware

  let feed;
  const releases = async () => (feed ||= (await get('/v1/firmware.json')).releases);
  const mine = (all, channel) => all.filter((r) => r.channel === channel && r.models.includes(phone.name.toLowerCase()));
  // For the install: the newest stable release that has cable files, otherwise the newest testing one.
  const installable = (all) => [...mine(all, 'stable'), ...mine(all, 'testing')].find((r) => r.zip);
  const written = (release) => release.files.filter((f) => f.phones.includes(phone.name.toLowerCase()));

  const title = (release) => release.number || release.version;

  function date(release) {
    const match = /^(\d{4})-(\d\d)-(\d\d)-\d\d$/.exec(release.release);
    if (!match) return release.release;
    return new Date(Date.UTC(match[1], match[2] - 1, match[3]))
      .toLocaleDateString(lang === 'en' ? 'en-GB' : lang, { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
  }

  const fileRow = (file) => el('li', { class: 'file' },
    el('div', {}, el('div', { class: 'break' }, file.name), el('div', { class: 'small' }, t(`file_${file.kind}`))),
    el('span', { class: 'small size' }, size(file.size)),
    el('a', { class: 'alt', href: link(file), download: file.name, 'aria-label': `${t('download')} ${file.name}` }, t('download')));

  function releaseFiles(release, id) {
    const box = el('div', { class: 'release' });
    if (release.description) box.append(el('p', { class: 'description-full' }, release.description));
    if (release.number) box.append(el('p', { class: 'small' }, t('commit', { commit: release.version })));
    if (release.zip) {
      box.append(el('h3', {}, t('first_install')), el('ul', { class: 'rows' }, fileRow(release.zip)),
        el('p', {}, el('a', { href: `${root}/install?phone=${phone.name}` }, t('how_to', { phone: phone.name }))));
    }
    box.append(el('h3', id ? { id } : {}, t('update')),
      el('ul', { class: 'rows' }, ...[release.update, ...release.packages].map(fileRow)),
      el('p', { class: 'quiet' }, t('update_how')));
    return box;
  }

  const older = (release) => el('li', {}, el('details', {},
    el('summary', {}, el('span', { class: 'version' }, title(release)), el('span', { class: 'small' }, date(release)),
      el('span', { class: 'more' }, t('show_files'))),
    releaseFiles(release)));

  async function firmware() {
    let channel = ['stable', 'testing', 'one-offs'].find((c) => c === new URLSearchParams(location.search).get('channel')) || 'stable';
    const latest = $('[data-latest]');
    changed = async () => {
      let list;
      try {
        const all = await releases();
        const buttons = $$('[data-channel]');
        for (const b of buttons) b.hidden = !mine(all, b.dataset.channel).length;
        if (!mine(all, channel).length) {
          channel = buttons.find(b => !b.hidden)?.dataset.channel || 'stable';
          address({ channel: channel === 'stable' ? '' : channel });
        }
        for (const b of buttons) b.setAttribute('aria-pressed', b.dataset.channel === channel);
        $('[data-about=one-offs]').hidden = channel !== 'one-offs';
        list = mine(all, channel);
      } catch (error) {
        console.error(error);
        latest.replaceChildren(el('p', { class: 'failed' }, t('failed')));
        $('[data-older]').hidden = true;
        return;
      }
      const oneoffs = channel === 'one-offs';
      const [first, ...rest] = list;
      if (!first) {
        latest.replaceChildren(el('p', { class: 'quiet' }, t(`none_${channel.replace('-', '')}`, { phone: phone.name })));
      } else if (oneoffs) {
        latest.replaceChildren(el('ul', { class: 'rows' }, ...list.map(older)));
      } else {
        latest.replaceChildren(el('div', { class: 'title' }, el('h2', {}, title(first)),
          el('span', { class: 'small' }, t(`latest_${channel}`, { date: date(first), phone: phone.name }))),
        releaseFiles(first, 'update'));
        if (location.hash === '#update') $('#update').scrollIntoView();
      }
      $('[data-older]').hidden = oneoffs || !rest.length;
      $('[data-older-list]').replaceChildren(...rest.map(older));
    };
    for (const b of $$('[data-channel]')) {
      b.addEventListener('click', () => {
        channel = b.dataset.channel;
        address({ channel: channel === 'stable' ? '' : channel });
        changed();
      });
    }
    await changed();
  }

  // ---- Home

  async function home() {
    const box = $('[data-phones]');
    box.append(...phones.map((p) => el('button', { type: 'button', class: 'chip', onclick: () => choose(p.name) }, p.name)));
    changed = async () => {
      for (const b of box.children) b.setAttribute('aria-pressed', b.textContent === phone.name);
      $('[data-tried]').textContent = t(phone.tried ? 'home_tried' : 'home_untried', { phone: phone.name });
      try {
        const [release] = mine(await releases(), 'stable');
        $('[data-version]').textContent = release ? `FW89 ${title(release)}` : '';
      } catch (error) { console.error(error); }
    };
    await changed();
  }

  // ---- Apps

  function icon(id, large) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS(ns, 'use');
    use.setAttribute('href', `/static/icons.svg#i${id}`);
    svg.append(use);
    return large ? svg : el('span', { class: 'icon' }, svg);
  }

  const catalog = (query) => get('/v1/apps?' + new URLSearchParams({ lang, ...query }));
  const here = () => ({ platform: phone.platform, screen: phone.screen });

  async function apps() {
    const form = $('[data-search]'), list = $('[data-apps]'), count = $('[data-count]'), more = $('[data-more]');
    form.q.value = new URLSearchParams(location.search).get('q') || '';
    const loading = count.textContent;
    let number = 0, last = 1, wait;
    function reset() {
      clearTimeout(wait);
      ++number;
      list.replaceChildren();
      count.textContent = loading;
      more.hidden = true;
    }
    async function load(next) {
      more.disabled = true;
      const own = ++number;
      const q = form.q.value.trim();
      let result;
      try {
        result = await catalog({ ...here(), q, page: next, limit: 25 });
      } catch (error) {
        console.error(error);
        if (own === number) { count.textContent = t('failed'); list.replaceChildren(); more.hidden = true; }
        return;
      }
      // An answer to older text must not replace a newer one.
      if (own !== number) return;
      more.disabled = false;
      last = next;
      const params = new URLSearchParams({ phone: phone.name });
      if (q) params.set('q', q);
      const rows = result.apps.map((a) => el('li', {}, el('a', { href: `${root}/apps/${a.name}?${params}` }, icon(a.icon),
        el('span', { class: 'text' },
          el('span', { class: 'name' }, el('b', {}, a.title), el('span', { class: 'small nowrap' }, `${a.version}, ${size(a.size)}`)),
          el('span', { class: 'description' }, a.description)))));
      list.append(...rows);
      more.hidden = list.children.length >= result.total;
      count.textContent = result.total ? t('app_count', { n: result.total, phone: phone.name })
        : t(q ? 'app_nothing' : 'app_none', { phone: phone.name });
    }
    function search(delay = 0) {
      reset();
      address({ q: form.q.value.trim() });
      if (delay) wait = setTimeout(() => load(1), delay);
      else load(1);
    }
    changed = search;
    form.q.addEventListener('input', () => search(200));
    form.addEventListener('submit', (event) => { event.preventDefault(); search(); });
    more.addEventListener('click', () => load(last + 1));
    await load(1);
  }

  function screenshots() {
    const viewer = $('[data-viewer]'), image = $('img', viewer);
    const prev = $('[data-prev]'), next = $('[data-next]');
    let pictures = [], index = 0;
    function show(i) {
      index = (i + pictures.length) % pictures.length;
      image.src = pictures[index].src;
      image.alt = pictures[index].alt;
      $('#shot-title').textContent = (index + 1) + ' / ' + pictures.length;
      if (!viewer.open) viewer.showModal();
    }
    $('[data-close]').onclick = () => viewer.close();
    prev.onclick = () => show(index - 1);
    next.onclick = () => show(index + 1);
    viewer.addEventListener('keydown', event => {
      if (event.key === 'ArrowLeft') show(index - 1);
      if (event.key === 'ArrowRight') show(index + 1);
    });
    return app => {
      prev.hidden = next.hidden = app.screenshots.length < 2;
      pictures = app.screenshots.map((src, i) => el('img', {
        class: 'px', src, alt: t('screenshot', { title: app.title, n: i + 1 }),
      }));
      $('[data-screens]').replaceChildren(...pictures.map((pic, i) =>
        el('button', { type: 'button', onclick: () => show(i) }, pic)));
    };
  }

  async function app() {
    const showScreenshots = screenshots();
    const state = $('[data-state]'), box = $('[data-app]'), supported = $('[data-supported]');
    const loading = state.textContent, originalTitle = document.title;
    let name;
    try { name = decodeURIComponent(location.pathname.split('/').pop()); }
    catch { state.textContent = t('app_missing'); return; }
    let number = 0;
    changed = async () => {
      const own = ++number;
      box.hidden = supported.hidden = true;
      $('[data-download]').removeAttribute('href');
      state.hidden = false;
      document.title = originalTitle;
      state.textContent = loading;
      let result;
      try {
        result = await catalog({ ...here(), name });
      } catch (error) {
        console.error(error);
        if (own === number) state.textContent = t('failed');
        return;
      }
      if (own !== number) return;
      const targets = result.targets ?? result.apps;
      const names = phones.filter((p) => targets.some((target) =>
        (!target.platforms.length || target.platforms.includes(p.platform)) &&
        (!target.screens.length || target.screens.includes(p.screen)))).map((p) => p.name).join(', ');
      const [shown] = result.apps;
      if (!shown) {
        state.textContent = t(names ? 'app_other_phone' : 'app_missing', { name, phone: phone.name });
        supported.hidden = !names;
        supported.textContent = t('fact_phones') + ': ' + names;
        return;
      }
      state.hidden = true;
      box.hidden = false;
      document.title = `${shown.title} - FW89`;
      $('[data-icon]').replaceChildren(icon(shown.icon, true));
      $('[data-title]').textContent = shown.title;
      $('[data-version]').textContent = t('app_version', { version: shown.version, size: size(shown.size) });
      const file = { ...shown, name: `${shown.name}-${shown.version}.pkg89` };
      const button = $('[data-download]');
      button.href = link(file);
      button.download = file.name;
      button.textContent = t('download_file', { name: file.name });
      $('[data-description]').textContent = shown.description;
      showScreenshots(shown);
      $('[data-store]').hidden = !phone.store;
      const facts = [['fact_phones', names], ['fact_package', shown.name]];
      if (shown.sdk_min) facts.push(['fact_sdk', t('sdk_min', { sdk: shown.sdk_min })]);
      if (shown.sdk_max) facts.push(['fact_sdk_max', shown.sdk_max]);
      $('[data-facts]').replaceChildren(...facts.map(([k, v]) => el('div', {}, el('dt', {}, t(k)), el('dd', {}, v))),
        el('div', {}, el('dt', {}, 'SHA-256'), el('dd', { class: 'digest' }, shown.sha256)));
    };
    await changed();
  }

  // ---- Install

  const values = (...pairs) => el('dl', { class: 'values' }, ...pairs.map(([k, v]) => el('div', {}, el('dt', {}, t(k)), el('dd', {}, v))));

  async function install() {
    changed = async () => {
      for (const node of $$('[data-name]')) node.textContent = phone.name;
      $('[data-flash]').textContent = `${hex(phone.flash << 20)} (${t('mb', { n: phone.flash })})`;
      $('[data-tried]').textContent = t(phone.tried ? 'install_tried' : 'install_untried', { phone: phone.name });
      $('[data-restore]').replaceChildren(...phone.restore.map(([at, length]) => el('li', {}, t('region', { address: hex(at), size: hex(length) }))));
      let release;
      let error = false;
      try {
        release = installable(await releases());
      } catch (problem) { console.error(problem); error = true; }
      const files = release ? written(release) : [];
      const facts = { sgold: phone.platform === 'sgold', sgold2: phone.platform !== 'sgold', 'group-b': phone.group === 'b',
        cx65: phone.name === 'CX65', sk65: phone.name === 'SK65', files: files.length > 1, 'one-file': files.length < 2 };
      for (const node of $$('[data-if]')) node.hidden = !facts[node.dataset.if];
      const nothing = $('[data-nothing]');
      nothing.hidden = Boolean(release);
      if (error) nothing.textContent = t('failed');
      $('[data-release]').textContent = release ? t(`release_${release.channel}`, { version: title(release), date: date(release) }) : '';
      const wanted = release ? [release.zip, ...(phone.group === 'b' ? release.packages : [])] : [];
      $('[data-files]').replaceChildren(...wanted.map((f) => el('li', {},
        el('a', { class: 'break', href: link(f), download: f.name }, f.name),
        el('div', { class: 'small' }, `${t(`file_${f.kind}`)}, ${size(f.size)}`))));
      $('[data-writes]').replaceChildren(...files.flatMap((f) => [el('p', { class: 'filename' }, f.name),
        el('p', { class: 'small' }, t(`file_${f.kind}`)),
        values(['address', hex(f.address)], ['size', hex(f.size)], ['offset', hex(0)])]));
    };
    await changed();
  }

  // ---- Logs

  function logs() {
    const form = $('[data-logs]'), hint = $('[data-hint]'), sent = $('[data-sent]'), button = $('button', form);
    const box = $('input[type=checkbox]', form);
    const refuse = (key, field) => { hint.textContent = t(key); if (field) field.focus(); };
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const [file] = form.logs.files;
      if (!form.description.value.trim()) return refuse('logs_describe', form.description);
      if (!file) return refuse('logs_choose', form.logs);
      if (file.size > 2 * 1024 * 1024) return refuse('logs_large', form.logs);
      if (!box.checked) return refuse('logs_agree', box);
      hint.textContent = t('logs_sending');
      button.disabled = true;
      try {
        const answer = await fetch('/v1/logs', { method: 'POST', body: new FormData(form) });
        if (!answer.ok) {
          const known = { 400: 'logs_bad', 413: 'logs_large', 429: 'logs_often', 507: 'logs_full' };
          return refuse(known[answer.status] || 'logs_failed');
        }
        $('[data-id]').textContent = (await answer.json()).id;
        hint.textContent = '';
        form.hidden = true;
        sent.hidden = false;
        sent.focus();
      } catch (error) {
        console.error(error);
        refuse('logs_failed');
      } finally { button.disabled = false; }
    });
    $('[data-again]').addEventListener('click', () => { form.reset(); form.hidden = false; sent.hidden = true; form.description.focus(); });
  }

  navigation();
  selects();
  ({ index: home, firmware, apps, app, install, logs })[page]?.();
})();
