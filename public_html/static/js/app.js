function jhT(key, fallback = '', params = null) {
    let text = (typeof jh_i18n === 'object' && jh_i18n !== null && typeof jh_i18n[key] === 'string' && jh_i18n[key] !== '')
        ? jh_i18n[key]
        : (fallback || key);
    if (params && typeof params === 'object') {
        for (const [k, v] of Object.entries(params)) {
            text = text.split(k).join(String(v ?? ''));
        }
    }
    return text;
}
function jhTE(key, fallback = '', params = null) {
    return jhT(key, fallback, params)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function highlightReportedContent() {
    document.querySelectorAll('.reported-content-highlight').forEach(element => {
        element.classList.remove('reported-content-highlight');
    });
    if (new URLSearchParams(location.search).get('reported') !== '1' ||
        !/^#(?:post|cmt_)[1-9]\d*$/.test(location.hash)) return;
    const target = document.getElementById(location.hash.slice(1));
    const content = target?.classList.contains('community-topic-post')
        ? target
        : target?.querySelector(':scope > .comment-wrapper');
    content?.classList.add('reported-content-highlight');
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', highlightReportedContent);
} else {
    highlightReportedContent();
}
window.addEventListener('hashchange', highlightReportedContent);

function navto(u){
    document.querySelector(u)?.scrollIntoView({ behavior: 'smooth' });
}
function spinload(i){
    const target = typeof i === 'string' ? document.querySelector(i) : i;
    if (target) {
        target.replaceChildren();
        target.insertAdjacentHTML('beforeend', '<span class="mx-auto"><span class="spinner-grow" role="status"><span class="visually-hidden">Requesting</span></span></span>');
    }
}
async function postJSON(url, data, { timeoutMs = 0 } = {}) {
    const ajaxToken = typeof jh_a !== 'undefined' && jh_a && jh_a !== '0' ? String(jh_a) : '';
    const headers = {
        'Accept': 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
    };
    if (ajaxToken) headers['X-AJAX-Token'] = ajaxToken;
    const options = {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers,
        body: new URLSearchParams(Object.entries(data).map(([key, value]) => [key, String(value ?? '')]))
    };
    if (timeoutMs > 0) options.signal = AbortSignal.timeout(timeoutMs);
    const response = await fetch(url, options);
    if (!response.ok) throw new Error(`Request failed (${response.status})`);
    return response.json();
}

async function postText(url, data) {
    const ajaxToken = typeof jh_a !== 'undefined' && jh_a && jh_a !== '0' ? String(jh_a) : '';
    const headers = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' };
    if (ajaxToken) headers['X-AJAX-Token'] = ajaxToken;
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers,
        body: new URLSearchParams(Object.entries(data).map(([key, value]) => [key, String(value ?? '')]))
    });
    if (!response.ok) throw new Error(`Request failed (${response.status})`);
    return response.text();
}

(function initModerationBadge() {
    const menu = document.getElementById('staffMenu');
    if (!menu?.dataset.moderationCountUrl) return;

    const badges = document.querySelectorAll('[data-moderation-badge]');
    let controller;
    let stopped = false;

    function showBadge(text, label) {
        badges.forEach(badge => {
            badge.textContent = text;
            badge.hidden = text === '';
            badge.classList.toggle('d-none', text === '');
            badge.setAttribute('aria-label', label);
            badge.title = label;
        });
    }

    async function refresh() {
        if (stopped || document.visibilityState === 'hidden') return;
        controller?.abort();
        const request = new AbortController();
        controller = request;
        try {
            const response = await fetch(menu.dataset.moderationCountUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' },
                signal: request.signal
            });
            if (request.signal.aborted) return;
            if (response.status === 401 || response.status === 403) {
                stopped = true;
                showBadge('', '');
                return;
            }
            if (!response.ok) throw new Error(`Request failed (${response.status})`);
            const data = await response.json();
            if (request.signal.aborted) return;
            if (!Number.isSafeInteger(data.count) || data.count < 0) throw new Error('Invalid report count');
            const count = data.count;
            const badgeText = count > 99 ? '99+' : (count ? String(count) : '');
            showBadge(badgeText, menu.dataset.moderationCountLabel.replace('%count%', String(count)));
        } catch (error) {
            if (request.signal.aborted) return;
            console.error('Unable to refresh pending report count', error);
            showBadge('!', menu.dataset.moderationErrorLabel);
        }
    }

    refresh();
    setInterval(refresh, 60000);
    document.addEventListener('visibilitychange', refresh);
    document.addEventListener('moderation-reports-changed', refresh);
})();

class Timeago {
    static defaultSettings = {
        refreshMillis: 60000,
        allowPast: true,
        allowFuture: true,
        localeTitle: false,
        cutoff: 0,
        autoDispose: true
    };
    static elementData = new WeakMap();
    static settings = structuredClone
        ? structuredClone(this.defaultSettings)
        : JSON.parse(JSON.stringify(this.defaultSettings));
    static englishStrings = {
        prefixAgo: null,
        prefixFromNow: null,
        suffixAgo: 'ago',
        suffixFromNow: 'from now',
        inPast: 'any moment now',
        seconds: 'less than a minute',
        minute: 'about a minute',
        minutes: '%d minutes',
        hour: 'about an hour',
        hours: 'about %d hours',
        day: 'a day',
        days: '%d days',
        month: 'about a month',
        months: '%d months',
        year: 'about a year',
        years: '%d years',
        wordSeparator: ' ',
        numbers: []
    };
    static defaultLocale = 'en';
    static locales = { en: this.englishStrings };

    static registerLocale(code, strings) {
        this.locales[code] = strings;
    }

    static getElementLocale(elem) {
        const langNode = elem.closest('[lang]');
        return langNode ? langNode.getAttribute('lang') : this.defaultLocale;
    }

    static format(timestamp, localeOverride) {
        let locale = localeOverride || this.defaultLocale;
        if (timestamp instanceof HTMLElement) {
            locale = this.getElementLocale(timestamp);
            return this.inWords(this.distance(this.datetime(timestamp)), locale);
        }
        if (timestamp instanceof Date) return this.inWords(this.distance(timestamp), locale);
        if (typeof timestamp === 'string') return this.inWords(this.distance(this.parse(timestamp)), locale);
        if (typeof timestamp === 'number') return this.inWords(this.distance(new Date(timestamp)), locale);
        return '';
    }

    static parse(iso8601) {
        let s = String(iso8601 || '').trim();
        const direct = new Date(s);
        if (!isNaN(direct.getTime())) return direct;
        s = s.replace(/\.\d+/, '');
        s = s.replace(/-/g, '/');
        s = s.replace(/T/, ' ').replace(/Z/, ' UTC');
        s = s.replace(/([\+\-]\d\d)\:?(\d\d)/, ' $1$2');
        s = s.replace(/([\+\-]\d\d)$/, ' $100');
        return new Date(s);
    }

  static datetime(elem) {
    const iso8601 = this.isTime(elem) ? elem.getAttribute('datetime') : elem.getAttribute('title');
    return this.parse(iso8601);
  }

  static isTime(elem) {
    return elem.tagName.toLowerCase() === 'time';
  }

  static distance(date) {
    return Date.now() - date.getTime();
  }

  static inWords(distanceMillis, localeCode) {
    const settings = this.settings;
    if (!settings.allowPast && !settings.allowFuture) {
      throw new Error('timeago allowPast and allowFuture settings can not both be set to false.');
    }

    // Fall back to default locale if requested one isn't registered
    const $l = this.locales[localeCode] || this.locales[this.defaultLocale];
    
    let prefix = $l.prefixAgo;
    let suffix = $l.suffixAgo;

    if (settings.allowFuture && distanceMillis < 0) {
      prefix = $l.prefixFromNow;
      suffix = $l.suffixFromNow;
    }

    if (!settings.allowPast && distanceMillis >= 0) {
      return $l.inPast;
    }

    const seconds = Math.abs(distanceMillis) / 1000;
    const minutes = seconds / 60;
    const hours = minutes / 60;
    const days = hours / 24;
    const years = days / 365;

    const substitute = (stringOrFunction, number) => {
      const string = typeof stringOrFunction === 'function' 
        ? stringOrFunction(number, distanceMillis) 
        : stringOrFunction;
      const value = ($l.numbers && $l.numbers[number]) || number;
      return string.replace(/%d/i, value);
    };

    const words = (seconds < 45 && substitute($l.seconds, Math.round(seconds))) ||
      (seconds < 90 && substitute($l.minute, 1)) ||
      (minutes < 45 && substitute($l.minutes, Math.round(minutes))) ||
      (minutes < 90 && substitute($l.hour, 1)) ||
      (hours < 24 && substitute($l.hours, Math.round(hours))) ||
      (hours < 42 && substitute($l.day, 1)) ||
      (days < 30 && substitute($l.days, Math.round(days))) ||
      (days < 45 && substitute($l.month, 1)) ||
      (days < 365 && substitute($l.months, Math.round(days / 30))) ||
      (years < 1.5 && substitute($l.year, 1)) ||
      substitute($l.years, Math.round(years));

    const separator = $l.wordSeparator !== undefined ? $l.wordSeparator : ' ';
    return [prefix, words, suffix].filter(Boolean).join(separator).trim();
  }

  constructor(elements) {
    if (typeof elements === 'string') {
      this.elements = document.querySelectorAll(elements);
    } else if (elements instanceof NodeList || Array.isArray(elements)) {
      this.elements = elements;
    } else {
      this.elements = [elements];
    }
    this.init();
  }

  static sharedElements = new Set();
  static sharedTimerId = null;

  static ensureSharedTimer() {
    if (Timeago.sharedTimerId !== null || !(Timeago.settings.refreshMillis > 0)) return;
    Timeago.sharedTimerId = setInterval(() => {
      Timeago.sharedElements.forEach(elem => {
        if (!document.documentElement.contains(elem)) {
          Timeago.sharedElements.delete(elem);
          return;
        }
        const data = Timeago.elementData.get(elem);
        if (!data || isNaN(data.datetime)) return;
        if (Timeago.settings.cutoff === 0 || Math.abs(Timeago.distance(data.datetime)) < Timeago.settings.cutoff) {
          const locale = Timeago.getElementLocale(elem);
          elem.textContent = Timeago.inWords(Timeago.distance(data.datetime), locale);
        } else {
          const title = elem.getAttribute('title');
          if (title && title.length > 0) elem.textContent = title;
        }
      });
      if (Timeago.sharedElements.size === 0 && Timeago.sharedTimerId !== null) {
        clearInterval(Timeago.sharedTimerId);
        Timeago.sharedTimerId = null;
      }
    }, Timeago.settings.refreshMillis);
  }

  init() {
    this.elements.forEach(elem => {
      this.dispose(elem);
      this.prepareData(elem);
      this.refresh(elem);
      if (Timeago.settings.refreshMillis > 0) {
        Timeago.sharedElements.add(elem);
        Timeago.ensureSharedTimer();
      }
    });
  }

  prepareData(elem) {
    if (!Timeago.elementData.has(elem)) {
      const datetime = Timeago.datetime(elem);
      Timeago.elementData.set(elem, { datetime });
      
      const text = (elem.textContent || '').trim();
      
      if (Timeago.settings.localeTitle) {
        elem.setAttribute('title', datetime.toLocaleString());
      } else if (text.length > 0 && !(Timeago.isTime(elem) && elem.getAttribute('title'))) {
        elem.setAttribute('title', text);
      }
    }
  }

  refresh(elem) {
    if (Timeago.settings.autoDispose && !document.documentElement.contains(elem)) {
      this.dispose(elem);
      return;
    }

    const data = Timeago.elementData.get(elem);
    if (!data || isNaN(data.datetime)) return;

    if (Timeago.settings.cutoff === 0 || Math.abs(Timeago.distance(data.datetime)) < Timeago.settings.cutoff) {
      const locale = Timeago.getElementLocale(elem);
      elem.textContent = Timeago.inWords(Timeago.distance(data.datetime), locale);
    } else {
      const title = elem.getAttribute('title');
      if (title && title.length > 0) {
        elem.textContent = title;
      }
    }
  }

  update(elem, timestamp) {
    const date = timestamp instanceof Date ? timestamp : Timeago.parse(timestamp);
    const data = Timeago.elementData.get(elem) || {};
    
    Timeago.elementData.set(elem, { ...data, datetime: date });
    
    if (Timeago.settings.localeTitle) {
      elem.setAttribute('title', date.toLocaleString());
    }
    this.refresh(elem);
  }

  updateFromDOM(elem) {
    const iso8601 = Timeago.isTime(elem) ? elem.getAttribute('datetime') : elem.getAttribute('title');
    const date = Timeago.parse(iso8601);
    const data = Timeago.elementData.get(elem) || {};
    
    Timeago.elementData.set(elem, { ...data, datetime: date });
    this.refresh(elem);
  }

  dispose(elem) {
    Timeago.sharedElements.delete(elem);
  }
}
window.Timeago = Timeago;

function pinfo(status = 0, header = '', content = '', hideLoginButton = '0') {
    // Remove any existing instance from DOM to avoid duplicate ID collisions
    document.getElementById('lrmd')?.remove();

    let title = '';
    let body = '';
    let shouldHideLogin = hideLoginButton === '1' || hideLoginButton === 1 || hideLoginButton === true;

    // Determine content based on status code
    switch (status) {
        case 0:
            title = jhTE('action.required', 'Action Required');
            body = jhTE('login.required', 'Please login or register to continue.');
            break;
        case 1:
            title = header || jhTE('notification', 'Notification');
            body = content;
            break;
        case 2:
            title = '<i class="bi bi-exclamation-triangle-fill fg-danger"></i> ' + jhTE('error', 'Error');
            body = `<p class="mb-1">${jhTE('request.failed', 'Request Failed')}</p><p class="mb-0 fg-2">${jhTE('try.again', 'Please try again later.')}</p>`;
            shouldHideLogin = true;
            break;
        default:
            title = jhTE('action.required', 'Action Required');
            body = jhTE('login.required', 'Please login or register to continue.');
    }
    let footerHtml = '';
    if (!shouldHideLogin) {
        const returnPath = encodeURIComponent(window.location.pathname);
        footerHtml = `
            <div class="dialog-footer">
                <a href="/login/?r=${returnPath}" class="btn-solid theme-primary" title="${jhTE('login', 'Login')}">
                    <i class="bi bi-box-arrow-in-right"></i> ${jhTE('login', 'Login')}
                </a>
            </div>`;
    } else {
        footerHtml = `
            <div class="dialog-footer">
                <button type="button" class="btn-outline theme-secondary" data-bs-dismiss="dialog">${jhTE('close', 'Close')}</button>
            </div>`;
    }

    const dialogHtml = `
        <dialog class="dialog" id="lrmd" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="lrmd-title">
            <div class="dialog-header">
                <h5 class="dialog-title" id="lrmd-title">${title}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
            </div>
            <div class="dialog-body fw-semibold">${body}</div>
            ${footerHtml}
        </dialog>`;

    document.body.insertAdjacentHTML('beforeend', dialogHtml);

    const dialog = document.getElementById('lrmd');
    dialog.addEventListener('hidden.bs.dialog', function () { dialog.remove(); }, { once: true });

    bootstrap.Dialog.getOrCreateInstance(dialog).show();
}

function dtoiso(d){
    var dt = new Date(d);
    var r = dt.toISOString();
    return r;
}
function isotod(i){
    const d = new Date(i);
    let t = d.toDateString();
    return t;
}
function uofstatus(status){
    const online = status === 'Online';
    const label = online ? 'online' : 'offline';
    const color = online ? 'fg-success' : 'fg-2';
    return `<small title="${label}"><i class="bi bi-circle-fill ${color}" aria-hidden="true"></i></small>&nbsp;`;
}
const jhAttrEsc = s => (s == null ? '' : String(s))
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
function cmtedbtn(edit, remove, commentId, staffDelete = '0'){
    let controls = '';
    const safeId = jhAttrEsc(commentId);
    const isStaffDel = (staffDelete === '1' || staffDelete === 1) ? '1' : '0';
    if (edit === '1' || edit === 1) {
        controls += `<a id="ecmtb_${safeId}" class="edbtn fpbtn" title="Edit Comment" data-action="ecmt" data-comment-id="${safeId}"><i class="bi bi-pencil-square"></i></a>&nbsp;`;
    }
    if (remove === '1' || remove === 1) {
        controls += `<a class="delbtn fpbtn" title="Delete Comment" data-action="dcmt" data-comment-id="${safeId}" data-staff-delete="${isStaffDel}"><i class="bi bi-trash"></i></a>&nbsp;`;
    }
    return controls;
}
function toggleCollapse(id){
        const element = document.getElementById(id);
        if (element) bootstrap.Collapse.getOrCreateInstance(element, { toggle: false }).toggle();
}
function btnspoil(id){
    toggleCollapse('spoi' + id);
    const icon = document.getElementById('spoic' + id);
    icon?.classList.toggle('bi-caret-down-fill');
    icon?.classList.toggle('bi-caret-up-fill');
}
function treefld(id){
    toggleCollapse('treefld' + id);
    const icon = document.getElementById('fldi' + id);
    icon?.classList.toggle('bi-folder');
    icon?.classList.toggle('bi-folder2-open');
}
function exprpy(id){
    toggleCollapse('vrpy_' + id);
    const icon = document.getElementById('vrpyi_' + id);
    icon?.classList.toggle('bi-caret-down-fill');
    icon?.classList.toggle('bi-caret-up-fill');
}
function tvotecl(v){
    var vc = Math.sign(v);
    if(vc=='-1'){
        var vcc = "fg-danger";
    }else if(vc=='1'){
        var vcc = "fvt";
    }else{
        var vcc = "fg-body";
    }
    return vcc;  
}
async function mpupdate(i) {
    if (!(await authuser())) {
        pinfo(0);
        return;
    }

    const button = document.getElementById('updbtn');
    if (button) {
        button.innerHTML = '<i class="bi bi-arrow-repeat"></i> Refreshing';
        button.classList.add('disabled');
        button.setAttribute('aria-disabled', 'true');
    }

    try {
        const response = await postJSON('refreshpeers/', { iden: i });
        const status = document.getElementById('rstatus');
        if (status) status.textContent = response.status;
        if (response.code == '1') {
            const seeders = document.getElementById('seedr');
            const leechers = document.getElementById('leechr');
            if (seeders) seeders.textContent = response.sd;
            if (leechers) leechers.textContent = response.lh;
            const timeMarkup = `<time class="timeago" datetime="${dtoiso(response.time)}">${isotod(response.time)}</time>`;
            const updated = document.getElementById('upd_t');
            const messageTime = document.getElementById('msgtm');
            if (updated) updated.innerHTML = timeMarkup;
            if (messageTime) messageTime.innerHTML = timeMarkup;
            const toast = document.getElementById('peermsg');
            if (toast) bootstrap.Toast.getOrCreateInstance(toast, { autohide: false }).show();
        }
    } catch (error) {
        pinfo(2);
    } finally {
        new Timeago('time.timeago');
        if (button) {
            button.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Refresh';
            button.classList.add('disabled');
            button.setAttribute('aria-disabled', 'true');
        }
    }
}
function detspoi(){
    for (let i = 0; i< 1200; i++){
        dospoi();
     }   
}
function resetform(i) {
    document.getElementById(i).reset();
}
function dospoi() {
    let hide = document.querySelector("span.hide");
    let dot = document.createElement("div");
        dot.className = "dot";
        dot.style.top = hide.offsetHeight * Math.random() + "px";
        dot.style.left = hide.offsetWidth * Math.random() + "px";
        let size = Math.random() * 0.5;
        dot.style.height = size + "mm";
        dot.style.width = size + "mm";
        hide.appendChild(dot);
 }
function focusbb(txtarea, code, cursorOffset = null) {
    const start = txtarea.selectionStart;
    const end = txtarea.selectionEnd;
    
    const fintext = 
        txtarea.value.substring(0, start) +
        code +
        txtarea.value.substring(end);
    
    txtarea.value = fintext;
    
    // If a specific cursor offset is provided, place the cursor there.
    // Otherwise, default to selecting the whole inserted block (your original behavior).
    if (cursorOffset !== null) {
        txtarea.setSelectionRange(start + cursorOffset, start + cursorOffset);
    } else {
        txtarea.setSelectionRange(start, start + code.length);
    }
    
    txtarea.focus();
    
    if (typeof lockToolbar === 'function') {
        lockToolbar();
    }
}

function isInsideBbCodeList(text, caret) {
    let depth = 0;
    const tag = /\[(\/?)list(?:=[^\]\r\n]+)?\]/gi;
    const beforeCaret = text.substring(0, caret);
    let match;

    while ((match = tag.exec(beforeCaret)) !== null) {
        depth = match[1] ? Math.max(0, depth - 1) : depth + 1;
    }

    return depth > 0;
}

document.addEventListener('keydown', event => {
    const textarea = event.target.closest?.('.bb-editor textarea');
    if (
        !textarea ||
        event.key !== 'Enter' ||
        event.shiftKey ||
        event.ctrlKey ||
        event.altKey ||
        event.metaKey ||
        event.isComposing ||
        !isInsideBbCodeList(textarea.value, textarea.selectionStart)
    ) {
        return;
    }

    event.preventDefault();
    const marker = '\n[*]';
    if (!document.execCommand?.('insertText', false, marker)) {
        const caret = textarea.selectionStart;
        textarea.setRangeText(marker, caret, textarea.selectionEnd, 'end');
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    }
});

window.jhConfirm = function (message, opts = {}) {
    if (!window.bootstrap?.Dialog) {
        return Promise.resolve(window.confirm(message));
    }
    return new Promise((resolve) => {
        document.getElementById('jhConfirmDialog')?.remove();
        const title = opts.title || jhT('confirm', 'Confirm');
        const okLabel = opts.okLabel || jhT('confirm', 'Confirm');
        const cancelLabel = opts.cancelLabel || jhT('cancel', 'Cancel');
        const okTheme = opts.danger ? 'theme-danger' : 'theme-primary';
        const dialog = document.createElement('dialog');
        dialog.id = 'jhConfirmDialog';
        dialog.className = 'dialog';
        dialog.setAttribute('aria-labelledby', 'jhConfirmDialogTitle');
        dialog.innerHTML = `<div class="dialog-header">
            <h5 class="dialog-title" id="jhConfirmDialogTitle">${jhAttrEsc(title)}</h5>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
        </div>
        <div class="dialog-body"><p class="mb-0">${jhAttrEsc(message)}</p></div>
        <div class="dialog-footer">
            <button type="button" class="btn-outline theme-secondary" data-bs-dismiss="dialog">${jhAttrEsc(cancelLabel)}</button>
            <button type="button" class="btn-solid ${okTheme}" data-jh-confirm-ok>${jhAttrEsc(okLabel)}</button>
        </div>`;
        document.body.appendChild(dialog);
        let settled = false;
        const inst = bootstrap.Dialog.getOrCreateInstance(dialog);
        dialog.addEventListener('hidden.bs.dialog', () => {
            inst.dispose();
            dialog.remove();
            if (!settled) { settled = true; resolve(false); }
        }, { once: true });
        dialog.querySelector('[data-jh-confirm-ok]')?.addEventListener('click', () => {
            if (!settled) { settled = true; resolve(true); }
            inst.hide();
        }, { once: true });
        inst.show();
    });
};

window.jhPrompt = function (message, opts = {}) {
    if (!window.bootstrap?.Dialog) {
        return Promise.resolve(window.prompt(message, opts.defaultValue || ''));
    }
    return new Promise((resolve) => {
        document.getElementById('jhPromptDialog')?.remove();
        const title = opts.title || jhT('input.required', 'Input');
        const okLabel = opts.okLabel || jhT('ok', 'OK');
        const cancelLabel = opts.cancelLabel || jhT('cancel', 'Cancel');
        const dialog = document.createElement('dialog');
        dialog.id = 'jhPromptDialog';
        dialog.className = 'dialog';
        dialog.setAttribute('aria-labelledby', 'jhPromptDialogTitle');
        dialog.innerHTML = `<form class="d-flex flex-column">
            <div class="dialog-header">
                <h5 class="dialog-title" id="jhPromptDialogTitle">${jhAttrEsc(title)}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
            </div>
            <div class="dialog-body">
                <label for="jhPromptInput" class="form-label">${jhAttrEsc(message)}</label>
                <input id="jhPromptInput" type="text" class="form-control" autocomplete="off" placeholder="${jhAttrEsc(opts.placeholder || '')}">
            </div>
            <div class="dialog-footer">
                <button type="button" class="btn-outline theme-secondary" data-bs-dismiss="dialog">${jhAttrEsc(cancelLabel)}</button>
                <button type="submit" class="btn-solid theme-primary">${jhAttrEsc(okLabel)}</button>
            </div>
        </form>`;
        document.body.appendChild(dialog);
        const input = dialog.querySelector('#jhPromptInput');
        if (input && opts.defaultValue) input.value = String(opts.defaultValue);
        let settled = false;
        const inst = bootstrap.Dialog.getOrCreateInstance(dialog);
        dialog.addEventListener('hidden.bs.dialog', () => {
            inst.dispose();
            dialog.remove();
            if (!settled) { settled = true; resolve(null); }
        }, { once: true });
        dialog.querySelector('form')?.addEventListener('submit', (ev) => {
            ev.preventDefault();
            if (!settled) { settled = true; resolve(input ? input.value : ''); }
            inst.hide();
        }, { once: true });
        inst.show();
        setTimeout(() => { input?.focus(); input?.select(); }, 20);
    });
};

async function BBTag(tag, type, textId, formId, stag) {
    const textarea = document.getElementById(textId);
    if (!textarea) return;

    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const selectedText = textarea.value.substring(start, end);
    
    let code = '';
    let cursorOffset = null; 
    const baseTag = tag.replace(/\[|\]/g, ''); 

    switch (tag) {
        case '[color]':
        case '[size]':
            code = `[${baseTag}=${stag}]${selectedText}[/${baseTag}]`;
            cursorOffset = selectedText ? null : `[${baseTag}=${stag}]`.length;
            break;

        case '[img]':
            code = `[image=${selectedText}]`;
            cursorOffset = selectedText ? null : 7;
            break;

        case '[*]':
            code = `[list]\n[*]${selectedText}\n[/list]`;
            cursorOffset = selectedText ? null : 10;
            break;

        case '[user]': {
            const usern = await window.jhPrompt('Enter username:', { title: 'Mention user', placeholder: 'Username' });
            if (!usern) return;
            const clean = usern.trim().replace(/^(['"])(.*)\1$/, '$2').trim().replace(/^@/, '').trim();
            if (!clean) return;
            code = `[user=${clean}]`;
            textarea.setSelectionRange(start, end);
            break;
        }

        case '[youtube]': {
            const ytid = await window.jhPrompt('Enter YouTube video ID:', { title: 'Embed YouTube', defaultValue: selectedText });
            if (ytid === null) return;
            code = `[youtube]${ytid || selectedText}[/youtube]`;
            textarea.setSelectionRange(start, end);
            break;
        }

        default: 
            code = `[${baseTag}]${selectedText}[/${baseTag}]`;
            // If no text was selected, place cursor inside the tags: [b]|[/b]
            cursorOffset = selectedText ? null : `[${baseTag}]`.length;
            break;
    }

    if (!code) return;
    focusbb(textarea, code, cursorOffset);
}


function newchallenge(){
    const image = document.getElementById('imgverifi');
    image?.classList.remove('verifyimage');
    if (image) image.src = 'register/verify/new/' + Math.random();
    return false;
}

//verify user
async function authuser(){
    if (!jh_a || jh_a === '0') return false;
    try {
        const response = await postJSON(jh_host + '/ping/', { t: jh_a }, { timeoutMs: 30000 });
        return response?.status == 1;
    } catch (error) {
        return false;
    }
}
//username check
async function checkUsername() {
    const usernameInput = document.getElementById('username');
    const result = document.getElementById('name_check');
    if (!usernameInput || !result) return;
    const n = usernameInput.value;
    const loading = `
        <span id="onunchk">
            <span class="spinner-grow spinner-grow-sm" role="status">
                <span class="visually-hidden">Loading...</span>
            </span>
        </span>
    `;
    if (n.length < 3 && n.length > 0) {
        result.innerHTML = `<span class="badge theme-danger">${jhTE('username.unavailable', 'username invalid/unavailable')}</span>`;
        return;
    }
    if (n.length === 0) {
        result.replaceChildren();
        return;
    }
    result.innerHTML = loading;
    try {
        const data = await postJSON(jh_host + '/register/check/', { un: n });
        result.innerHTML = data.response == 1
            ? `<span class="badge theme-success">${jhTE('username.available', 'username available')}</span>`
            : `<span class="badge theme-danger">${jhTE('username.unavailable', 'username invalid/unavailable')}</span>`;
    } catch (error) {
        result.innerHTML = `<span class="badge theme-danger">${jhTE('username.check.error', 'error checking username')}</span>`;
    }
}

/*
 * BBCode editor (client side).
 * Data, toolbar layout and CSS all come from PHP (Textbox::jsData), so the PHP and JS editors cannot drift apart.
 * Public globals (also used by inline handlers and other scripts): textbbcode, SmileIT, loadBBData.
 * BBTag() and pcmt() are defined elsewhere.
 */
(() => {
    'use strict';

    /* ---- Data: loaded once from PHP (Textbox::jsData) the first time an editor is needed ---- */
    let bbDataPromise = null;

    function loadBBData() {
        return bbDataPromise ??= fetch(jh_host + '/editor/', { credentials: 'same-origin' })
            .then(r => { if (!r.ok) throw new Error('editor data ' + r.status); return r.json(); })
            .then(d => (window.BB = d))
            .catch(e => { bbDataPromise = null; throw e; });   // allow retry after a failure
    }

    /* ---- Escaping ---- */

    // null/undefined become '' (String(null) would print "null" inside the textarea)
    const bbEsc = s => (s == null ? '' : String(s))
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

    /**
     * Inline handler call, e.g. BBTag("[b]","bold","cbody_1","comment_e1").
     * JSON.stringify makes each argument a real JS string literal; bbEsc then makes the whole call safe inside
     * an HTML attribute. HTML-escaping alone is not enough: the browser decodes the attribute before running it,
     * so an emote code such as :'( would break out of a '...' string.
     */
    const bbCall = (fn, ...args) => bbEsc(`${fn}(${args.map(a => JSON.stringify(String(a))).join(',')})`);

    // Escaped label lookup with a fallback
    const bbL = (key, fallback) => bbEsc(window.BB?.labels?.[key] ?? fallback);

    /* ---- Styles: injected once, taken from PHP (Textbox::css) ---- */
    function ensureBBStyles() {
        if (document.getElementById('bb-editor-styles') || !window.BB?.css) return;
        const style = document.createElement('style');
        style.id = 'bb-editor-styles';
        style.textContent = window.BB.css;
        document.head.appendChild(style);
    }

    /* ---- Toolbar pieces ---- */
    function bbBtn({ icon, key, tag, type }, n, f) {
        const title = bbL(key, key);
        return `<button type="button" class="btn-solid btn-sm bb-btn" title="${title}" aria-label="${title}"
            data-action="bb-tag" data-bb-tag="${bbEsc(tag)}" data-bb-type="${bbEsc(type)}" data-bb-target="${bbEsc(n)}" data-bb-form="${bbEsc(f)}"><i class="bi ${bbEsc(icon)}" aria-hidden="true"></i></button>`;
    }

    const bbSep = () => '<span class="bb-sep" aria-hidden="true"></span>';

    function bbDropdown(id, icon, title, menuClass, items, menuAttrs = '') {
        const triggerId = bbEsc(id);
        const menuId = bbEsc(id + '_menu');
        return `
    <span class="position-relative">
        <button type="button" class="btn-solid btn-sm bb-btn bb-menu-trigger" id="${triggerId}" data-bs-toggle="menu" data-bs-placement="bottom-start"
                aria-controls="${menuId}" title="${title}" aria-label="${title}" aria-expanded="false">
            <i class="bi ${icon}" aria-hidden="true"></i>
        </button>
        <div class="menu bb-menu ${menuClass}" id="${menuId}" aria-labelledby="${triggerId}"${menuAttrs}>
            ${items}
        </div>
    </span>`;
    }

    function sizeDropdown(n, f) {
        const sample = bbL('bb.sample', 'Text');
        const items = Object.entries(window.BB.sizes ?? {}).map(([i, size]) => `
            <button type="button" class="menu-item" data-action="bb-tag" data-bb-tag="[size]" data-bb-type="size" data-bb-target="${bbEsc(n)}" data-bb-form="${bbEsc(f)}" data-bb-arg="${bbEsc(i)}">
                <span style="font-size: ${bbEsc(size)}; line-height: 1.2;">${sample}</span>
            </button>`).join('');

        return bbDropdown('sizebb_' + n, 'bi-sort-down-alt', bbL('bb.text.size', 'Text Size'), '', items,
            ' style="max-height: 220px; overflow-y: auto;"');
    }

    function colorDropdown(n, f) {
        const colors = window.BB.colors ?? [];

        // Rows of 3, same as array_chunk(COLORS, 3) in PHP
        let items = '';
        for (let i = 0; i < colors.length; i += 3) {
            items += `<div class="bb-colors">${colors.slice(i, i + 3).map(c => `
                <button type="button" class="menu-item bb-swatch" style="background-color: ${bbEsc(c)};" title="${bbEsc(c)}" aria-label="${bbEsc(c)}"
                        data-action="bb-tag" data-bb-tag="[color]" data-bb-type="color" data-bb-target="${bbEsc(n)}" data-bb-form="${bbEsc(f)}" data-bb-arg="${bbEsc(c)}"></button>`).join('')}
            </div>`;
        }

        return bbDropdown('colorbb_' + n, 'bi-palette-fill', bbL('bb.text.color', 'Text Color'), 'bb-color-menu p-2', items);
    }

    function smileyDropdown(n, f) {
        const animated = window.BB.emotes?.animated ?? {};
        const items = Object.entries(animated).map(([code, file]) => `
            <button type="button" class="menu-item bb-emote-item" title="${bbEsc(code)}" aria-label="${bbEsc(code)}"
                    data-action="smile-it" data-smile-code="${bbEsc(code)}" data-smile-form="${bbEsc(f)}" data-smile-target="${bbEsc(n)}"><span class="ea ea-${bbEsc(file)}"></span></button>`).join('');

        return bbDropdown('emobb_' + n, 'bi-emoji-smile-fill', bbL('bb.emotes', 'Emotes'), 'bb-emotes p-2',
            `<div class="smiley-grid">${items}</div>`);
    }

    /**
     * Builds the comment/reply form with the editor and returns it as an HTML string.
     * If the editor data can't be loaded, a plain textarea is returned so people can still post.
     *
     * @param {string|number} i         parent comment id ('0' = new top-level comment edit form)
     * @param {string|number} l         id used to build the textarea / form ids
     * @param {string|null}   cn        initial content
     * @param {number}        bt        textarea rows
     * @param {number}        maxLength textarea maxlength (0 = none)
     * @returns {Promise<string>}
     */
    async function textbbcode(i, l, cn = '', bt = 5, maxLength = 65535) {
        let ready = true;
        try {
            await loadBBData();
            ensureBBStyles();
        } catch (e) {
            ready = false;
            console.error(e);
        }

        const n = 'cbody_' + l;
        const f = (i == '0') ? 'comment_e' + l : 'comment_r' + l;
        const pci = (i == '0') ? '' : `<input type="hidden" name="pci" value="${bbEsc(i)}">`;

        const sbtn = (i == '0') ? '' : `
            <div class="pt-2 text-end">
                <button type="button" data-action="pcmt" data-form-id="${bbEsc(f)}" data-comment-id="${bbEsc(l)}" class="btn-solid theme-primary btn-sm rounded-pill px-3 fw-medium">
                    <i class="bi bi-reply-fill" aria-hidden="true"></i> ${bbL('bb.reply', 'Reply')}
                </button>
            </div>`;

        // The newline right after <textarea> is swallowed by the HTML parser, so add one or content that
        // starts with a newline loses it on every edit.
        const max = maxLength > 0 ? ` maxlength="${maxLength}"` : '';
        const textarea = `<textarea class="form-control" id="${bbEsc(n)}" name="${bbEsc(n)}" rows="${Number(bt) || 5}"${max} dir="auto" required>\n${bbEsc(cn)}</textarea>`;

        let editor = textarea;
        if (ready) {
            const groups = (window.BB.groups ?? [])
                .map(g => g.map(b => bbBtn(b, n, f)).join('') + bbSep())
                .join('');

            editor = `
            <div class="bb-editor">
                <div class="bb-toolbar" role="toolbar" aria-label="${bbL('bb.text.formatting', 'Text formatting')}">
                    ${groups}
                    ${sizeDropdown(n, f)}
                    ${colorDropdown(n, f)}
                    ${smileyDropdown(n, f)}
                </div>
                ${textarea}
            </div>`;
        }

        return `
        <div class="w-100 text-start">
            <form id="${bbEsc(f)}" method="post" class="m-0 p-0">
                ${pci}
                ${editor}
                ${sbtn}
            </form>
        </div>`;
    }

    /* ---- Helpers ---- */
    function lockToolbar(txtarea) {
        // Keep the height of THIS editor's toolbar stable when emojis are inserted.
        // min-height (not height) so a wrapping toolbar can still grow when the window is resized.
        const bar = txtarea?.closest('.bb-editor')?.querySelector('.bb-toolbar');
        if (bar && !bar.style.minHeight) {
            bar.style.minHeight = bar.offsetHeight + 'px';
        }
    }

    function SmileIT(smile, form, textId) {
        const txtarea = document.getElementById(textId);
        if (!txtarea) return;

        txtarea.focus();
        // execCommand keeps the browser's undo stack (Ctrl+Z works); setRangeText is the fallback.
        if (!document.execCommand?.('insertText', false, smile)) {
            txtarea.setRangeText(smile, txtarea.selectionStart, txtarea.selectionEnd, 'end');
            txtarea.dispatchEvent(new Event('input', { bubbles: true }));
        }
        lockToolbar(txtarea);
    }

    /* ---- Keyboard: arrow keys / Home / End move between toolbar buttons (ARIA toolbar pattern) ---- */
    document.addEventListener('keydown', e => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;

        const current = e.target.closest?.('.bb-toolbar .bb-btn');
        if (!current || current.matches('[data-bs-toggle="menu"]')) return;

        const bar   = current.closest('.bb-toolbar');
        const items = [...bar.querySelectorAll('.bb-btn')];
        const idx   = items.indexOf(current);
        const rtl   = getComputedStyle(bar).direction === 'rtl';

        let next = idx;
        if (e.key === 'Home')      next = 0;
        else if (e.key === 'End')  next = items.length - 1;
        else                       next = idx + ((e.key === 'ArrowRight') !== rtl ? 1 : -1);

        items[Math.max(0, Math.min(items.length - 1, next))].focus();
        e.preventDefault();
    });

    Object.assign(window, { textbbcode, SmileIT, loadBBData });
})();
function isJson(str) {
    try {
        const result = JSON.parse(str);
        return typeof result === 'object' && result !== null;
    } catch (e) {
        return false;
    }
}
function ckimdb(val) {
    var typeEl = document.getElementById('type');
    var t = val !== undefined ? val : (typeEl ? typeEl.value : '');

    var isImdbRequired = dbi.map(String).includes(String(t));

    var imdbBox = document.getElementById('imdbb');
    if (imdbBox) {
        imdbBox.style.display = isImdbRequired ? '' : 'none';
    }
}
function copyShareLink() {
    const textBox = document.getElementById('share');
    if (!textBox) return;

    // Select the text inside the input
    textBox.select();
    textBox.setSelectionRange(0, 99999); // For mobile devices

    // Use the modern Clipboard API with a fallback
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(textBox.value).then(() => {
            showCopyFeedback();
        }).catch(err => {
            console.error('Failed to copy text: ', err);
        });
    } else {
        // Fallback for older browsers
        try {
            document.execCommand('copy');
            showCopyFeedback();
        } catch (err) {
            console.error('Fallback copy failed: ', err);
        }
    }
}

function showCopyFeedback() {
    const btn = document.getElementById('copyShareBtn');
    if (btn) {
        const originalHTML = btn.innerHTML;
        const originalClassName = btn.className;
        btn.innerHTML = `<i class="bi bi-check2"></i> ${jhTE('copied', 'Copied!')}`;
        btn.classList.remove('btn-outline', 'theme-primary');
        btn.classList.add('btn-solid', 'theme-success');
        
        setTimeout(() => {
            btn.innerHTML = originalHTML;
            btn.className = originalClassName;
        }, 2000);
    }
}
function layoutDeletedCmt(d = null) {
    const canRestore = Boolean(d && d.can_restore);
    const id = d && d.id ? jhAttrEsc(d.id) : '';
    const metaParts = [];
    if (canRestore && d.remby) metaParts.push(`by ${jhAttrEsc(d.remby)}`);
    if (canRestore && d.rem_reason) metaParts.push(`Reason: ${jhAttrEsc(d.rem_reason)}`);
    const metaHtml = metaParts.length
        ? `<span class="ms-1 opacity-75">(${metaParts.join(' &middot; ')})</span>`
        : '';
    const restoreBtn = (canRestore && id)
        ? `<button type="button" class="btn-outline theme-primary btn-sm ms-auto" data-action="rcmt" data-comment-id="${id}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore</button>`
        : '';
    return `
    <div class="comment-wrapper mb-4" data-deleted-comment="1">
        <div class="bg-1 border rounded-4 px-3 py-2 fg-2 fst-italic small d-flex flex-wrap align-items-center gap-2">
            <i class="bi bi-trash" aria-hidden="true"></i>
            <span>${jhTE('comment.deleted.placeholder', 'This comment was deleted.')}${metaHtml}</span>
            ${restoreBtn}
        </div>
    </div>`;
}
function layoutcmt(d, o, rb) {
    if (d && d.deleted === true) return layoutDeletedCmt(d);
    const r  = d['ivote'];
    const v  = d['cvote'];
    const vc = tvotecl(v);

    const isReply = (o == 1);

    // Edit tracking info
    const eci = (d['eon'] == "0")
        ? ''
        : `<span id="ecid_${d['id']}" class="fg-2 small fst-italic">
            <i class="bi bi-pencil-square"></i> ${jhTE('edited.by', 'Edited by')} ${uofstatus(d['ebys'])}${d['ebyn']}, <time class="timeago" datetime="${d['eon']}">${isotod(d['eon'])}</time>
           </span>`;

    // Parent vs child reply id logic (unchanged)
    const rid  = isReply ? d['pid'] : d['id'];
    const ryid = isReply ? d['id'] : '0';

    // Replies are indented with a thin connector line and a smaller avatar
    const wrapClass  = isReply ? 'ms-3 md:ms-5 mt-3 ps-3 border-start border-2' : 'mb-4';
    const avatarSize = isReply ? 36 : 44;

    let ratelem = '';
    let repbtn  = '';

    if (r === "c") {
        // Voting not allowed: show the score only
        ratelem = `<div class="comment-rating">
            <div id="onrat_${d['id']}" class="d-none"><span class="spinner-grow spinner-grow-sm" role="status"></span></div>
            <button type="button" class="btn-outline theme-secondary btn-sm d-inline-flex align-items-center gap-1 rounded-pill px-3 py-1 small fw-semibold" title="View voters" aria-label="View voters" data-action="show-voters" data-comment-id="${jhAttrEsc(d['id'])}" data-vote-type="${jhAttrEsc(rb)}">
                <i class="bi bi-file-bar-graph-fill fg-2"></i>
                <span id="tv_${d['id']}" class="${vc}">${v}</span>
            </button>
        </div>`;
    } else {
        let ucls = 'dvt', dcls = 'dvt', su = 'l', sd = 'dl', t1 = '', t2 = '';

        if (r == 1) {
            ucls = 'svt'; dcls = 'dvt'; su = 'rl'; sd = 'cdl'; t1 = 'Remove ';
        } else if (r == "-1") {
            ucls = 'dvt'; dcls = 'svt'; su = 'cl'; sd = 'rdl'; t2 = 'Remove ';
        }

        ratelem = `<div class="comment-rating d-flex align-items-center gap-1">
            <div id="onrat_${d['id']}" class="d-none"><span class="spinner-grow spinner-grow-sm" role="status"></span></div>
            <div id="crat_${d['id']}" class="d-inline-flex align-items-center gap-1 bg-2 rounded-pill px-2 py-0">
                <a id="vlk_${d['id']}" class="apoi fg-body text-decoration-none" data-action="cmtrat" data-comment-id="${jhAttrEsc(d['id'])}" data-vote-action="${jhAttrEsc(su)}" title="${t1}Up Vote"><i id="vlki_${d['id']}" class="bi bi-arrow-up-short fs-lg ${ucls} vbtn"></i></a>
                <button type="button" class="btn-solid theme-secondary btn-sm rounded-pill px-2 py-0 small" title="View voters" aria-label="View voters" data-action="show-voters" data-comment-id="${jhAttrEsc(d['id'])}" data-vote-type="${jhAttrEsc(rb)}"><span id="tv_${d['id']}" class="${vc}">${v}</span></button>
                <a id="vdk_${d['id']}" class="apoi fg-body text-decoration-none" data-action="cmtrat" data-comment-id="${jhAttrEsc(d['id'])}" data-vote-action="${jhAttrEsc(sd)}" title="${t2}Down Vote"><i id="vdki_${d['id']}" class="bi bi-arrow-down-short fs-lg ${dcls} vbtn"></i></a>
            </div>
        </div>`;

        repbtn = `<a class="apoi fg-warning text-decoration-none ms-auto" title="${jhTE('report.comment', 'Report Comment')}" data-action="rep-item" data-item-id="${jhAttrEsc(d['id'])}" data-item-type="${jhAttrEsc(rb)}">
            <i class="bi bi-flag-fill"></i>
        </a>`;
    }

    return `
    <div class="comment-wrapper ${wrapClass}">
        <div class="d-flex gap-2 md:gap-3">

            <div class="flex-shrink-0">
                <img src="${d['userimage']}" class="rounded-circle shadow-sm"
                     style="width:${avatarSize}px; height:${avatarSize}px; object-fit:cover;" alt="avatar">
            </div>

            <div class="flex-grow-1" style="min-width:0;">

                <div class="bg-1 border rounded-4 px-3 py-2">
                    <div class="d-flex flex-wrap align-items-center gap-2 small mb-1">
                        <span class="fw-semibold fg-body">${uofstatus(d['status'])}${d['username']}</span>
                        <i class="bi bi-circle-fill opacity-25" style="font-size: 4px;"></i>
                        <span class="fg-2" title="posted on">
                            <i class="bi bi-clock"></i> <time class="timeago" datetime="${d['on']}">${isotod(d['on'])}</time>
                        </span>
                        <span id="hi${d['id']}" class="fg-2">
                            ${d['tag']}
                            ${cmtedbtn(d['control'][0], d['control'][1], d['control'][2], d['control'][3])}
                        </span>
                        ${repbtn}
                    </div>

                    <div id="cmtcn_${d['id']}" class="text-break" style="font-size: 0.95rem; line-height: 1.5;">
                        ${d['text']}
                    </div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2 mt-2 ps-1">
                    ${ratelem}
                    <div id="eci_${d['id']}" class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                        <a id="crpy_b${d['id']}" class="apoi btn-outline theme-secondary btn-sm text-decoration-none fw-medium rounded-pill px-3 py-1" data-action="post-reply" data-rid="${jhAttrEsc(rid)}" data-ryid="${jhAttrEsc(ryid)}">
                            <i class="bi bi-reply-fill"></i> ${jhTE('reply', 'Reply')}
                        </a>
                        <div class="edit-info ms-auto">
                            ${eci}
                        </div>
                    </div>
                </div>

                <div id="replybox_${d['id']}" class="col-12 lg:col-10 mt-2"></div>
            </div>
        </div>
    </div>`;
}
async function postReply(i, s, a) {
    const c = (s === '0') ? i : s;
    const replyBox = document.getElementById(`replybox_${c}`);
    const replyButton = document.getElementById(`crpy_b${c}`);
    if (!replyBox || !replyButton) return;

    if (a === '1') {
        replyBox.replaceChildren();
        replyButton.innerHTML = `<i class="bi bi-reply-fill"></i> ${jhTE('reply', 'Reply')}`;
        replyButton.dataset.action = 'post-reply';
        replyButton.dataset.rid = String(i);
        replyButton.dataset.ryid = String(s);
        delete replyButton.dataset.close;
        return;
    }

    // Stop repeat clicks while the editor data loads (first time only)
    if (replyButton.dataset.loading === 'true') return;
    replyButton.dataset.loading = 'true';

    try {
        const cn = await textbbcode(i, c, '', 5);
        replyBox.innerHTML = cn;
        replyButton.innerHTML = `<i class="bi bi-x"></i> ${jhTE('close', 'Close')}`;
        replyButton.dataset.action = 'post-reply';
        replyButton.dataset.rid = String(i);
        replyButton.dataset.ryid = String(s);
        replyButton.dataset.close = '1';
        document.querySelector(`#comment_r${c} textarea[name="cbody_${c}"]`)?.focus();
    } catch (e) {
        pinfo(2);
    } finally {
        replyButton.dataset.loading = 'false';
    }
}
function cratfxn(c,s){
    var b,n,bt,nt,v,m,o,p;
    if(s=='l'){
        b = 'vlk';
        n = 'vdk';
        bt = 'Remove Up Vote';
        nt = '';
        v = 'bi bi-arrow-up-short svt vbtn';
        m = '';
        o = 'rl';
        p = 'cdl';
    }else if(s=='dl'){
        b = 'vdk';
        n = 'vlk';
        bt = 'Remove Down Vote';
        nt = '';
        v = 'bi bi-arrow-down-short svt vbtn';
        m = '';
        o = 'rdl';
        p = 'cl';
    }else if(s=='cl'){
        b = 'vlk';
        n = 'vdk';
        bt = 'Remove Up Vote';
        nt = 'Down Vote';
        v = 'bi bi-arrow-up-short svt vbtn';
        m = 'bi bi-arrow-down-short dvt vbtn';
        o = 'rl';
        p = 'cdl';
    }else if(s=='cdl'){
        b = 'vdk';
        n = 'vlk';
        bt = 'Remove Down Vote';
        nt = 'Up Vote';
        v = 'bi bi-arrow-down-short svt vbtn';
        m = 'bi bi-arrow-up-short dvt vbtn';
        o = 'rdl';
        p = 'cl';        
    }else if(s=='rl' || s=='rdl'){
        b = 'vlk';
        n = 'vdk';
        bt = 'Up Vote';
        nt = 'Down Vote';
        v = 'bi bi-arrow-up-short dvt vbtn';
        m = 'bi bi-arrow-down-short dvt vbtn';
        o = 'l';
        p = 'dl';          
    }
    const activeButton = document.getElementById(`${b}_${c}`);
    const activeIcon = document.getElementById(`${b}i_${c}`);
    const otherButton = document.getElementById(`${n}_${c}`);
    const otherIcon = document.getElementById(`${n}i_${c}`);
    if (activeButton) {
        activeButton.dataset.action = 'cmtrat';
        activeButton.dataset.commentId = String(c);
        activeButton.dataset.voteAction = String(o);
        activeButton.title = bt;
    }
    if (activeIcon) activeIcon.className = v;
    if (otherButton) {
        otherButton.dataset.action = 'cmtrat';
        otherButton.dataset.commentId = String(c);
        otherButton.dataset.voteAction = String(p);
        if (nt !== '') otherButton.title = nt;
    }
    if (nt !== '' && otherIcon) otherIcon.className = m;

}
async function cmtrat(c,s){
    if (!(await authuser())) {
        pinfo(0);
        return;
    }

    const commentType = document.querySelector('#pncmt input[name="type"]')?.value;
    const endpoint = commentType === 'uwall' ? '/vote/wall/' : '/vote/comment/';
    const loading = document.getElementById(`onrat_${c}`);
    const rating = document.getElementById(`crat_${c}`);

    if (loading) loading.style.display = '';
    if (rating) rating.style.display = 'none';

    try {
        const data = await postJSON(jh_host + endpoint, { c, a: s });
        if (data.status == '1') {
            const count = document.getElementById(`tv_${c}`);
            if (count) {
                count.textContent = data.rt;
                count.className = tvotecl(data.rt);
            }
            cratfxn(c, s);
        } else if (data.message) {
            pinfo(1, '<i class="bi bi-info"></i> Error', data.message, 1);
        } else {
            pinfo(2);
        }
    } catch (error) {
        pinfo(2);
    } finally {
        if (loading) loading.style.display = 'none';
        if (rating) rating.removeAttribute('style');
    }
}
async function showCommentVoters(commentId, source = 'comment') {
    const isWall = source === 'userwall';
    const endpoint = isWall ? '/account/wall/' : '/comment/update/';

    try {
        const data = await postJSON(jh_host + endpoint, { t: 'v', ci: commentId });
        const voters = Array.isArray(data?.voters) ? data.voters : [];
        document.getElementById('commentVotersDialog')?.remove();

        const dialog = document.createElement('dialog');
        dialog.id = 'commentVotersDialog';
        dialog.className = 'dialog dialog-scrollable';
        dialog.setAttribute('aria-labelledby', 'commentVotersDialogLabel');

        const header = document.createElement('div');
        header.className = 'dialog-header';
        const title = document.createElement('h5');
        title.className = 'dialog-title';
        title.id = 'commentVotersDialogLabel';
        title.textContent = jhT('comment.votes', 'Comment votes');
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.setAttribute('data-bs-dismiss', 'dialog');
        close.setAttribute('aria-label', jhT('close', 'Close'));
        header.append(title, close);

        const body = document.createElement('div');
        body.className = 'dialog-body';
        if (voters.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'fg-2 mb-0';
            empty.textContent = jhT('no.votes', 'No votes yet.');
            body.append(empty);
        } else {
            const table = document.createElement('table');
            table.className = 'table table-sm align-middle mb-0';
            const head = document.createElement('thead');
            const headerRow = document.createElement('tr');
            [jhT('up.votes', 'Up votes'), jhT('down.votes', 'Down votes')].forEach(label => {
                const cell = document.createElement('th');
                cell.scope = 'col';
                cell.textContent = label;
                headerRow.append(cell);
            });
            head.append(headerRow);

            const upVoters = document.createElement('ul');
            const downVoters = document.createElement('ul');
            upVoters.className = downVoters.className = 'list-unstyled mb-0';
            voters.forEach(voter => {
                const username = String(voter.username ?? 'Unknown user');
                const link = document.createElement('a');
                link.href = '/user/' + encodeURIComponent(username) + '/';
                link.textContent = username;
                const item = document.createElement('li');
                item.className = 'text-break py-1';
                item.append(link);
                (Number(voter.vote) > 0 ? upVoters : downVoters).append(item);
            });

            const row = document.createElement('tr');
            [upVoters, downVoters].forEach(list => {
                const cell = document.createElement('td');
                cell.className = 'align-top';
                cell.append(list);
                row.append(cell);
            });
            const tableBody = document.createElement('tbody');
            tableBody.append(row);
            table.append(head, tableBody);
            body.append(table);
        }

        dialog.append(header, body);
        document.body.append(dialog);
        dialog.addEventListener('hidden.bs.dialog', () => dialog.remove(), { once: true });
        bootstrap.Dialog.getOrCreateInstance(dialog).show();
    } catch (error) {
        pinfo(2);
    }
}
async function ckcmt(p,i,n,t,s){
    const section = s === '1' ? 'Posts' : 'Comments';
    const noMore = document.getElementById('ncdata');
    const commentData = document.getElementById('cmtdata');
    const match = /^#cmt_([1-9]\d*)$/.exec(location.hash);
    if (match && ['t', 'b', 'n', 'l', 'f'].includes(t)) {
        const permalink = location.pathname + location.search + location.hash;
        try {
            let result;
            if (s === '1') {
                result = await postJSON(jh_host + '/account/wall/', { t, cti: i, target: match[1] });
            } else {
                const query = new URLSearchParams({ type: t, pcid: String(i), target: match[1] });
                const response = await fetch(`${jh_host}/comment/?${query}`, { credentials: 'same-origin' });
                if (!response.ok) throw new Error('Unable to locate comment');
                result = await response.json();
            }
            if (!Number.isSafeInteger(result.page) || result.page < 1) throw new Error(result.error || 'Comment not found');
            if (s === '1') await listwallpost(i, String(result.page), t);
            else await listComment(i, String(result.page), t);
            const target = document.getElementById(`cmt_${match[1]}`);
            if (!target) throw new Error('Comment is no longer available');

            const tab = document.querySelector('[data-bs-toggle="tab"][data-bs-target="#comment"]');
            if (tab && !tab.classList.contains('active')) {
                await new Promise(resolve => {
                    tab.addEventListener('shown.bs.tab', resolve, { once: true });
                    bootstrap.Tab.getOrCreateInstance(tab).show();
                });
                history.replaceState(null, '', permalink);
            }
            highlightReportedContent();
            const collapsed = target.closest('.collapse');
            if (collapsed && !collapsed.classList.contains('show')) {
                await new Promise(resolve => {
                    collapsed.addEventListener('shown.bs.collapse', resolve, { once: true });
                    bootstrap.Collapse.getOrCreateInstance(collapsed, { toggle: false }).show();
                });
            }
            target.scrollIntoView({ block: 'center' });
            const more = document.getElementById('mcbt');
            if (result.page > 1 && commentData) {
                const latest = document.createElement('button');
                latest.type = 'button';
                latest.className = 'btn-outline theme-secondary btn-sm m-3';
                latest.textContent = jhT('back.latest.comments', 'Back to latest comments');
                latest.addEventListener('click', async () => {
                    latest.remove();
                    history.replaceState(null, '', location.pathname + location.search);
                    commentData.replaceChildren();
                    if (s === '1') await listwallpost(i, '1', t);
                    else await listComment(i, '1', t);
                    if (more) {
                        more.style.display = '';
                        more.dataset.action = 'morecmt';
                        more.dataset.pid = String(i);
                        more.dataset.tpg = String(Number(p));
                        more.dataset.page = '2';
                        more.dataset.pgt = String(t);
                    }
                    if (noMore) noMore.style.display = Number(p) > 1 ? '' : 'none';
                });
                commentData.before(latest);
            }
            if (noMore) noMore.style.display = result.page > 1 || Number(p) > 1 ? '' : 'none';
            if (more) {
                more.style.display = result.page < Number(p) ? '' : 'none';
                more.dataset.action = 'morecmt';
                more.dataset.pid = String(i);
                more.dataset.tpg = String(Number(p));
                more.dataset.page = String(result.page + 1);
                more.dataset.pgt = String(t);
            }
            return;
        } catch (error) {
            console.error('Unable to open reported comment:', error);
            pinfo(1, jhTE('comment.unavailable', 'Comment unavailable'), jhTE('comment.not.found.page', 'The reported comment could not be found on this page.'), 1);
            commentData?.replaceChildren();
        }
    }
    if (p == '0' || p == null) {
        if (noMore) noMore.style.display = 'none';
        if (commentData) commentData.innerHTML = `<p>No ${section} Found</p>`;
        return;
    }
    if (s === '1') listwallpost(i, n, t);
    else listComment(i, n, t);
    if (p == n && noMore) noMore.style.display = 'none';
}
//comment edit 
async function ecmt(i,s){
    if (!(await authuser())) {
        pinfo(0);
        return;
    }

    const commentType = document.querySelector('#pncmt input[name="type"]')?.value;
    const endpoint = commentType === 'uwall' ? '/account/wall/' : '/comment/update/';
    const editButton = document.getElementById('ecmtb_' + i);

    if (String(s) === '1') {
        const commentBody = document.getElementById('cbody_' + i)?.value ?? '';
        const editBody = document.getElementById('ecmb' + i);
        const editFooter = document.getElementById('ecmf_' + i);
        if (editBody) editBody.innerHTML = '<div class="d-flex justify-content-center p-3"><span class="spinner-grow" role="status"></span></div>';
        editFooter?.remove();

        try {
            const responseText = await postText(jh_host + endpoint, { ci: i, t: 'e', c: commentBody });
            if (!isJson(responseText)) throw new Error('Invalid comment edit response');
            const data = JSON.parse(responseText);
            const editInfo = `<span class="opacity-60"><i class="bi bi-pencil-square"></i> Edited by</span> ${uofstatus(data.ebys)}<a href="${data.ebyp}">${data.ebyn}</a>, <time class="timeago" datetime="${data.eon}">${isotod(data.eon)}</time>`;
            const editInfoElement = document.getElementById('ecid_' + data.id);
            if (editInfoElement) {
                editInfoElement.innerHTML = editInfo;
            } else {
                const container = document.getElementById('eci_' + data.id);
                if (container) {
                    const newEditInfo = document.createElement('span');
                    newEditInfo.id = 'ecid_' + data.id;
                    newEditInfo.style.fontSize = '0.625rem';
                    newEditInfo.innerHTML = editInfo;
                    container.prepend(newEditInfo);
                }
            }
            const commentContent = document.getElementById('cmtcn_' + data.id);
            if (commentContent) commentContent.innerHTML = data.content;
        } catch (error) {
            pinfo(2);
        } finally {
            new Timeago('time.timeago');
            const editDialog = document.getElementById('ecm_' + i);
            if (editDialog) bootstrap.Dialog.getOrCreateInstance(editDialog).hide();
        }
        return;
    }

    if (editButton?.dataset.loading === 'true') return;
    if (editButton) editButton.dataset.loading = 'true';
    document.getElementById('ecm_' + i)?.remove();

    try {
        const responseText = await postText(jh_host + endpoint, { t: 'e', ci: i, v: '1' });
        if (!isJson(responseText)) throw new Error('Invalid comment response');
        const data = JSON.parse(responseText);
        const editorHtml = await textbbcode('0', i, data.content, 8);
        const dialogHtml = `<dialog class="dialog dialog-scrollable dialog-lg" id="ecm_${i}" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="ecm-title-${i}">
            <div class="dialog-header">
                <h5 class="dialog-title" id="ecm-title-${i}"><i class="bi bi-pen-square"></i> ${jhTE('edit.comment', 'Edit Comment')}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
            </div>
            <div class="dialog-body"><div class="text-wrap container-fluid" id="ecmb${i}">${editorHtml}</div></div>
            <div id="ecmf_${i}" class="dialog-footer">
                <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">${jhTE('cancel', 'Cancel')}</button>
                <button type="button" data-action="ecmt" data-comment-id="${jhAttrEsc(i)}" data-save="1" class="btn-solid theme-primary">${jhTE('save.changes', 'Save changes')}</button>
            </div>
        </dialog>`;
        document.getElementById('cmtdata')?.insertAdjacentHTML('beforeend', dialogHtml);
        const editDialog = document.getElementById('ecm_' + i);
        if (!editDialog) throw new Error('Comment editor dialog was not added');
        editDialog.addEventListener('hidden.bs.dialog', () => editDialog.remove(), { once: true });
        bootstrap.Dialog.getOrCreateInstance(editDialog).show();
    } catch (error) {
        console.error(error);
        pinfo(2);
    } finally {
        if (editButton) editButton.dataset.loading = 'false';
    }
}
//comment delete function
async function dcmt(i,c,isStaffDelete = false){
    if (!(await authuser())) {
        pinfo(0);
        return;
    }

    if (String(c) === '1') {
        const commentType = document.querySelector('#pncmt input[name="type"]')?.value;
        const endpoint = commentType === 'uwall' ? '/account/wall/' : '/comment/update/';
        const reason = document.getElementById('dcmr' + i)?.value ?? '';
        const deleteReplies = document.getElementById('dcmrep' + i)?.checked ? '1' : '0';
        const body = document.getElementById('dcmb' + i);
        const footer = document.getElementById('dcmf' + i);
        if (body) body.innerHTML = '<div class="d-flex justify-content-center p-3"><span class="spinner-grow" role="status"></span></div>';
        footer?.classList.add('d-none');

        try {
            const responseText = await postText(jh_host + endpoint, { ci: i, t: 'd', c: reason, dr: deleteReplies });
            const data = JSON.parse(responseText);
            if (data.status == '1') {
                const commentEl = document.getElementById('cmt_' + i);
                if (data.has_replies === true && commentEl) {
                    const wrapper = commentEl.querySelector(':scope > .comment-wrapper');
                    if (wrapper) {
                        const tpl = document.createElement('template');
                        tpl.innerHTML = layoutDeletedCmt({
                            id: i,
                            can_restore: Boolean(data.can_restore),
                            remby: data.remby || '',
                            rem_reason: data.rem_reason || '',
                            remon: data.remon || ''
                        }).trim();
                        if (tpl.content.firstElementChild) wrapper.replaceWith(tpl.content.firstElementChild);
                    }
                } else {
                    commentEl?.remove();
                    const parentId = Number(data.parent_id || 0);
                    if (parentId > 0) {
                        const replyList = document.querySelector(`#vrpy_${parentId} ul`);
                        const remaining = replyList ? replyList.children.length : 0;
                        if (remaining === 0) {
                            if (data.parent_removed === true) {
                                document.getElementById('cmt_' + parentId)?.remove();
                            } else {
                                const toggleBtn = document.querySelector(`[data-action="exprpy"][data-comment-id="${parentId}"]`);
                                toggleBtn?.parentElement?.remove();
                                document.getElementById('vrpy_' + parentId)?.remove();
                            }
                        } else {
                            const countEl = document.getElementById('trp_' + parentId);
                            if (countEl) {
                                countEl.textContent = String(remaining);
                                const labelSpan = countEl.parentElement;
                                if (labelSpan) {
                                    const lastNode = labelSpan.lastChild;
                                    if (lastNode && lastNode.nodeType === Node.TEXT_NODE) {
                                        lastNode.textContent = ` ${remaining === 1 ? 'Reply' : 'Replies'}`;
                                    }
                                }
                            }
                        }
                    }
                }
                const deleteDialog = document.getElementById('dcm_' + i);
                if (deleteDialog) bootstrap.Dialog.getOrCreateInstance(deleteDialog).hide();
            } else {
                if (body) {
                    body.replaceChildren();
                    const message = document.createElement('p');
                    message.textContent = data.response ?? jhT('delete.failed', 'Delete failed.');
                    body.append(message);
                }
                footer?.classList.remove('d-none');
            }
        } catch (error) {
            pinfo(2);
            footer?.classList.remove('d-none');
        }
        return;
    }

    const replyCount = document.querySelectorAll(`#vrpy_${i} ul > li`).length;
    const cascadeHtml = (isStaffDelete && replyCount > 0)
        ? `<div class="form-check mt-3">
                <input class="form-check-input" type="checkbox" id="dcmrep${i}" value="1">
                <label class="form-check-label small" for="dcmrep${i}">
                    ${jhTE('delete.comment.with_replies', 'Also delete all replies (%count%)').replace('%count%', String(replyCount))}
                </label>
            </div>`
        : '';
    const dialogHtml = `<dialog class="dialog dialog-scrollable dialog-lg" id="dcm_${i}" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="dcm-title-${i}">
        <div class="dialog-header">
            <h5 class="dialog-title" id="dcm-title-${i}"><i class="bi bi-trash"></i> ${jhTE('delete.comment', 'Delete Comment')}</h5>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
        </div>
        <div class="dialog-body">
            <p>${jhTE('delete.comment.confirm', 'Are you sure you want to delete this comment?')}</p>
            <p>${jhTE('delete.comment.reason', 'If you want to, please state your reason below.')}</p>
            <div class="text-wrap pt-2" id="dcmb${i}"><label for="dcmr${i}">${jhTE('reason', 'Reason:')}</label>&nbsp;<input id="dcmr${i}" class="form-control" type="text" maxlength="120">${cascadeHtml}</div>
        </div>
        <div id="dcmf${i}" class="dialog-footer">
            <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">${jhTE('cancel', 'Cancel')}</button>
            <button type="button" data-action="dcmt" data-comment-id="${jhAttrEsc(i)}" data-confirm-delete="1" class="btn-solid theme-danger">${jhTE('delete.comment', 'Delete Comment')}</button>
        </div>
    </dialog>`;
    document.getElementById('cmtdata')?.insertAdjacentHTML('beforeend', dialogHtml);
    const deleteDialog = document.getElementById('dcm_' + i);
    if (!deleteDialog) return;
    deleteDialog.addEventListener('hidden.bs.dialog', () => deleteDialog.remove(), { once: true });
    bootstrap.Dialog.getOrCreateInstance(deleteDialog).show();
}
async function pcmt(id, l) {
    const form = document.getElementById(id);
    const parentForm = document.getElementById('pncmt');
    if (!form || !parentForm) return;

    const parentId = form.querySelector('input[name="pci"]')?.value ?? '0';
    const type = parentForm.querySelector('input[name="type"]')?.value ?? '';
    const postId = parentForm.querySelector('input[name="pid"]')?.value ?? '';
    const endpoint = type === 'uwall' ? '/account/wall/' : '/comment/update/';
    const source = type === 'uwall' ? 'userwall' : 'comment';
    const textarea = document.getElementById(parentId === '0' ? 'cbody' : `cbody_${l}`);
    const commentText = textarea?.value ?? '';

    if (commentText.trim().length <= 1) {
        pinfo(1, jhTE('error', 'Error'), jhTE('comment.too.short', 'Comment cannot be less than 2 characters'), 1);
        return;
    }

    if (!await authuser()) {
        pinfo(0);
        return;
    }

    const waitHtml = `<div id="cpwait" class="d-flex align-items-center gap-2 my-2 ps-3"><span class="spinner-grow spinner-grow-sm" role="status"></span><strong>${jhTE('posting.comment', 'Posting Comment')}</strong></div>`;
    const commentBox = document.getElementById('cmtbox');
    const commentContainer = document.getElementById('ncmt');
    const replyBox = document.getElementById(`replybox_${l}`);
    if (parentId === '0') {
        if (commentBox) commentBox.style.display = 'none';
        commentContainer?.insertAdjacentHTML('beforeend', waitHtml);
    } else {
        await postReply(l, '0', '1');
        replyBox?.insertAdjacentHTML('beforeend', waitHtml);
    }

    try {
        const responseText = await postText(jh_host + endpoint, { ct: type, cti: postId, t: 'n', c: commentText, pi: parentId });
        if (!isJson(responseText)) throw new Error('Invalid comment response');
        const commentObj = JSON.parse(responseText)[0];
        const commentHtml = layoutcmt(commentObj, parentId === '0' ? 0 : 1, source);

        if (parentId === '0') {
            if (textarea) textarea.value = '';
            const commentList = document.querySelector('#cmtdata > ul');
            if (!commentList) {
                const cmtData = document.getElementById('cmtdata');
                if (cmtData) {
                    cmtData.innerHTML = `<ul class="list-group p-3" style="list-style:none;"><li id="cmt_${commentObj.id}" class="w-100" style="max-width:60rem;">${commentHtml}</li></ul>`;
                }
            } else {
                const item = document.createElement('li');
                item.id = `cmt_${commentObj.id}`;
                item.className = 'w-100';
                item.style.maxWidth = '60rem';
                item.innerHTML = commentHtml;
                commentList.prepend(item);
            }
        } else {
            if (textarea) textarea.value = '';
            let replyContainer = document.getElementById(`vrpy_${parentId}`);
            if (!replyContainer) {
                const replySection = document.createElement('div');
                replySection.innerHTML = `<div class="my-2">
                    <button class="btn-outline theme-primary btn-sm d-inline-flex align-items-center gap-2 p-1 rounded hover-bg" type="button" data-action="exprpy" data-comment-id="${jhAttrEsc(commentObj.pid)}">
                        <i id="vrpyi_${commentObj.pid}" class="bi bi-arrow-return-right"></i>
                        <span><span id="trp_${commentObj.pid}">1</span> Reply</span>
                    </button>
                    <div class="collapse" id="vrpy_${commentObj.pid}"><div class="pt-2 ms-2"><div class="ps-3 border-start border-2"><ul class="list-unstyled mb-0"><li id="cmt_${commentObj.id}">${commentHtml}</li></ul></div></div></div>
                </div>`;
                document.getElementById(`cmt_${parentId}`)?.append(replySection.firstElementChild);
                replyContainer = document.getElementById(`vrpy_${commentObj.pid}`);
            } else {
                const list = replyContainer.querySelector('ul') ?? replyContainer;
                const item = document.createElement('li');
                item.id = `cmt_${commentObj.id}`;
                item.innerHTML = commentHtml;
                list.prepend(item);
                const count = document.getElementById(`trp_${commentObj.pid}`);
                if (count) count.textContent = String(list.children.length);
            }

            if (replyContainer && !replyContainer.classList.contains('show')) exprpy(commentObj.pid);
        }
    } catch (error) {
        pinfo(2);
    } finally {
        new Timeago('time.timeago');
        document.getElementById('cpwait')?.remove();
        if (parentId === '0' && commentBox) commentBox.style.display = '';
    }
}

function pwait(s) {
    const wait = `
        <div id="pwait_msg" class="d-flex align-items-center gap-2 my-2 ps-3">
            <span class="spinner-grow spinner-grow-sm" role="status"></span>
            <strong>${s}</strong>
        </div>
    `;

    const commentBox = document.getElementById('cmtbox');
    const message = document.getElementById('pwait_msg');
    commentBox?.classList.add('d-none');
    message?.remove();
    document.getElementById('ncmt')?.insertAdjacentHTML('afterbegin', wait);
}
async function morecmt(i,m,p,t){
    if (t === 'l') await listwallpost(i,p,t);
    else await listComment(i,p,t);
    p++;
    if (p > m) {
        const moreContainer = document.getElementById('ncdata');
        if (moreContainer) moreContainer.style.display = 'none';
    } else {
        const moreButton = document.getElementById('mcbt');
        if (moreButton) {
            moreButton.dataset.action = 'morecmt';
            moreButton.dataset.pid = String(i);
            moreButton.dataset.tpg = String(m);
            moreButton.dataset.page = String(p);
            moreButton.dataset.pgt = String(t);
        }
    }
}

async function allcmt(n,t){
    if (t === 'l') await listwallpost(n,'all',t);
    else await listComment(n,'all',t);
}

async function listComment(i, p, t) {
    const loadMore = document.getElementById('ldmbtn');
    const loading = document.getElementById('onloadcmt');
    if (loadMore) loadMore.style.display = 'none';
    if (p !== '1' && loading) loading.style.display = '';

    try {
        const query = new URLSearchParams({ type: t, pcid: String(i), pg: String(p) });
        const response = await fetch(`${jh_host}/comment/?${query}`, { credentials: 'same-origin' });
        if (!response.ok) throw new Error(`Comment request failed (${response.status})`);
        const data = await response.json();
        const list = document.createElement('ul');
        list.className = 'list-group p-3';
        list.style.listStyle = 'none';

        for (const comment of data) {
            if (comment.pid !== '0' && comment.pid !== 0) continue;

            const commentId = comment.id;
            const item = document.createElement('li');
            item.id = `cmt_${commentId}`;
            item.className = 'w-100';
            item.style.maxWidth = '60rem';
            item.innerHTML = layoutcmt(comment, 0, 'comment');

            const replyData = comment.reply;
            if (replyData && replyData !== '0') {
                const replyCount = typeof replyData === 'object' ? Object.keys(replyData).length : 0;
                if (replyCount > 0) {
                    item.insertAdjacentHTML('beforeend', 
                    `<div class="m-3">
                        <button class="btn-outline theme-primary btn-sm d-inline-flex align-items-center gap-2 p-1 rounded hover-bg" type="button" data-action="exprpy" data-comment-id="${jhAttrEsc(commentId)}">
                            <i id="vrpyi_${commentId}" class="bi bi-arrow-return-right"></i>
                            <span><span id="trp_${commentId}" class="badge badge-subtle theme-primary rounded-pill me-1">${replyCount}</span> ${replyCount === 1 ? 'Reply' : 'Replies'}</span>
                        </button>
                    </div>`);
                }
                item.insertAdjacentHTML('beforeend', `<div class="collapse" id="vrpy_${commentId}"><div class="p-2"><div class="border-start border-1"><ul class="list-unstyled mb-0"></ul></div></div></div>`);
                const replyList = item.querySelector(`#vrpy_${commentId} ul`);
                listReplies(commentId, replyData, replyList, 'comment');
            }

            list.append(item);
        }

        const target = document.getElementById('cmtdata');
        if (target) {
            if (p === 'all') target.replaceChildren(list);
            else target.append(list);
            highlightReportedContent();
        }
    } catch (error) {
        pinfo(2);
    } finally {
        new Timeago('time.timeago');
        if (loading) loading.style.display = 'none';
        if (p !== 'all') {
            if (loadMore) loadMore.style.display = '';
        } else {
            const moreContainer = document.getElementById('ncdata');
            if (moreContainer) moreContainer.style.display = 'none';
        }
    }
}
    
function listReplies(commentId, data, list, obj) {
    if (!data || data === '0' || !list) {
        return;
    }
    const replies = Array.isArray(data) ? data : Object.values(data);
    const dlen = replies.length;
    for (let i = 0; i < dlen; i++) {
        const reply = replies[i];
        if (commentId == reply.pid) {
            const comments = layoutcmt(reply, 1, obj);
            const item = document.createElement('li');
            item.id = `cmt_${reply.id}`;
            item.innerHTML = comments;
            list.append(item);
        }
    }
}

function listwallpost(i, p, t) {
    const loadMore = document.getElementById('ldmbtn');
    const loading = document.getElementById('onloadcmt');
    if (loadMore) loadMore.style.display = 'none';
    if (p !== '1' && loading) loading.style.display = '';

    return postJSON(jh_host + '/account/wall/', { t, cti: i, pg: p })
        .then(data => {
            if (!Array.isArray(data)) return;

            const list = document.createElement('ul');
            list.className = 'list-group list-unstyled';

            for (const comment of data) {
                if (String(comment.pid) !== '0') continue;

                const commentId = comment.id;
                const replyData = comment.reply;
                const replyCount = replyData && replyData !== '0' ? Object.keys(replyData).length : 0;
                const item = document.createElement('li');
                item.id = `cmt_${commentId}`;
                item.className = 'list-group-item border-0 p-0 mb-3 w-100';
                item.style.maxWidth = '60rem';
                item.innerHTML = layoutcmt(comment, 0, 'userwall');

                if (replyCount > 0) {
                    item.insertAdjacentHTML('beforeend', 
                    `<div class="ps-5 m-3">
                        <button class="btn-outline theme-primary btn-sm d-inline-flex align-items-center gap-2 p-1 rounded hover-bg" type="button" title="View replies" data-action="exprpy" data-comment-id="${jhAttrEsc(commentId)}">
                            <i id="vrpyi_${commentId}" class="bi bi-arrow-return-right"></i>
                            <span class="d-inline-flex align-items-center"><span id="trp_${commentId}" class="badge badge-subtle theme-primary rounded-pill me-1">${replyCount}</span><span>${replyCount === 1 ? 'Reply' : 'Replies'}</span></span>
                        </button>
                    </div>
                    <div class="collapse" id="vrpy_${commentId}"><div class="pt-2 ps-5"><ul class="list-unstyled"></ul></div></div>`);
                    listReplies(commentId, replyData, item.querySelector(`#vrpy_${commentId} ul`), 'userwall');
                }

                list.append(item);
            }

            const target = document.getElementById('cmtdata');
            if (target) {
                if (p === 'all') target.replaceChildren(list);
                else target.append(list);
                highlightReportedContent();
            }
        })
        .catch(() => pinfo(2))
        .finally(() => {
            if (typeof Timeago !== 'undefined') new Timeago('time.timeago');
            if (loading) loading.style.display = 'none';
            if (p === 'all') {
                const moreContainer = document.getElementById('ncdata');
                if (moreContainer) moreContainer.style.display = 'none';
            } else if (loadMore) {
                loadMore.style.display = '';
            }
        });
}
async function addfriend(userId) {
    if (!await authuser()) {
        pinfo(0);
        return;
    }

    const targetBtn = document.getElementById("add_friend");
    if (targetBtn) targetBtn.disabled = true;

    let sent = false;
    try {
        const data = await postJSON(`${jh_host}/account/social/`, { r: userId, a: 'r' });
        pinfo(1, jhTE('friend.request', 'Friend Request'), data.response, 1);
        sent = data.success === true;
        if (sent && targetBtn?.parentElement) targetBtn.parentElement.title = data.response;
    } catch (error) {
        pinfo(2);
    } finally {
        if (targetBtn && !sent) targetBtn.disabled = false;
    }
}

async function resfriend(userId, a) {
    if (!await authuser()) {
        pinfo(0);
        return;
    }

    const reqElem = document.getElementById(`req_${userId}`);
    if (reqElem) reqElem.style.display = "none";

    try {
        const data = await postJSON(`${jh_host}/account/social/`, { r: userId, a: 'u', p: a });
        pinfo(1, jhTE('friend.request', 'Friend Request'), data.response, 1);

        if (reqElem && data.success === true) reqElem.remove();
        else if (reqElem) reqElem.style.display = "";
    } catch (error) {
        if (reqElem) reqElem.style.display = "";
        pinfo(2);
    }
}

async function unfriendUser(username, friendId) {
    if (!await authuser()) {
        pinfo(0);
        return;
    }

    if (!(await window.jhConfirm(jhT('unfriend.confirm', 'Are you sure you want to remove %user% from your friends?', { '%user%': username }), { danger: true }))) {
        return;
    }

    const cardWrapper = document.getElementById(`friend_card_${friendId}`)?.closest('.col');

    try {
        const data = await postJSON(`${jh_host}/account/social/`, { r: friendId, a: 'd' });
        pinfo(1, jhTE('friend.status', 'Friend Status'), data.response, 1);

        if (cardWrapper && data.success === true) {
            cardWrapper.style.transition = "opacity 0.3s ease, transform 0.3s ease";
            cardWrapper.style.opacity = "0";
            cardWrapper.style.transform = "scale(0.9)";
            setTimeout(() => cardWrapper.remove(), 300);
        }
    } catch (error) {
        pinfo(2);
    }
}
async function check_ritem(itemId, resourceType, token = '') {
    try {
        const data = await postJSON(`${jh_host}/report/`, { rq: 'c', ri: itemId, rt: resourceType, ...(token ? { community_token: token } : {}) });

        return {
            status: data?.status ?? '1',
            response: data?.response ?? 'request failed'
        };
    } catch (error) {
        if (typeof pinfo === 'function') {
            pinfo(2);
        }
        return {
            status: '1',
            response: 'request failed'
        };
    }
}
function bufferToBase64(buffer) {
    if (!buffer) return '';
    const bytes = new Uint8Array(buffer);
    try {
        return bytes.toBase64({ alphabet: 'base64url' });
    } catch (e) {
        let binaryStr = '';
        const len = bytes.byteLength;
        for (let i = 0; i < len; i++) {
            binaryStr += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binaryStr)
            .replace(/\+/g, '-')
            .replace(/\//g, '_')
            .replace(/=+$/, ''); 
    }
}
function base64ToBuffer(str, forceBase64 = false) {
    if (typeof str !== 'string') return str;
    let cleanStr = str.trim();
    const binaryMimeRegex = /^=\?BINARY\?B\?(.*?)\?=$/i;
    const match = cleanStr.match(binaryMimeRegex);
    if (match) {
        cleanStr = match[1];
        forceBase64 = true; 
    }

    // Continue with your regular parsing logic...
    const isBase64 = /^[A-Za-z0-9_=-]+$/.test(cleanStr);
    if (!forceBase64 && (!isBase64 || cleanStr.length < 8)) { 
        return new TextEncoder().encode(cleanStr).buffer;
    }

    try {
        const isStandard = cleanStr.includes('+') || cleanStr.includes('/');
        return Uint8Array.fromBase64(cleanStr, { alphabet: isStandard ? 'base64' : 'base64url' }).buffer;
    } catch (e) {
        try {
            let base64Str = cleanStr.replace(/-/g, '+').replace(/_/g, '/');
            while (base64Str.length % 4) base64Str += '=';
            const binaryStr = window.atob(base64Str);
            const bytes = new Uint8Array(binaryStr.length);
            for (let i = 0; i < binaryStr.length; i++) {
                bytes[i] = binaryStr.charCodeAt(i);
            }
            return bytes.buffer;
        } catch (innerError) {
            return new TextEncoder().encode(cleanStr).buffer;
        }
    }
}
function checkOrigin() {
    const allowedOrigin = jh_host;

    if (location.origin !== allowedOrigin) {
        pinfo(1, jhTE('error', 'Error'), jhTE('origin.mismatch', 'Origin mismatch.'), 1);
        throw new Error("Invalid origin");
    }
}
async function registerPasskey() {
    const content = document.getElementById('pkcontent');
    const spinner = document.getElementById('pkspinner');
    const footer = document.getElementById('pkmodalfooter');
    const errorBox = document.getElementById('pkerror');
    const success = document.getElementById('pksuccess');
    const deviceName = (document.getElementById('pkDeviceName')?.value || '').trim().slice(0, 100);
    errorBox.style.display = 'none';
    success.style.display = 'none';
    content.style.display = 'none';
    spinner.style.display = '';
    footer.style.display = 'none';

    try {
        checkOrigin();
        const csrfToken = document.getElementById('pk-csrf-token')?.value || '';
        const res = await fetch('/auth/r/register/?action=start', {
            method: 'GET',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin'
        });
        if (!res.ok) throw new Error('Server rejected registration request');
        const options = await res.json();
        if (!options?.publicKey || !options.registrationId) {
            throw new Error(typeof options?.error === 'string' ? options.error : 'Invalid registration response');
        }
        const registrationId = options.registrationId;
        delete options.registrationId;
        options.publicKey.challenge = base64ToBuffer(options.publicKey.challenge, true);
        options.publicKey.user.id = base64ToBuffer(options.publicKey.user.id, false);
        if (Array.isArray(options.publicKey.excludeCredentials)) {
            options.publicKey.excludeCredentials = options.publicKey.excludeCredentials.map(c => ({
                ...c,
                id: typeof c.id === 'string' ? base64ToBuffer(c.id, true) : c.id
            }));
        }
        const cred = await navigator.credentials.create(options);
        if (!cred) throw new Error('Passkey registration was cancelled');
        const data = {
            id: cred.id,
            rawId: bufferToBase64(cred.rawId),
            response: {
                clientDataJSON: bufferToBase64(cred.response.clientDataJSON),
                attestationObject: bufferToBase64(cred.response.attestationObject)
            },
            type: cred.type,
            registrationId,
            deviceName
        };
        const finish = await fetch('/auth/r/create/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            credentials: 'same-origin',
            body: JSON.stringify(data)
        });
        const result = await finish.json();
        if (!finish.ok || result.status !== true) {
            throw new Error(typeof result.msg === 'string' ? result.msg : 'Registration failed');
        }
        success.style.display = '';
    } catch (error) {
        console.error('Passkey registration failed:', error);
        errorBox.textContent = error.name === 'InvalidStateError'
            ? jhT('pk.already.registered', 'This device or passkey is already registered to your account.')
            : (error.message || jhT('pk.register.failed', 'Passkey registration failed. Please try again.'));
        errorBox.style.display = '';
        content.style.display = '';
        footer.style.display = '';
    } finally {
        spinner.style.display = 'none';
    }
}
function resetPKForm(){
    document.getElementById('pkcontent').style.display = '';
    document.getElementById('pkspinner').style.display = 'none';
    document.getElementById('pkmodalfooter').style.display = '';
    document.getElementById('pkerror').style.display = 'none';
    document.getElementById('pksuccess').style.display = 'none';
    const nameInput = document.getElementById('pkDeviceName');
    if (nameInput) nameInput.value = '';
}
async function loginPasskey() {
    checkOrigin();
    const csrfToken = document.getElementById("pk-csrf-token") ? document.getElementById("pk-csrf-token").value : '';
    let showd = "display:block;"; 
    let hided = "display:none;";
    
    const username = document.getElementById("username").value.trim();
    if (!username) {
        pinfo(1, jhTE('error', 'Error'), jhTE('enter.valid.username', 'Enter a valid username'), 1);
        return;
    } else {
        document.getElementById("pkcontent").style = hided;
        document.getElementById("pkspinner").style = showd;
        document.getElementById("pkmodalfooter").style = hided;
    }
    const res = await fetch("/auth/l/check/", {
        method: "POST",
        headers: { 
            "Content-Type": "application/json",
            "X-CSRF-Token": csrfToken
        },
        credentials: "same-origin",
        body: JSON.stringify({ username })
    });

    if (!res.ok) {
        document.getElementById("pkerror").innerHTML = "Login request rejected";
        document.getElementById("pkspinner").style = hided;
        document.getElementById("pkerror").style = showd;
        return;
    }

    const options = await res.json();
    if (options && options.publicKey) {
        if (typeof options.publicKey.challenge === 'string') {
            options.publicKey.challenge = base64ToBuffer(options.publicKey.challenge, true);
        }
        if (Array.isArray(options.publicKey.allowCredentials) && options.publicKey.allowCredentials.length > 0) {
            options.publicKey.allowCredentials = options.publicKey.allowCredentials.map(c => ({
                ...c,
                id: typeof c.id === 'string' ? base64ToBuffer(c.id, true) : c.id
            }));
        } else {
            delete options.publicKey.allowCredentials;
        }
    } else {
        document.getElementById("pkspinner").style = hided;
        document.getElementById("pkerror").textContent = String(options?.error || "Passkey login failed");
        document.getElementById("pkerror").style = showd;
        return;
    }

    let assertion;
    try {
        assertion = await navigator.credentials.get(options);
    } catch (err) {
        document.getElementById("pkspinner").style = hided;
        document.getElementById("pkerror").innerHTML = "Passkey login failed";
        document.getElementById("pkerror").style = showd;
        return;
    }

    const data = {
        id: assertion.id,
        rawId: bufferToBase64(assertion.rawId),
        response: {
            clientDataJSON: bufferToBase64(assertion.response.clientDataJSON),
            authenticatorData: bufferToBase64(assertion.response.authenticatorData),
            signature: bufferToBase64(assertion.response.signature),
            userHandle: assertion.response.userHandle
                ? bufferToBase64(assertion.response.userHandle)
                : null
        },
        type: assertion.type
    };
    const finish = await fetch("/auth/l/login/", {
        method: "POST",
        headers: { 
            "Content-Type": "application/json",
            "X-CSRF-Token": csrfToken
        },
        credentials: "same-origin",
        body: JSON.stringify(data)
    });

    if (!finish.ok) {
        const msg = await finish.text();
        document.getElementById("pkspinner").style = hided;
        document.getElementById("pkerror").textContent = "Login failed: " + msg;
        document.getElementById("pkerror").style = showd;
        return;
    } else {
        document.getElementById("pkspinner").style = hided;
        document.getElementById("pksuccess").style = showd;
        setTimeout(function () {
            const urlParams = new URLSearchParams(window.location.search);
            const redirectParam = urlParams.get('r') || '';
            const host = typeof jh_host !== 'undefined' ? jh_host : '';
            const safeRedirect = /^\/(?![/\\])/.test(redirectParam) ? redirectParam : '';
            window.location.href = safeRedirect || (host + '/home/');
        }, 3000);
    }
}
function passStrength(password,strengthBar,strengthText){
    const val = password.value;
    let score = 0;
    if(val.length >= 8) score += 25;
    if(/[A-Z]/.test(val)) score += 25;
    if(/[0-9]/.test(val)) score += 25;
    if(/[^A-Za-z0-9]/.test(val)) score += 25;
    strengthBar.style.width = score + '%';
    if(score <= 25){
        strengthBar.className = 'progress-bar bg-danger';
        strengthText.textContent = jhT('pass.weak', 'Weak');
    } else if(score <= 50){
        strengthBar.className = 'progress-bar bg-warning';
        strengthText.textContent = '50%';
    } else if(score <= 75){
        strengthBar.className = 'progress-bar bg-info';
        strengthText.textContent = '75%';
    } else {
        strengthBar.className = 'progress-bar bg-success';
        strengthText.textContent = jhT('pass.accepted', 'Accepted');
    }
}
function togglePass(id, btn){
    const input = document.getElementById(id);
    if(input.type === 'password'){
        input.type = 'text';
        btn.textContent = jhT('hide', 'Hide');
    } else {
        input.type = 'password';
        btn.textContent = jhT('show', 'Show');
    }
}
async function rep_item(itemId, itemType, token = '') {
    if (!await authuser()) {
        pinfo(0);
        return;
    }
    const { status, response } = await check_ritem(itemId, itemType, token);

    if (status === '1') {
        pinfo(1, jhTE('report', 'Report'), response, 1);
        return;
    }

    // 2. Open modal to prompt for reason
    renderReportModal(itemId, itemType, token);
}

/**
 * Builds and displays the Bootstrap report dialog.
 */
function renderReportModal(itemId, itemType, token = '') {
    const modalId = `ri${itemId}`;
    document.getElementById(modalId)?.remove();

    const dialogHtml = `
        <dialog class="dialog dialog-scrollable dialog-lg" id="${modalId}" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="${modalId}-title">
                    <div class="dialog-header">
                        <h5 class="dialog-title" id="${modalId}-title"><i class="bi bi-flag-fill"></i> ${jhTE('report', 'Report')}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="${jhTE('close', 'Close')}"></button>
                    </div>
                    <div class="dialog-body">
                        <div class="text-wrap pt-2" id="rib${itemId}">
                            <p>${jhTE('report.prompt', 'Want to report this?')}</p>
                            <p>${jhTE('report.reason.help', 'If you want to report, please state your reason below (max 150 characters):')}</p>
                            <div class="mb-3">
                                <label for="rir${itemId}" class="form-label fw-bold">${jhTE('reason', 'Reason:')}</label>
                                <input id="rir${itemId}" class="form-control" type="text" maxlength="150" placeholder="${jhTE('enter.reason', 'Enter reason...')}">
                            </div>
                        </div>
                    </div>
                    <div id="rif${itemId}" class="dialog-footer">
                        <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">${jhTE('cancel', 'Cancel')}</button>
                        <button type="button" id="btnSubmitReport${itemId}" class="btn-solid theme-warning">${jhTE('report', 'Report')}</button>
                    </div>
        </dialog>`;

    document.body.insertAdjacentHTML('beforeend', dialogHtml);

    const dialog = document.getElementById(modalId);
    dialog.addEventListener('hidden.bs.dialog', () => dialog.remove(), { once: true });
    bootstrap.Dialog.getOrCreateInstance(dialog).show();

    // Attach click handler for report submission
    document.getElementById(`btnSubmitReport${itemId}`)?.addEventListener('click', async function () {
        const reason = document.getElementById(`rir${itemId}`)?.value.trim() ?? '';

        if (reason.length <= 3 || reason.length > 150) {
            pinfo(1, jhTE('validation.error', 'Validation Error'), jhTE('report.reason.length', 'Reason must be between 4 and 150 characters.'), 1);
            return;
        }

        await submitReport(itemId, itemType, reason, token);
    });

    // Automatically remove modal element from DOM after it's hidden
}

/**
 * Sends the report payload to the backend server.
 */
async function submitReport(itemId, itemType, reason, token = '') {
    const bodyContainer = document.getElementById(`rib${itemId}`);
    const footerContainer = document.getElementById(`rif${itemId}`);
    if (!bodyContainer || !footerContainer) return;
    const formHtml = bodyContainer.innerHTML;
    const showError = message => {
        bodyContainer.innerHTML = formHtml;
        const input = document.getElementById(`rir${itemId}`);
        if (input) input.value = reason;
        const error = document.createElement('div');
        error.className = 'fg-danger mt-2';
        error.setAttribute('role', 'alert');
        error.textContent = message;
        bodyContainer.append(error);
        footerContainer.classList.remove('d-none');
    };

    // Show loading spinner and hide buttons
    bodyContainer.innerHTML = `
        <div class="d-flex justify-content-center p-4">
            <div class="spinner-grow fg-warning" role="status">
                <span class="visually-hidden">${jhTE('sending.request', 'Sending Request...')}</span>
            </div>
        </div>
    `;
    footerContainer.classList.add('d-none');

    try {
        const data = await postJSON(`${jh_host}/report/`, { rq: 'r', ri: itemId, rt: itemType, r: reason, ...(token ? { community_token: token } : {}) });

        if (data?.status === '1') {
            bodyContainer.innerHTML = `<div class="text-center p-3 fg-success fs-lg"><b>${jhTE('reported.success', 'Reported Successfully')}</b></div>`;
            
            // Close modal automatically after 1.5 seconds
            setTimeout(() => {
                const dialog = document.getElementById(`ri${itemId}`);
                if (dialog) bootstrap.Dialog.getOrCreateInstance(dialog).hide();
            }, 1500);
        } else {
            showError(data?.response || jhT('reporting.failed', 'Reporting Failed'));
        }
    } catch (error) {
        showError(jhT('processing.error', 'An error occurred while processing your request.'));
        if (typeof pinfo === 'function') {
            pinfo(2);
        }
    }
}
const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
const tooltipList = [...tooltipTriggerList].map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
//searchbar
function chk_query(q) {
    return String(q).trim().length >= 2;
}
 
// The autoComplete instance (global, as before)
var searchbar = null;
 
function initSearchBar() {
    const form  = document.getElementById('search_form');
    const input = document.getElementById('searchbar');
    if (!form || !input) return;
 
    const clearBtn = form.querySelector('.search-clear-btn');
    const hints    = document.getElementById('search-suggestions');   // optional "popular searches" box elsewhere on the page
 
    let controller = null;    // lets a new suggestion request cancel the previous one
    let navigating = false;   // stops two handlers from both navigating
 
    /* ---- helpers ---- */
 
    // No DOMPurify here: it escapes text as if it were HTML ("R&B" became "R&amp;B"), which broke searches.
    // encodeURIComponent is the right protection for a URL.
    const go = (query) => {
        query = String(query).trim();
        if (!chk_query(query) || navigating) return;
        navigating = true;
        window.location.href = `${jh_host}/search/${encodeURIComponent(query)}/`;
    };
 
    // The clear (x) button only shows while the field has text (see .is-filled in the CSS)
    const sync = () => form.classList.toggle('is-filled', input.value.length > 0);
 
    const setBusy = (on) => form.setAttribute('aria-busy', on ? 'true' : 'false');

    const extractSuggestionText = (val, fallbackMatch) => {
        if (typeof val === 'string') return val;
        if (val && typeof val === 'object' && typeof val.data === 'string') return val.data;
        return String(fallbackMatch || '').replace(/<[^>]*>/g, '');
    };
 
    /* ---- autoComplete ---- */
 
    searchbar = new autoComplete({
        selector: '#searchbar',
        // no placeHolder: the translated one from the template stays
        threshold: 2,
        debounce: 200,
        query: (text) => String(text).trim(),
 
        data: {
            src: async (query) => {
                controller?.abort();                       // drop the previous request, its answer is out of date
                const mine = controller = new AbortController();
                setBusy(true);
 
                try {
                    // the query goes into a URL path, so it must be encoded ("a/b" or "50%" broke the old request)
                    const res = await fetch(`${jh_host}/fetch/suggest/${encodeURIComponent(query)}/`, { signal: mine.signal });
                    if (!res.ok) throw new Error(`suggest ${res.status}`);
                    const data = await res.json();
                    return Array.isArray(data) ? data : [];
                } catch (e) {
                    return [];   // failed or cancelled: no suggestions (the old code returned the Error object itself)
                } finally {
                    if (controller === mine) setBusy(false);
                }
            },
            keys: ['data']
        },
 
        resultsList: {
            maxResults: 7,
            id: 'searchbarlist'      // looks come from the CSS, not from inline styles
        },
 
        resultItem: {
            highlight: 'text-info fw-semibold',
            selected: 'text-danger fw-semibold',
            id: 'searchbartag',
            element: (item, data) => {
                // data.match is the suggestion with the matching part wrapped in markup. Suggestions come from
                // user-created content (torrent names), so only the highlight tags are allowed through.
                const span = document.createElement('span');
                span.className = 'search-suggestion';
                if (typeof DOMPurify !== 'undefined' && typeof DOMPurify.sanitize === 'function') {
                    span.innerHTML = DOMPurify.sanitize(data.match, { ALLOWED_TAGS: ['mark', 'span'], ALLOWED_ATTR: ['class'] });
                } else {
                    span.textContent = extractSuggestionText(data.value, data.match);
                    if (typeof window.jhLoadScript === 'function') window.jhLoadScript('/static/js/purify.min.js');
                }
                item.textContent = '';
                item.appendChild(span);
            }
        },
 
        submit: true,
 
        events: {
            input: {
                selection: (event) => {
                    const keyword = extractSuggestionText(event.detail.selection.value, event.detail.selection.match);
                    input.value = keyword;
                    sync();
                    go(keyword);
                }
            }
        }
    });
 
    /* ---- the field ---- */
 
    // Arrow keys through the suggestions: show the highlighted one in the field
    input.addEventListener('navigate', (e) => {
        input.value = extractSuggestionText(e.detail.selection.value, e.detail.selection.match);
        sync();
    });
 
    // The suggestion list covers the hint tooltip, so hide the tooltip while the list is open
    input.addEventListener('open', () => {
        if (window.bootstrap) bootstrap.Tooltip.getInstance(input)?.hide();
    });
 
    input.addEventListener('input', sync);
 
    // Enter in the field and the magnifier button both submit the form, so one handler covers both
    // (it replaces the old keydown handler and the #searchbtn click handler)
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        go(input.value);
    });
 
    clearBtn?.addEventListener('click', () => {
        input.value = '';
        input.focus();
        input.dispatchEvent(new Event('input', { bubbles: true }));   // closes the list and updates the other listeners
    });
 
    /* ---- optional "popular searches" box ---- */
 
    if (hints) {
        const show = (on) => { hints.style.display = on ? 'block' : 'none'; };
        input.addEventListener('focus', () => { if (!input.value) show(true); });
        input.addEventListener('blur', () => setTimeout(() => show(false), 200));   // delay so a click on an item still lands
        input.addEventListener('input', () => show(!input.value));
    }
 
    // Coming back with the Back button: allow searching again and restore the clear button state
    window.addEventListener('pageshow', () => {
        navigating = false;
        sync();
    });
 
    sync();   // the field can start with the current query
}
 
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSearchBar);
} else {
    initSearchBar();
}


const bindTabUrls = (elementsOrSelector) => {
  // 1. Figure out if we were given a string (like '.tabs a') or actual DOM elements
  const tabLinks = typeof elementsOrSelector === 'string' 
    ? document.querySelectorAll(elementsOrSelector) 
    : elementsOrSelector;

  // Stop if nothing was found
  if (!tabLinks || tabLinks.length === 0) return;

  // 2. Listen for clicks on every tab link
  tabLinks.forEach(link => {
    link.addEventListener('click', (e) => {
      const hash = link.getAttribute('href');
      
      // Update the URL silently if the href is a valid hash (e.g., "#profile")
      if (hash && hash.startsWith('#')) {
        history.replaceState(null, '', hash);
      }
    });
  });

  // 3. Check the URL when the page first loads
  const currentHash = window.location.hash;
  if (currentHash) {
    // Find the specific link in our collection that matches the URL hash
    const activeLink = Array.from(tabLinks).find(link => link.getAttribute('href') === currentHash);
    
    if (activeLink) {
      // Programmatically click the link so your UI updates
      activeLink.click(); 
    }
  }
};


Timeago.registerLocale(jh_locale, jh_tago);
new Timeago('time.timeago');
/*
        function openLightbox(src, title, caption) {
            document.getElementById('lightboxMainImage').src = src;
            document.getElementById('lightboxTitle').textContent = title;
            document.getElementById('lightboxCaption').textContent = caption;
            
            const captionElement = document.getElementById('lightboxCaption');
            captionElement.style.display = caption.trim() === "" ? "none" : "inline-block";

            new bootstrap.Dialog(document.getElementById('globalLightboxModal')).show();
        }


        document.addEventListener('click', function(e) {
            if (e.target && e.target.classList.contains('shortcode-lightbox-trigger')) {
                openLightbox(
                    e.target.getAttribute('data-full-src'),
                    e.target.getAttribute('data-title'),
                    e.target.getAttribute('data-caption')
                );
            }
        });
*/
        function openEditModal(id, title, caption) {
            document.getElementById('edit_image_id').value = id;
            document.getElementById('edit_custom_title').value = title;
            document.getElementById('edit_custom_caption').value = caption;
            const dialog = document.getElementById('editMetadataModal');
            if (dialog) bootstrap.Dialog.getOrCreateInstance(dialog).show();
        }
(function() {
        const hash = window.location.hash;
        if (hash) {
            const targetTabTrigger = document.querySelector(`[data-bs-toggle="tab"][data-bs-target="${hash}"], [data-bs-toggle="tab"][href$="${hash}"]`);
            if (targetTabTrigger) {
                const tab = new bootstrap.Tab(targetTabTrigger);
                tab.show();
            }
        }

document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function(tabEl) {
    tabEl.addEventListener('shown.bs.tab', function (event) {
        const target = event.target.getAttribute('data-bs-target') || event.target.getAttribute('href');
        if (target && target.startsWith('#')) {
            const cleanUrl = window.location.pathname + target;
            history.replaceState(null, '', cleanUrl);
        }
    });
});
})();
document.addEventListener('DOMContentLoaded', function () {
    if (!document.getElementById('externalLinkModal')) {
        const modalHtml = `
                <dialog class="dialog" id="externalLinkModal" aria-labelledby="externalLinkModalLabel">
                            <div class="dialog-header theme-warning">
                                <h5 class="dialog-title" id="externalLinkModalLabel">External Link Warning</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
                            </div>
                            <div class="dialog-body">
                <p>You are about to leave our website and visit an external link:</p>
                                <p class="text-break fw-bold fg-primary" id="externalTargetUrl"></p>
                                <small class="fg-2">We are not responsible for the content or privacy practices of external sites.</small>
              </div>
                            <div class="dialog-footer">
                                <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">Cancel</button>
                                <a id="externalProceedBtn" href="#" target="_blank" rel="noopener noreferrer" class="btn-solid theme-primary">Proceed to Link</a>
              </div>
                </dialog>`;
        
        document.body.insertAdjacentHTML('beforeend', modalHtml);
    }
});
// Handle click event delegation for external links
document.addEventListener('click', function (event) {
    const link = event.target.closest('a');
    if (!link) return;

    // The modal's own "Proceed" button must navigate normally (it is an external link too)
    if (link.id === 'externalProceedBtn') {
        const dlg = document.getElementById('externalLinkModal');
        if (dlg && typeof dlg.close === 'function') {
            setTimeout(function () { try { dlg.close(); } catch (e) {} }, 0);
        }
        return;
    }

    const href = link.getAttribute('href');
    if (!href) return;

    try {
        const targetUrl = new URL(href, window.location.origin);

        // Check if the link is external
        const host = targetUrl.hostname.toLowerCase();
        const meta = document.querySelector('meta[name="external-link-whitelist"]');
        const whitelist = (meta ? meta.content : '').split(/[\s,]+/).map(function (d) { return d.replace(/^[a-z]+:\/\//, '').replace(/[\/:].*$/, '').replace(/^\*?\./, '').toLowerCase(); }).filter(Boolean);
        const whitelisted = whitelist.some(function (d) { return host === d || host.endsWith('.' + d); });

        if ((targetUrl.protocol === 'http:' || targetUrl.protocol === 'https:') && targetUrl.origin !== window.location.origin && !whitelisted) {
            event.preventDefault(); // Pause instant navigation

            const modalElement = document.getElementById('externalLinkModal');
            if (!modalElement) return;

            // Populate modal elements
            document.getElementById('externalTargetUrl').textContent = href;
            document.getElementById('externalProceedBtn').setAttribute('href', href);

            // Trigger the Bootstrap 6 dialog.
            const externalDialog = bootstrap.Dialog.getOrCreateInstance(modalElement);
            externalDialog.show();
        }
    } catch (e) {
        // Ignore invalid URLs, mailto:, or anchor links (#)
    }
});

// Delegated handlers for CSP-safe actions (replaces inline event attributes)
const jhConfirmBypass = new WeakSet();
document.addEventListener('click', (event) => {
    const confirmEl = event.target.closest('[data-confirm]');
    if (confirmEl && confirmEl.tagName !== 'FORM') {
        if (jhConfirmBypass.has(confirmEl)) {
            jhConfirmBypass.delete(confirmEl);
        } else {
            const msg = (confirmEl.dataset.confirm || '').trim();
            if (msg !== '') {
                event.preventDefault();
                event.stopImmediatePropagation();
                window.jhConfirm(msg, { danger: true }).then((ok) => {
                    if (!ok) return;
                    jhConfirmBypass.add(confirmEl);
                    confirmEl.click();
                });
                return;
            }
        }
    }

    const unfriendBtn = event.target.closest('[data-unfriend-id]');
    if (unfriendBtn) {
        event.preventDefault();
        unfriendUser(unfriendBtn.dataset.unfriendUser || '', Number(unfriendBtn.dataset.unfriendId));
        return;
    }

    const resfriendBtn = event.target.closest('[data-resfriend-id]');
    if (resfriendBtn) {
        event.preventDefault();
        resfriend(Number(resfriendBtn.dataset.resfriendId), resfriendBtn.dataset.resfriendAction || '0');
        return;
    }

    const treeBtn = event.target.closest('[data-tree-toggle]');
    if (treeBtn && typeof treefld === 'function') {
        treefld(treeBtn.dataset.treeToggle);
        return;
    }

    const reportBtn = event.target.closest('[data-report-manage-id]');
    if (reportBtn && typeof r_manage === 'function') {
        event.preventDefault();
        r_manage(reportBtn.dataset.reportManageId, reportBtn.dataset.reportManageType || '', reportBtn);
        return;
    }

    const el = event.target.closest('[data-action]');
    if (!el) return;

    switch (el.dataset.action) {
        case 'reset-pk-form':
            if (el.tagName === 'A' && el.getAttribute('href') === '#') event.preventDefault();
            if (typeof resetPKForm === 'function') resetPKForm();
            break;
        case 'register-passkey':
            if (typeof registerPasskey === 'function') registerPasskey();
            break;
        case 'reload-page':
            location.reload();
            break;
        case 'toggle-pass':
            if (typeof togglePass === 'function') togglePass(el.dataset.target || '', el);
            break;
        case 'add-friend':
            if (typeof addfriend === 'function') addfriend(Number(el.dataset.userId));
            break;
        case 'rep-item':
            if (typeof rep_item === 'function') {
                if (el.dataset.reportToken) rep_item(el.dataset.itemId, el.dataset.itemType, el.dataset.reportToken);
                else rep_item(el.dataset.itemId, el.dataset.itemType);
            }
            break;
        case 'pcmt':
            if (typeof pcmt === 'function') {
                if (el.dataset.commentId !== undefined) pcmt(el.dataset.formId, el.dataset.commentId);
                else pcmt(el.dataset.formId);
            }
            break;
        case 'morecmt':
            if (typeof morecmt === 'function') morecmt(el.dataset.pid, el.dataset.tpg, el.dataset.page || '2', el.dataset.pgt);
            break;
        case 'allcmt':
            if (typeof allcmt === 'function') allcmt(el.dataset.pid, el.dataset.pgt);
            break;
        case 'ecmt':
            if (typeof ecmt === 'function') {
                if (el.dataset.save === '1') ecmt(Number(el.dataset.commentId), 1);
                else ecmt(Number(el.dataset.commentId));
            }
            break;
        case 'dcmt':
            if (typeof dcmt === 'function') {
                if (el.dataset.confirmDelete === '1') dcmt(Number(el.dataset.commentId), 1);
                else dcmt(Number(el.dataset.commentId), 0, el.dataset.staffDelete === '1');
            }
            break;
        case 'rcmt':
            if (typeof rcmt === 'function') rcmt(Number(el.dataset.commentId));
            break;
        case 'show-voters':
            if (typeof showCommentVoters === 'function') showCommentVoters(el.dataset.commentId, el.dataset.voteType);
            break;
        case 'cmtrat':
            if (typeof cmtrat === 'function') cmtrat(el.dataset.commentId, el.dataset.voteAction);
            break;
        case 'post-reply':
            if (typeof postReply === 'function') {
                if (el.dataset.close === '1') postReply(el.dataset.rid, el.dataset.ryid, '1');
                else postReply(el.dataset.rid, el.dataset.ryid);
            }
            break;
        case 'exprpy':
            if (typeof exprpy === 'function') exprpy(Number(el.dataset.commentId));
            break;
        case 'bb-tag':
            if (typeof BBTag === 'function') {
                if (el.dataset.bbArg !== undefined) BBTag(el.dataset.bbTag, el.dataset.bbType, el.dataset.bbTarget, el.dataset.bbForm, el.dataset.bbArg);
                else BBTag(el.dataset.bbTag, el.dataset.bbType, el.dataset.bbTarget, el.dataset.bbForm);
            }
            break;
        case 'smile-it':
            if (typeof SmileIT === 'function') SmileIT(el.dataset.smileCode, el.dataset.smileForm, el.dataset.smileTarget);
            break;
        case 'bb-gallery':
            if (typeof window.jhOpenGalleryPicker === 'function') window.jhOpenGalleryPicker(el.dataset.bbTarget);
            break;
        case 'gallery-spoiler-toggle': {
            const box = el.closest('.jh-img-spoiler');
            if (box) box.classList.toggle('is-revealed');
            break;
        }
        case 'faq-vote':
            if (typeof window.jhVoteFaq === 'function') {
                window.jhVoteFaq(el.dataset.faqId || '', el.dataset.vote || '');
            }
            break;
        case 'mpupdate':
            if (typeof mpupdate === 'function') mpupdate(el.dataset.torrentId);
            break;
        case 'copy-share-link':
            if (typeof copyShareLink === 'function') copyShareLink();
            break;
        case 'select-all':
            if (el.dataset.selectTarget && typeof selectall === 'function') selectall(el.dataset.selectTarget);
            else if (typeof el.select === 'function') el.select();
            break;
        case 'toggle-theme': {
            const root = document.documentElement;
            const current = root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
            const next = current === 'dark' ? 'light' : 'dark';
            root.setAttribute('data-bs-theme', next);
            const secure = location.protocol === 'https:' ? '; Secure' : '';
            document.cookie = `theme_mode=${next}; path=/; max-age=31536000; SameSite=Lax${secure}`;
            const isDark = next === 'dark';
            document.querySelectorAll('[data-action="toggle-theme"]').forEach((btn) => {
                btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
                const icon = btn.querySelector('i');
                if (icon) {
                    icon.classList.toggle('bi-sun-fill', isDark);
                    icon.classList.toggle('bi-moon-stars-fill', !isDark);
                }
                const lbl = btn.querySelector('[data-theme-label]');
                if (lbl) {
                    lbl.textContent = isDark ? (btn.dataset.labelLight || 'Light mode') : (btn.dataset.labelDark || 'Dark mode');
                }
            });
            break;
        }
    }
});

document.addEventListener('submit', (event) => {
    const form = event.target.closest('form');
    if (!form) return;
    if (form.dataset.action === 'login-passkey') {
        event.preventDefault();
        if (typeof loginPasskey === 'function') loginPasskey();
        return;
    }
    if (form.dataset.confirm && !form.hasAttribute('data-gallery-delete')) {
        if (jhConfirmBypass.has(form)) {
            jhConfirmBypass.delete(form);
            return;
        }
        const msg = (form.dataset.confirm || '').trim();
        if (msg !== '') {
            event.preventDefault();
            const submitter = event.submitter || null;
            window.jhConfirm(msg, { danger: true }).then((ok) => {
                if (!ok) return;
                jhConfirmBypass.add(form);
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter);
                } else {
                    form.submit();
                }
            });
        }
    }
});

document.addEventListener('change', (event) => {
    const el = event.target.closest('[data-auto-submit]');
    if (el && el.form) el.form.submit();
});

document.addEventListener('focusin', (event) => {
    const el = event.target.closest('[data-select-on-focus]');
    if (el) {
        if (el.dataset.selectTarget && typeof selectall === 'function') selectall(el.dataset.selectTarget);
        else if (typeof el.select === 'function') el.select();
    }
});

document.addEventListener('focusout', (event) => {
    if (event.target.closest('[data-action="check-username"]') && typeof checkUsername === 'function') {
        checkUsername();
    }
});

document.addEventListener('input', (event) => {
    const el = event.target.closest('[data-non-negative]');
    if (el) {
        el.value = !!el.value && Math.abs(el.value) >= 0 ? Math.abs(el.value) : '';
    }
});

/* ==========================================================================
   Instant Partial Catalog Navigation, Advanced Search, Bookmarks & Web Push
   ========================================================================== */
(function initModernFeatures() {
    const hostBase = typeof jh_host !== 'undefined' && jh_host ? String(jh_host) : '';

    async function postJsonPayload(url, payload) {
        const ajaxToken = typeof jh_a !== 'undefined' && jh_a && jh_a !== '0' ? String(jh_a) : '';
        const headers = {
            'Accept': 'application/json',
            'Content-Type': 'application/json; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
        };
        if (ajaxToken) headers['X-AJAX-Token'] = ajaxToken;
        const res = await fetch(hostBase + url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers,
            body: JSON.stringify(payload ?? {}),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            const err = new Error(data.error || `Request failed (${res.status})`);
            err.data = data;
            throw err;
        }
        return data;
    }

    // 1. Instant Partial Page Updates for /category/ and /search/
    let partialController = null;
    async function loadPartialCatalog(targetUrl, pushState = true) {
        const root = document.querySelector('[data-partial-root="catalog"]');
        if (!root) {
            location.assign(targetUrl);
            return;
        }

        if (partialController) {
            partialController.abort();
        }
        partialController = new AbortController();
        root.classList.add('is-loading');
        root.setAttribute('aria-busy', 'true');

        try {
            const res = await fetch(targetUrl, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Partial': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: partialController.signal,
            });
            const vary = (res.headers.get('Vary') || '').toLowerCase();
            if (!res.ok || !vary.includes('x-partial')) {
                location.assign(targetUrl);
                return;
            }
            const html = await res.text();
            root.innerHTML = html;

            const newTitle = res.headers.get('X-Page-Title');
            if (newTitle) document.title = newTitle;

            const parsed = new URL(targetUrl, location.origin);
            const searchMatch = parsed.pathname.match(/^\/search\/([^/]+)\//);
            const navInput = document.getElementById('searchbar');
            if (navInput && searchMatch) {
                try {
                    navInput.value = decodeURIComponent(searchMatch[1]);
                } catch {
                    navInput.value = searchMatch[1];
                }
            }

            if (pushState) {
                history.pushState({ partialCatalog: true }, '', parsed.pathname + parsed.search + parsed.hash);
            }

            const rect = root.getBoundingClientRect();
            if (rect.top < 72) {
                window.scrollTo({ top: Math.max(0, window.scrollY + rect.top - 78), behavior: 'smooth' });
            }
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            location.assign(targetUrl);
        } finally {
            root.classList.remove('is-loading');
            root.removeAttribute('aria-busy');
        }
    }

    const PARTIAL_LINK_SELECTOR = [
        '.catalog-parent-pill',
        '.catalog-filter-pill',
        '.catalog-sort-pill',
        '.torrent-sort-link',
        '.catalog-active-chip a',
        '.catalog-suggestion-link',
        '.catalog-pagination a',
    ].join(', ');

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        const root = event.target.closest('[data-partial-root="catalog"]');
        if (!root) return;

        const link = event.target.closest('a');
        if (!link || !link.matches(PARTIAL_LINK_SELECTOR)) return;
        if (window.htmx && link.closest('[hx-boost="true"]')) return;
        if (link.hasAttribute('download') || (link.target && link.target !== '_self')) return;

        const rawHref = link.getAttribute('href');
        if (!rawHref || rawHref.startsWith('#')) return;

        let target;
        try {
            target = new URL(link.href, location.origin);
        } catch {
            return;
        }
        if (target.origin !== location.origin) return;
        if (!/^\/(?:category|search)\//.test(target.pathname)) return;

        event.preventDefault();
        loadPartialCatalog(target.pathname + target.search + target.hash, true);
    });

    document.addEventListener('htmx:afterSwap', (event) => {
        const xhr = event.detail?.xhr;
        const newTitle = xhr?.getResponseHeader?.('X-Page-Title');
        if (newTitle) document.title = newTitle;
        const searchMatch = location.pathname.match(/^\/search\/([^/]+)\//);
        const navInput = document.getElementById('searchbar');
        if (navInput && searchMatch) {
            try {
                navInput.value = decodeURIComponent(searchMatch[1]);
            } catch {
                navInput.value = searchMatch[1];
            }
        }
        try {
            applyTableDensity(localStorage.getItem('jh_table_density') || 'comfortable');
        } catch {}
        if (typeof window.Timeago === 'function') {
            try { new window.Timeago('time.timeago'); } catch {}
        }
        if (typeof window.initLightbox === 'function') {
            try { window.initLightbox(); } catch {}
        }
    });

    window.addEventListener('popstate', (event) => {
        if (event.state && event.state.partialCatalog && document.querySelector('[data-partial-root="catalog"]')) {
            loadPartialCatalog(location.pathname + location.search + location.hash, false);
        }
    });

    // 2. Dynamic Advanced Search UI & Clean Form Submission
    const syncAdvancedSearchForm = (form) => {
        if (!form) return;
        const typeEl = form.querySelector('#advType');
        const sortEl = form.querySelector('#advSort');
        const orderEl = form.querySelector('#advOrder');
        const type = typeEl ? String(typeEl.value || 'all') : 'all';
        const isTorrents = type === 'torrents';

        form.querySelectorAll('[data-adv-torrent-only]').forEach((wrap) => {
            wrap.classList.toggle('d-none', !isTorrents);
            wrap.querySelectorAll('input, select, textarea').forEach((el) => {
                el.disabled = !isTorrents;
            });
        });

        if (sortEl) {
            sortEl.querySelectorAll('option[data-adv-torrent-sort]').forEach((opt) => {
                opt.hidden = !isTorrents;
                opt.disabled = !isTorrents;
            });
            sortEl.querySelectorAll('option[data-adv-sort-added]').forEach((opt) => {
                const disableAdded = type === 'faq';
                opt.hidden = disableAdded;
                opt.disabled = disableAdded;
            });
            const sel = sortEl.options[sortEl.selectedIndex];
            if (sel && sel.disabled) {
                sortEl.value = '';
            }
        }
        if (orderEl && sortEl) {
            orderEl.disabled = sortEl.value === '';
        }
    };

    const hydrateAdvancedSearchFromUrl = (form) => {
        if (!form) return;
        if (location.pathname.startsWith('/search/')) {
            const params = new URLSearchParams(location.search);
            const rawType = (params.get('type') || '').toLowerCase();
            const typeEl = form.querySelector('#advType');
            if (typeEl && rawType) {
                const normalized = rawType === 'thread' ? 'topic' : rawType;
                if ([...typeEl.options].some((o) => o.value === normalized)) {
                    typeEl.value = normalized;
                }
            }
            ['date', 'category', 'min_size', 'min_unit', 'max_size', 'max_unit', 'min_seeders', 'tag', 'sort', 'order'].forEach((name) => {
                const val = params.get(name);
                const el = form.elements.namedItem(name);
                if (el && val !== null && val !== '') {
                    el.value = val;
                }
            });
            const hideDeadEl = form.querySelector('#advHideDead');
            if (hideDeadEl) {
                const hd = params.get('hide_dead');
                hideDeadEl.checked = hd !== null && hd !== '' && hd !== '0';
            }
        }
        syncAdvancedSearchForm(form);
    };

    const initAdvForm = () => {
        const form = document.getElementById('advancedSearchForm');
        if (form) hydrateAdvancedSearchFromUrl(form);
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAdvForm);
    } else {
        initAdvForm();
    }

    document.addEventListener('change', (event) => {
        const form = event.target instanceof Element ? event.target.closest('#advancedSearchForm') : null;
        if (!form) return;
        if (event.target.id === 'advType' || event.target.id === 'advSort') {
            syncAdvancedSearchForm(form);
        }
    });

    document.addEventListener('reset', (event) => {
        const form = event.target instanceof Element ? event.target.closest('#advancedSearchForm') : null;
        if (!form) return;
        setTimeout(() => syncAdvancedSearchForm(form), 0);
    });

    document.addEventListener('click', (event) => {
        const trigger = event.target instanceof Element ? event.target.closest('[data-bs-target="#advancedsearch"]') : null;
        if (!trigger) return;
        const form = document.getElementById('advancedSearchForm');
        if (form) hydrateAdvancedSearchFromUrl(form);
    });

    document.addEventListener('submit', (event) => {
        const advForm = event.target.closest('#advancedSearchForm');
        if (!advForm) return;
        event.preventDefault();

        const fd = new FormData(advForm);
        const rawQuery = String(fd.get('query') || '').trim();
        const params = new URLSearchParams();

        const minSize = String(fd.get('min_size') || '').trim();
        const maxSize = String(fd.get('max_size') || '').trim();
        const sortVal = String(fd.get('sort') || '').trim();

        for (const [key, val] of fd.entries()) {
            const s = String(val || '').trim();
            if (key === 'query' || s === '') continue;
            if (key === 'min_unit' && minSize === '') continue;
            if (key === 'max_unit' && maxSize === '') continue;
            if (key === 'order' && sortVal === '') continue;
            params.set(key, s);
        }

        const basePath = rawQuery !== '' ? `/search/${encodeURIComponent(rawQuery)}/` : '/search/';
        const qs = params.toString();
        const target = qs ? `${basePath}?${qs}` : basePath;

        const dialog = document.getElementById('advancedsearch');
        if (dialog && dialog.open && typeof dialog.close === 'function') {
            dialog.close();
        }
        location.assign(target);
    });

    // 3. Torrent Bookmarks Toggle
    document.addEventListener('click', async (event) => {
        const btn = event.target.closest('[data-bookmark-toggle]');
        if (!btn || btn.disabled) return;
        const torrentId = Number(btn.dataset.bookmarkToggle || 0);
        if (torrentId <= 0) return;

        btn.disabled = true;
        try {
            const data = await postJsonPayload('/torrent/bookmark/', { torrent_id: torrentId });
            if (!data.ok) return;

            if (btn.dataset.bookmarkRemoveRow === '1' && !data.bookmarked) {
                btn.closest('[data-bookmark-row]')?.remove();
                return;
            }

            const active = !!data.bookmarked;
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            btn.classList.toggle('is-active', active);
            btn.classList.toggle('theme-primary', active);
            btn.classList.toggle('theme-secondary', !active);

            const icon = btn.querySelector('i');
            if (icon) {
                icon.classList.toggle('bi-bookmark-check-fill', active);
                icon.classList.toggle('bi-bookmark-plus', !active);
            }
            const label = btn.querySelector('[data-bookmark-label]');
            if (label) {
                label.textContent = active
                    ? jhT('bookmark.saved', 'Bookmarked')
                    : jhT('bookmark.removed', 'Bookmark');
            }
            const badge = btn.querySelector('[data-bookmark-count]');
            if (badge && typeof data.count === 'number') {
                badge.textContent = String(data.count);
                badge.hidden = data.count <= 0;
            }
        } catch {
            if (typeof pinfo === 'function') pinfo(2);
        } finally {
            btn.disabled = false;
        }
    });

    // 4. Save Search & Delete Saved Search
    document.addEventListener('click', async (event) => {
        const saveBtn = event.target.closest('[data-save-search]');
        if (saveBtn) {
            if (saveBtn.disabled) return;
            let payload = {};
            try {
                payload = JSON.parse(saveBtn.dataset.saveSearch || '{}');
            } catch {
                return;
            }
            saveBtn.disabled = true;
            try {
                const res = await postJsonPayload('/saved-searches/save/', payload);
                if (res.ok) {
                    const span = saveBtn.querySelector('span');
                    if (span) {
                        span.textContent = res.duplicate
                            ? jhT('saved.search.exists', 'Already saved')
                            : jhT('saved.search.added', 'Saved');
                    }
                    saveBtn.classList.remove('theme-primary');
                    saveBtn.classList.add('theme-success');
                }
            } catch {
                saveBtn.disabled = false;
                if (typeof pinfo === 'function') pinfo(2);
            }
            return;
        }

        const delBtn = event.target.closest('[data-delete-saved-search]');
        if (delBtn && !delBtn.disabled) {
            const id = Number(delBtn.dataset.deleteSavedSearch || 0);
            if (id <= 0) return;
            delBtn.disabled = true;
            try {
                const res = await postJsonPayload(`/saved-searches/${id}/delete/`, {});
                if (res.ok) {
                    const row = delBtn.closest('[data-saved-search-row]');
                    const list = row?.parentElement;
                    row?.remove();
                    if (list && list.children.length === 0) {
                        location.reload();
                    }
                } else {
                    delBtn.disabled = false;
                }
            } catch {
                delBtn.disabled = false;
                if (typeof pinfo === 'function') pinfo(2);
            }
        }
    });

    // 5. PWA Service Worker & Web Push Management
    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const raw = atob(base64);
        const output = new Uint8Array(raw.length);
        for (let i = 0; i < raw.length; i++) {
            output[i] = raw.charCodeAt(i);
        }
        return output;
    }

    let swRegPromise = null;
    if ('serviceWorker' in navigator) {
        swRegPromise = navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => null);
    }

    async function initPushPanel() {
        const panel = document.getElementById('push-settings-panel');
        if (!panel || panel.dataset.pushEnabled !== '1') return;

        const toggleBtn = panel.querySelector('[data-push-toggle]');
        const testBtn = panel.querySelector('[data-push-test]');
        const statusEl = panel.querySelector('[data-push-status]');
        if (!toggleBtn) return;

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            toggleBtn.disabled = true;
            if (statusEl) statusEl.textContent = jhT('push.unsupported', 'Push notifications are not supported by this browser.');
            return;
        }

        const registered = await swRegPromise;
        const reg = registered ? await navigator.serviceWorker.ready : null;
        if (!reg) return;

        async function syncPushUi() {
            const sub = await reg.pushManager.getSubscription();
            const isSub = !!sub;
            toggleBtn.classList.toggle('theme-danger', isSub);
            toggleBtn.classList.toggle('theme-primary', !isSub);
            toggleBtn.innerHTML = isSub
                ? `<i class="bi bi-bell-slash-fill me-1" aria-hidden="true"></i>${jhTE('push.disable.btn', 'Disable push notifications')}`
                : `<i class="bi bi-bell-fill me-1" aria-hidden="true"></i>${jhTE('push.enable.btn', 'Enable push notifications')}`;
            if (testBtn) testBtn.hidden = !isSub && Number(panel.dataset.pushCount || 0) < 1;
            return sub;
        }

        await syncPushUi();

        toggleBtn.addEventListener('click', async () => {
            toggleBtn.disabled = true;
            try {
                const existing = await reg.pushManager.getSubscription();
                if (existing) {
                    const endpoint = existing.endpoint;
                    await existing.unsubscribe();
                    await postJsonPayload('/push/unsubscribe/', { endpoint });
                    if (statusEl) statusEl.textContent = jhT('push.disabled', 'Push notifications disabled on this device.');
                } else {
                    const perm = await Notification.requestPermission();
                    if (perm !== 'granted') {
                        if (statusEl) statusEl.textContent = jhT('push.denied', 'Notification permission was denied.');
                        return;
                    }
                    const publicKey = panel.dataset.pushKey || '';
                    const sub = await reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: urlBase64ToUint8Array(publicKey),
                    });
                    await postJsonPayload('/push/subscribe/', sub.toJSON());
                    if (statusEl) statusEl.textContent = jhT('push.enabled', 'Push notifications enabled on this device.');
                }
                await syncPushUi();
            } catch (err) {
                const msg = (err && err.message) ? String(err.message) : '';
                if (statusEl) {
                    statusEl.textContent = /push service error/i.test(msg)
                        ? 'Registration failed - push service error (check browser push setting in Brave/Chrome, avoid Incognito, ensure trusted HTTPS cert and FCM/AutoPush network access).'
                        : (msg || jhT('request.failed', 'Request failed'));
                }
            } finally {
                toggleBtn.disabled = false;
            }
        });

        testBtn?.addEventListener('click', async () => {
            testBtn.disabled = true;
            try {
                const res = await postJsonPayload('/push/test/', {});
                if (statusEl) {
                    statusEl.textContent = res.ok
                        ? jhT('push.test.sent', 'Test notification sent.')
                        : jhT('push.test.none', 'No active push subscription could be reached.');
                }
            } catch {
                if (statusEl) statusEl.textContent = jhT('request.failed', 'Request failed');
            } finally {
                testBtn.disabled = false;
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPushPanel);
    } else {
        initPushPanel();
    }

    // 6. Modern Messenger (/messages/ & /messages/{user}/)
    function initMessenger() {
        document.querySelectorAll('[data-chat-filter]').forEach((filterInput) => {
            filterInput.addEventListener('input', () => {
                const term = filterInput.value.trim().toLowerCase();
                const container = filterInput.closest('.msg-inbox-card, .msg-sidebar');
                if (!container) return;
                container.querySelectorAll('.msg-inbox-item').forEach((item) => {
                    const user = (item.dataset.chatUser || item.textContent || '').toLowerCase();
                    item.hidden = term !== '' && !user.includes(term);
                });
            });
        });

        const shell = document.querySelector('[data-chat-app]');
        if (!shell) return;

        const stream = document.getElementById('msgStream');
        const list = document.getElementById('msgList');
        const form = document.getElementById('chatComposerForm');
        const textarea = document.getElementById('msgbox');
        const sendBtn = document.getElementById('msgSendBtn');
        const charCount = document.getElementById('msgCharCount');
        const errorBox = document.getElementById('msgComposerError');
        const loadOlderBtn = shell.querySelector('[data-chat-load-older]');
        const loadMoreWrap = document.getElementById('msgLoadMoreWrap');

        const threadUrl = shell.dataset.threadUrl || location.pathname;
        const csrfKey = shell.dataset.csrfKey || 'chat_csrf';
        let csrfToken = shell.dataset.csrfToken || '';
        let oldestId = Number(shell.dataset.oldestId || 0);
        let newestId = Number(shell.dataset.newestId || 0);

        if (stream) {
            stream.scrollTop = stream.scrollHeight;
        }

        function sanitizeHtml(html) {
            if (typeof DOMPurify !== 'undefined' && typeof DOMPurify.sanitize === 'function') {
                return DOMPurify.sanitize(String(html || ''));
            }
            return String(html || '');
        }

        function buildMessageNode(m) {
            const article = document.createElement('article');
            article.className = 'msg-row' + (m.mine ? ' msg-row--mine' : '') + (m.grouped ? ' msg-row--grouped' : '');
            article.dataset.msgId = String(m.id);
            article.dataset.dateKey = String(m.dateKey || '');

            if (!m.mine) {
                const img = document.createElement('img');
                img.src = String(m.avatar || '');
                img.className = 'msg-bubble-avatar';
                img.alt = '';
                img.width = 34;
                img.height = 34;
                img.loading = 'lazy';
                img.decoding = 'async';
                article.appendChild(img);
            }

            const col = document.createElement('div');
            col.className = 'msg-bubble-col';

            const bubble = document.createElement('div');
            bubble.className = 'msg-bubble';
            const textDiv = document.createElement('div');
            textDiv.className = 'msg-bubble-text';
            textDiv.innerHTML = sanitizeHtml(m.html);
            bubble.appendChild(textDiv);

            const meta = document.createElement('div');
            meta.className = 'msg-meta';
            meta.title = String(m.added || '');
            const clockSpan = document.createElement('span');
            clockSpan.textContent = String(m.clock || '');
            meta.appendChild(clockSpan);

            col.appendChild(bubble);
            col.appendChild(meta);
            article.appendChild(col);
            return article;
        }

        function buildDateSep(dateKey, dateLabel) {
            const sep = document.createElement('div');
            sep.className = 'msg-date-sep';
            sep.dataset.dateKey = String(dateKey || '');
            const span = document.createElement('span');
            span.textContent = String(dateLabel || dateKey || '');
            sep.appendChild(span);
            return sep;
        }

        function appendMessages(items) {
            if (!list || !items || !items.length) return false;
            document.getElementById('msgEmptyNotice')?.remove();

            let appended = false;
            for (const m of items) {
                const id = Number(m.id || 0);
                if (id <= 0 || list.querySelector(`[data-msg-id="${id}"]`)) continue;

                const lastRow = list.querySelector('.msg-row:last-of-type');
                const lastDateKey = lastRow ? (lastRow.dataset.dateKey || '') : '';
                if (m.dateKey && m.dateKey !== lastDateKey) {
                    list.appendChild(buildDateSep(m.dateKey, m.dateLabel));
                }

                list.appendChild(buildMessageNode(m));
                if (id > newestId) newestId = id;
                if (oldestId === 0 || id < oldestId) oldestId = id;
                appended = true;
            }
            return appended;
        }

        if (textarea) {
            const syncTextarea = () => {
                textarea.style.height = 'auto';
                textarea.style.height = Math.min(textarea.scrollHeight, 120) + 'px';
                if (charCount) charCount.textContent = `${textarea.value.length} / 300`;
            };
            textarea.addEventListener('input', syncTextarea);
            textarea.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    form?.requestSubmit();
                }
            });
            syncTextarea();
        }

        if (form && textarea) {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (sendBtn && sendBtn.disabled) return;

                const msgText = textarea.value.trim();
                if (msgText.length < 2 || msgText.length > 300) {
                    if (errorBox) {
                        errorBox.textContent = jhT('chat.empty.msg', 'Message must be between 2 and 300 characters.');
                        errorBox.hidden = false;
                    }
                    return;
                }
                if (errorBox) errorBox.hidden = true;
                if (sendBtn) sendBtn.disabled = true;

                try {
                    const body = { msg: msgText };
                    body[csrfKey] = csrfToken;

                    const res = await fetch(threadUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json; charset=UTF-8',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-Token': csrfToken,
                        },
                        body: JSON.stringify(body),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || !data.ok || !data.message) {
                        throw new Error(data.error || jhT('chat.send.failed', 'Failed to send your message. Please try again.'));
                    }

                    if (data.csrfToken) {
                        csrfToken = String(data.csrfToken);
                        const tokenInput = form.querySelector(`input[name="${csrfKey}"]`);
                        if (tokenInput) tokenInput.value = csrfToken;
                    }

                    appendMessages([data.message]);
                    textarea.value = '';
                    textarea.style.height = 'auto';
                    if (charCount) charCount.textContent = '0 / 300';
                    if (stream) stream.scrollTop = stream.scrollHeight;
                } catch (err) {
                    if (errorBox) {
                        errorBox.textContent = (err && err.message) ? err.message : jhT('chat.send.failed', 'Failed to send your message.');
                        errorBox.hidden = false;
                    }
                } finally {
                    if (sendBtn) sendBtn.disabled = false;
                }
            });
        }

        if (loadOlderBtn && list) {
            loadOlderBtn.addEventListener('click', async () => {
                if (loadOlderBtn.disabled || oldestId <= 0) return;
                loadOlderBtn.disabled = true;
                const labelEl = loadOlderBtn.querySelector('span');
                if (labelEl) labelEl.textContent = jhT('chat.loading', 'Loading...');

                try {
                    const sep = threadUrl.includes('?') ? '&' : '?';
                    const res = await fetch(`${threadUrl}${sep}before=${oldestId}&format=json`, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.ok && Array.isArray(data.messages)) {
                        const prevHeight = stream ? stream.scrollHeight : 0;
                        const frag = document.createDocumentFragment();
                        let lastDate = '';
                        for (const m of data.messages) {
                            const id = Number(m.id || 0);
                            if (id <= 0 || list.querySelector(`[data-msg-id="${id}"]`)) continue;
                            if (m.dateKey && m.dateKey !== lastDate) {
                                const existingSep = list.querySelector(`.msg-date-sep[data-date-key="${m.dateKey}"]`);
                                if (existingSep) existingSep.remove();
                                frag.appendChild(buildDateSep(m.dateKey, m.dateLabel));
                                lastDate = m.dateKey;
                            }
                            frag.appendChild(buildMessageNode(m));
                            if (id < oldestId) oldestId = id;
                        }
                        list.prepend(frag);
                        if (stream) stream.scrollTop += (stream.scrollHeight - prevHeight);
                        if (!data.hasMore) {
                            loadMoreWrap?.remove();
                        }
                    }
                } finally {
                    if (loadOlderBtn.isConnected) {
                        loadOlderBtn.disabled = false;
                        if (labelEl) labelEl.textContent = jhT('chat.load.older', 'Load older messages');
                    }
                }
            });
        }

        // Lightweight visibility-aware polling (12s) for new incoming messages
        let pollInFlight = false;
        setInterval(async () => {
            if (document.visibilityState !== 'visible' || pollInFlight || newestId <= 0) return;
            pollInFlight = true;
            try {
                const sep = threadUrl.includes('?') ? '&' : '?';
                const res = await fetch(`${threadUrl}${sep}after=${newestId}&format=json`, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data.ok && Array.isArray(data.messages) && data.messages.length > 0) {
                    const nearBottom = stream ? (stream.scrollHeight - stream.scrollTop - stream.clientHeight < 90) : false;
                    if (appendMessages(data.messages) && stream && nearBottom) {
                        stream.scrollTop = stream.scrollHeight;
                    }
                }
            } catch {
            } finally {
                pollInFlight = false;
            }
        }, 12000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMessenger);
    } else {
        initMessenger();
    }
})();

/* ==========================================================================
   Global UI Polish: Toasts, Ctrl+K Command Palette, Table Density, Copy
   ========================================================================== */
(function () {
    window.jhToast = function (message, variant) {
        const container = document.getElementById('jhToastContainer');
        if (!container || !message) return;
        const el = document.createElement('div');
        el.className = 'jh-toast' + (variant ? ' jh-toast--' + variant : '');
        el.setAttribute('role', 'status');
        el.textContent = message;
        container.appendChild(el);
        setTimeout(() => {
            el.style.opacity = '0';
            el.style.transition = 'opacity .2s ease';
            setTimeout(() => el.remove(), 220);
        }, 2800);
    };

    function applyTableDensity(mode) {
        const compact = mode === 'compact';
        document.querySelectorAll('.torrent-table-card').forEach((card) => {
            card.classList.toggle('torrent-table-card--compact', compact);
        });
        document.querySelectorAll('[data-table-density-toggle]').forEach((btn) => {
            btn.setAttribute('aria-pressed', compact ? 'true' : 'false');
            const label = btn.querySelector('[data-density-label]');
            if (label) label.textContent = compact ? 'Comfortable view' : 'Compact view';
        });
    }

    function openCommandPalette() {
        const dlg = document.getElementById('commandPaletteModal');
        if (!dlg || typeof window.bootstrap === 'undefined') return;
        const inst = window.bootstrap.Dialog.getOrCreateInstance(dlg);
        inst.show();
        const input = document.getElementById('cmdPaletteInput');
        if (input) {
            setTimeout(() => { input.focus(); input.select(); }, 40);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        try {
            applyTableDensity(localStorage.getItem('jh_table_density') || 'comfortable');
        } catch {}

        const cmdInput = document.getElementById('cmdPaletteInput');
        const cmdList = document.getElementById('cmdPaletteList');
        if (cmdInput && cmdList) {
            const cmdLinks = Array.from(cmdList.querySelectorAll('a'));
            const cmdItems = cmdLinks.map((el, idx) => ({ idx, el, text: (el.textContent || '').trim() }));
            const cmdFuse = (typeof window.Fuse === 'function')
                ? new window.Fuse(cmdItems, { keys: ['text'], threshold: 0.38, ignoreLocation: true })
                : null;
            cmdInput.addEventListener('input', () => {
                const q = cmdInput.value.trim();
                if (!q) {
                    cmdLinks.forEach((a) => a.classList.remove('d-none'));
                    return;
                }
                if (cmdFuse) {
                    const matched = new Set(cmdFuse.search(q).map((r) => r.item.idx));
                    cmdLinks.forEach((a, idx) => a.classList.toggle('d-none', !matched.has(idx)));
                } else {
                    const ql = q.toLowerCase();
                    cmdLinks.forEach((a) => {
                        const txt = (a.textContent || '').toLowerCase();
                        a.classList.toggle('d-none', !txt.includes(ql));
                    });
                }
            });
            cmdInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    const first = cmdList.querySelector('a:not(.d-none)');
                    if (first) {
                        e.preventDefault();
                        window.location.href = first.getAttribute('href');
                    }
                }
            });
        }
    });

    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            openCommandPalette();
            return;
        }
        if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const tag = (document.activeElement?.tagName || '').toLowerCase();
            if (tag !== 'input' && tag !== 'textarea' && tag !== 'select' && !document.activeElement?.isContentEditable) {
                const sb = document.getElementById('searchbar');
                if (sb) {
                    e.preventDefault();
                    sb.focus();
                }
            }
            return;
        }
        if (e.key === '?' && !e.ctrlKey && !e.metaKey && !e.altKey && !e.isComposing) {
            const tag = (document.activeElement?.tagName || '').toLowerCase();
            if (tag !== 'input' && tag !== 'textarea' && tag !== 'select' && !document.activeElement?.isContentEditable) {
                const el = document.getElementById('shortcutsModal');
                if (el && window.bootstrap?.Dialog) {
                    e.preventDefault();
                    const inst = bootstrap.Dialog.getOrCreateInstance(el);
                    if (el.open) inst.hide();
                    else inst.show();
                }
            }
        }
    });

    document.addEventListener('click', async (e) => {
        const densityBtn = e.target.closest('[data-table-density-toggle]');
        if (densityBtn) {
            let next = 'compact';
            try {
                next = localStorage.getItem('jh_table_density') === 'compact' ? 'comfortable' : 'compact';
                localStorage.setItem('jh_table_density', next);
            } catch {}
            applyTableDensity(next);
            window.jhToast(next === 'compact' ? 'Compact table view enabled' : 'Comfortable table view enabled', 'info');
            return;
        }

        const copyBtn = e.target.closest('[data-copy-text]');
        if (copyBtn && navigator.clipboard) {
            try {
                await navigator.clipboard.writeText(copyBtn.getAttribute('data-copy-text') || '');
                window.jhToast('Copied to clipboard', 'success');
            } catch {}
            return;
        }

        const copyTargetBtn = e.target.closest('[data-copy-target]');
        if (copyTargetBtn && navigator.clipboard) {
            const targetEl = document.querySelector(copyTargetBtn.getAttribute('data-copy-target') || '');
            if (targetEl) {
                const text = 'value' in targetEl ? String(targetEl.value) : (targetEl.textContent || '').trim();
                try {
                    await navigator.clipboard.writeText(text);
                    window.jhToast('Copied to clipboard', 'success');
                } catch {}
            }
            return;
        }

        const bmBtn = e.target.closest('[data-bookmark-toggle]');
        if (bmBtn) {
            setTimeout(() => {
                const active = bmBtn.classList.contains('is-active');
                window.jhToast(active ? 'Added to bookmarks' : 'Removed from bookmarks', 'success');
            }, 350);
        }
    });

    function insertTextAtCursor(textarea, snippet) {
        if (!textarea) return;
        const start = textarea.selectionStart ?? textarea.value.length;
        const end = textarea.selectionEnd ?? textarea.value.length;
        textarea.value = textarea.value.slice(0, start) + snippet + textarea.value.slice(end);
        const pos = start + snippet.length;
        textarea.selectionStart = textarea.selectionEnd = pos;
        textarea.focus();
    }

    function ensureGalleryPickerModal() {
        let modalEl = document.getElementById('jhGalleryPickerModal');
        if (modalEl) return modalEl;

        modalEl = document.createElement('dialog');
        modalEl.className = 'dialog dialog-lg dialog-scrollable';
        modalEl.id = 'jhGalleryPickerModal';
        modalEl.setAttribute('aria-labelledby', 'jhGalleryPickerTitle');
        modalEl.innerHTML = `
            <div class="bg-1">
                <div class="dialog-header">
                    <h5 class="dialog-title" id="jhGalleryPickerTitle"><i class="bi bi-images me-2"></i>Insert from My Gallery</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
                </div>
                <div class="dialog-body">
                    <div class="row g-2 mb-3 align-items-center">
                        <div class="col-md-5">
                            <input type="search" class="form-control form-control-sm" id="jhGpSearch" placeholder="Search title or filename...">
                        </div>
                        <div class="col-md-4">
                            <select class="form-control form-control-sm" id="jhGpAlbum">
                                <option value="">All Albums</option>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-center gap-2">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="jhGpSpoiler">
                                <label class="form-check-label small" for="jhGpSpoiler">Spoiler</label>
                            </div>
                            <label class="btn-solid theme-primary btn-sm ms-auto mb-0">
                                <i class="bi bi-upload me-1"></i>Upload
                                <input type="file" id="jhGpUpload" accept="image/jpeg,image/png,image/gif,image/webp,image/avif" class="d-none">
                            </label>
                        </div>
                    </div>
                    <div id="jhGpGrid" class="jh-gallery-picker-grid"></div>
                    <div id="jhGpStatus" class="small text-muted mt-2"></div>
                </div>
            </div>
        `;
        document.body.appendChild(modalEl);

        const searchEl = modalEl.querySelector('#jhGpSearch');
        const albumEl = modalEl.querySelector('#jhGpAlbum');
        const uploadEl = modalEl.querySelector('#jhGpUpload');

        const loadPicker = async () => {
            const grid = modalEl.querySelector('#jhGpGrid');
            const status = modalEl.querySelector('#jhGpStatus');
            grid.innerHTML = '<div class="text-muted small p-3">Loading...</div>';
            try {
                const params = new URLSearchParams({
                    q: searchEl.value.trim(),
                    album_id: albumEl.value,
                    per_page: '24',
                });
                const res = await fetch('/gallery/api/list/?' + params.toString(), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                const json = await res.json();
                if (!json.success) {
                    grid.innerHTML = '';
                    const errEl = document.createElement('div');
                    errEl.className = 'text-danger small p-2';
                    errEl.textContent = String(json.message || 'Failed to load gallery.');
                    grid.appendChild(errEl);
                    return;
                }
                const data = json.data || {};
                if (albumEl.options.length <= 1 && Array.isArray(data.albums)) {
                    data.albums.forEach((a) => {
                        const opt = document.createElement('option');
                        opt.value = String(a.id);
                        opt.textContent = a.name;
                        albumEl.appendChild(opt);
                    });
                }
                const items = data.items || [];
                if (items.length === 0) {
                    grid.innerHTML = '<div class="text-muted small p-3">No images found.</div>';
                    status.textContent = '';
                    return;
                }
                grid.innerHTML = '';
                items.forEach((img) => {
                    const card = document.createElement('div');
                    card.className = 'jh-gallery-picker-item bg-2';
                    const label = String(img.title || img.original_name || img.filename || '');
                    card.title = String(img.title || img.filename || '');
                    const thumbEl = document.createElement('img');
                    const rawThumb = String(img.thumb_url || '');
                    if (rawThumb.startsWith('/') && !rawThumb.startsWith('//')) {
                        thumbEl.setAttribute('src', rawThumb);
                    }
                    thumbEl.setAttribute('alt', '');
                    const capEl = document.createElement('div');
                    capEl.className = 'p-1 small text-truncate';
                    capEl.textContent = label;
                    card.appendChild(thumbEl);
                    card.appendChild(capEl);
                    card.addEventListener('click', () => {
                        const targetId = modalEl.dataset.targetId || '';
                        const textarea = document.getElementById(targetId);
                        const spoiler = modalEl.querySelector('#jhGpSpoiler').checked;
                        const code = spoiler ? `[image=${img.filename}|spoiler]` : `[image=${img.filename}]`;
                        insertTextAtCursor(textarea, code);
                        if (window.bootstrap?.Dialog) {
                            window.bootstrap.Dialog.getOrCreateInstance(modalEl).hide();
                        } else if (typeof modalEl.close === 'function') {
                            modalEl.close();
                        }
                    });
                    grid.appendChild(card);
                });
                status.textContent = `Showing ${items.length} of ${data.total || items.length} image(s). Click any image to insert.`;
            } catch {
                grid.innerHTML = '<div class="text-danger small p-2">Error loading gallery.</div>';
            }
        };

        let debounceTimer = null;
        searchEl.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(loadPicker, 250);
        });
        albumEl.addEventListener('change', loadPicker);

        uploadEl.addEventListener('change', async () => {
            const file = uploadEl.files?.[0];
            if (!file) return;
            const status = modalEl.querySelector('#jhGpStatus');
            status.textContent = 'Uploading...';
            const fd = new FormData();
            fd.append('image', file);
            if (albumEl.value) fd.append('album_id', albumEl.value);
            if (modalEl.querySelector('#jhGpSpoiler').checked) fd.append('is_spoiler', '1');
            const ajaxToken = typeof jh_a !== 'undefined' && jh_a && jh_a !== '0' ? String(jh_a) : '';
            const headers = { 'X-Requested-With': 'XMLHttpRequest' };
            if (ajaxToken) headers['X-AJAX-Token'] = ajaxToken;
            try {
                const res = await fetch('/gallery/api/upload/', {
                    method: 'POST',
                    headers,
                    body: fd,
                });
                const json = await res.json();
                if (json.success) {
                    window.jhToast(json.data?.message || 'Uploaded', 'success');
                    await loadPicker();
                } else {
                    window.jhToast(json.message || 'Upload failed', 'danger');
                }
            } catch {
                window.jhToast('Upload failed', 'danger');
            } finally {
                uploadEl.value = '';
            }
        });

        modalEl._loadPicker = loadPicker;
        return modalEl;
    }

    window.jhOpenGalleryPicker = function (targetId) {
        const modalEl = ensureGalleryPickerModal();
        modalEl.dataset.targetId = targetId || '';
        if (window.bootstrap?.Dialog) {
            window.bootstrap.Dialog.getOrCreateInstance(modalEl).show();
        } else if (typeof modalEl.showModal === 'function') {
            modalEl.showModal();
        }
        if (typeof modalEl._loadPicker === 'function') modalEl._loadPicker();
    };

    window.jhVoteFaq = async function (faqId, direction, reason = '') {
        if (!faqId || !['up', 'down'].includes(direction)) return;
        if (typeof authuser === 'function' && !await authuser()) {
            if (typeof pinfo === 'function') pinfo(0);
            return;
        }
        try {
            const payload = { id: faqId, v: direction };
            if (typeof reason === 'string' && reason.trim() !== '') {
                payload.reason = reason.trim();
            }
            const data = await postJSON(`${jh_host}/vote/faq/`, payload);
            if (data?.status !== '1') {
                window.jhToast?.(data?.message || 'Unable to record vote.', 'danger');
                return;
            }
            const upBtn = document.getElementById('faqVoteUpBtn');
            const downBtn = document.getElementById('faqVoteDownBtn');
            const upCount = document.getElementById('faqVoteUpCount');
            const downCount = document.getElementById('faqVoteDownCount');
            const scoreEl = document.getElementById('faqVoteScore');
            const fbBox = document.getElementById('faqDownvoteFeedback');
            if (upCount) upCount.textContent = String(data.up ?? 0);
            if (downCount) downCount.textContent = String(data.down ?? 0);
            if (scoreEl) {
                const s = Number(data.score ?? 0);
                scoreEl.textContent = String(s);
                scoreEl.classList.toggle('fg-success', s > 0);
                scoreEl.classList.toggle('fg-danger', s < 0);
            }
            if (upBtn) {
                const active = data.user_vote === 1;
                upBtn.className = `${active ? 'btn-solid' : 'btn-outline'} theme-success btn-sm`;
                upBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
            }
            if (downBtn) {
                const active = data.user_vote === -1;
                downBtn.className = `${active ? 'btn-solid' : 'btn-outline'} theme-danger btn-sm`;
                downBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
            }
            if (fbBox) {
                const showFb = data.user_vote === -1 && !reason;
                fbBox.classList.toggle('d-none', !showFb);
            }
            if (reason) {
                window.jhToast?.('Thanks for your feedback.', 'success');
            }
        } catch {
            window.jhToast?.('Unable to record vote.', 'danger');
        }
    };

    document.addEventListener('click', function (event) {
        const submit = event.target instanceof Element ? event.target.closest('#faqDownvoteSubmit') : null;
        if (!submit) return;
        const faqId = submit.getAttribute('data-faq-id') || '';
        const input = document.getElementById('faqDownvoteReason');
        const reason = input instanceof HTMLInputElement ? input.value.trim() : '';
        if (!faqId || !reason) return;
        window.jhVoteFaq(faqId, 'down', reason);
    });

    let faqSearchTimer = null;
    let faqFuse = null;
    let faqFuseCount = 0;
    document.addEventListener('input', function (event) {
        if (!(event.target instanceof HTMLInputElement) || event.target.id !== 'faqFilterInput') return;
        const q = event.target.value.trim().toLowerCase();
        const allFaqItems = Array.from(document.querySelectorAll('.faq-item'));
        let matchedFaqSet = null;
        if (q && typeof window.Fuse === 'function') {
            if (!faqFuse || faqFuseCount !== allFaqItems.length) {
                faqFuseCount = allFaqItems.length;
                faqFuse = new window.Fuse(
                    allFaqItems.map((el) => ({ el, title: el.getAttribute('data-faq-title') || (el.textContent || '').trim() })),
                    { keys: ['title'], threshold: 0.38, ignoreLocation: true }
                );
            }
            matchedFaqSet = new Set(faqFuse.search(q).map((r) => r.item.el));
        }
        let anyVisible = false;
        document.querySelectorAll('.faq-category-card').forEach(function (card) {
            let cardVisible = 0;
            card.querySelectorAll('.faq-item').forEach(function (item) {
                const title = item.getAttribute('data-faq-title') || '';
                const show = !q || (matchedFaqSet ? matchedFaqSet.has(item) : title.includes(q));
                item.classList.toggle('d-none', !show);
                if (show) cardVisible++;
            });
            card.classList.toggle('d-none', cardVisible === 0);
            if (cardVisible > 0) anyVisible = true;
        });
        document.getElementById('faqNoMatches')?.classList.toggle('d-none', anyVisible);

        const liveBox = document.getElementById('faqLiveResults');
        if (!liveBox) return;
        clearTimeout(faqSearchTimer);
        if (q.length < 2) {
            liveBox.innerHTML = '';
            liveBox.classList.add('d-none');
            return;
        }
        faqSearchTimer = setTimeout(async function () {
            try {
                const res = await fetch(`${jh_host}/faq/search/?q=${encodeURIComponent(q)}`, {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                });
                if (!res.ok) return;
                const payload = await res.json();
                const items = Array.isArray(payload?.items) ? payload.items : [];
                liveBox.innerHTML = '';
                if (!items.length) {
                    liveBox.classList.add('d-none');
                    return;
                }
                items.forEach(function (row) {
                    const a = document.createElement('a');
                    a.href = `/faq/show/${Number(row.id) || 0}/`;
                    a.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2 py-2';
                    const left = document.createElement('span');
                    left.className = 'text-truncate';
                    left.textContent = String(row.title || '');
                    const badge = document.createElement('span');
                    badge.className = 'badge badge-subtle theme-secondary flex-shrink-0';
                    badge.textContent = String(row.category_title || '');
                    a.append(left, badge);
                    liveBox.append(a);
                });
                liveBox.classList.remove('d-none');
            } catch {
                liveBox.classList.add('d-none');
            }
        }, 200);
    });

    function initTorrentHealthCharts() {
        document.querySelectorAll('#torrentHealthChart[data-health-series]').forEach(function (el) {
            if (el.dataset.rendered === '1') return;
            let series;
            try {
                series = JSON.parse(el.dataset.healthSeries || '{}');
            } catch {
                return;
            }
            const ts = Array.isArray(series?.timestamps) ? series.timestamps : [];
            const seeders = Array.isArray(series?.seeders) ? series.seeders : [];
            const leechers = Array.isArray(series?.leechers) ? series.leechers : [];
            if (ts.length < 2) return;
            el.dataset.rendered = '1';

            if (typeof window.uPlot === 'function') {
                new window.uPlot({
                    width: Math.min(el.clientWidth || 560, 640),
                    height: 180,
                    series: [
                        {},
                        { label: 'Seeders', stroke: '#198754', width: 2 },
                        { label: 'Leechers', stroke: '#dc3545', width: 2 },
                    ],
                }, [ts, seeders, leechers], el);
                return;
            }

            // Lightweight CSP-safe SVG fallback when uPlot is not bundled
            const W = 600, H = 160, pad = 24;
            const maxY = Math.max(1, ...seeders, ...leechers);
            const xStep = (W - pad * 2) / Math.max(1, ts.length - 1);
            const toPts = (arr) => arr.map((v, i) => {
                const x = (pad + i * xStep).toFixed(1);
                const y = (H - pad - (Math.max(0, Number(v) || 0) / maxY) * (H - pad * 2)).toFixed(1);
                return `${x},${y}`;
            }).join(' ');
            const ns = 'http://www.w3.org/2000/svg';
            const svg = document.createElementNS(ns, 'svg');
            svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
            svg.setAttribute('class', 'w-100 rounded border bg-1');
            svg.setAttribute('role', 'img');
            svg.setAttribute('aria-label', 'Peer health history: seeders in green, leechers in red');
            const makeLine = (pts, stroke) => {
                const pl = document.createElementNS(ns, 'polyline');
                pl.setAttribute('fill', 'none');
                pl.setAttribute('stroke', stroke);
                pl.setAttribute('stroke-width', '2');
                pl.setAttribute('points', pts);
                return pl;
            };
            svg.append(makeLine(toPts(seeders), '#198754'), makeLine(toPts(leechers), '#dc3545'));
            const legend = document.createElement('div');
            legend.className = 'd-flex gap-3 small fg-2 mt-1';
            legend.innerHTML = '<span><span class="badge theme-success me-1">&nbsp;</span>Seeders</span><span><span class="badge theme-danger me-1">&nbsp;</span>Leechers</span>';
            el.innerHTML = '';
            el.append(svg, legend);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initTorrentHealthCharts, { once: true });
    } else {
        initTorrentHealthCharts();
    }

    // --- Helper: memoized lazy script loader (CSP-nonce aware) ---
    const jhLoadedScripts = new Map();
    window.jhLoadScript = function jhLoadScript(url) {
        if (jhLoadedScripts.has(url)) return jhLoadedScripts.get(url);
        const p = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = url;
            s.defer = true;
            if (typeof jh_csp_nonce === 'string' && jh_csp_nonce) {
                s.nonce = jh_csp_nonce;
                s.setAttribute('nonce', jh_csp_nonce);
            }
            s.onload = () => resolve(true);
            s.onerror = () => reject(new Error('Failed to load ' + url));
            document.head.appendChild(s);
        });
        jhLoadedScripts.set(url, p);
        return p;
    };

    // --- Helper: morphdom HTML patch with safe fallback ---
    function jhPatchHtml(target, html) {
        if (!target) return;
        const next = String(html ?? '');
        if (typeof window.morphdom === 'function') {
            const clone = target.cloneNode(false);
            clone.innerHTML = next;
            window.morphdom(target, clone, { childrenOnly: true });
            return;
        }
        window.jhLoadScript('/static/js/morphdom.min.js').catch(() => {});
        target.innerHTML = next;
    }

    // --- F4: Toggle follow user ---
    document.addEventListener('click', async function (event) {
        const btn = event.target instanceof Element ? event.target.closest('[data-action="toggle-follow"]') : null;
        if (!btn || btn.disabled) return;
        const username = (btn.dataset.username || '').trim();
        const uid = Number(btn.dataset.userId || 0);
        if (!username) return;
        if (typeof authuser === 'function' && !await authuser()) {
            if (typeof pinfo === 'function') pinfo(0);
            return;
        }
        btn.disabled = true;
        try {
            const data = await postJSON(`${jh_host}/user/${encodeURIComponent(username)}/follow/`, {});
            if (data?.status === '1') {
                const following = !!data.following;
                btn.className = `btn-sm ${following ? 'btn-solid' : 'btn-outline'} theme-primary`;
                btn.setAttribute('aria-pressed', following ? 'true' : 'false');
                const icon = btn.querySelector('i');
                if (icon) icon.className = `bi me-1 ${following ? 'bi-person-check-fill' : 'bi-person-plus'}`;
                const lbl = btn.querySelector('[data-follow-label]');
                if (lbl) lbl.textContent = following ? 'Following' : 'Follow';
                const cntEl = document.querySelector(`[data-follower-count="${uid}"]`);
                if (cntEl && typeof data.followers === 'number') cntEl.textContent = String(data.followers);
            } else {
                window.jhToast?.(data?.error || 'Unable to update follow status.', 'danger');
            }
        } catch {
            window.jhToast?.('Unable to update follow status.', 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    // --- F5: BBCode live split preview ---
    const bbPreviewTimers = new WeakMap();
    async function refreshBbPreview(textarea, pane) {
        if (!textarea || !pane) return;
        try {
            const data = await postJSON(`${jh_host}/bbcode/preview/`, { text: textarea.value });
            if (data?.status === '1') {
                jhPatchHtml(pane, data.html || '');
            }
        } catch {
            // keep last rendered preview
        }
    }

    document.addEventListener('click', function (event) {
        const btn = event.target instanceof Element ? event.target.closest('[data-action="bb-preview"]') : null;
        if (!btn) return;
        const targetId = btn.dataset.bbTarget || '';
        const editor = btn.closest('.bb-editor');
        const textarea = targetId ? document.getElementById(targetId) : editor?.querySelector('textarea');
        const pane = editor?.querySelector(`.bb-preview-pane[data-bb-preview-for="${targetId}"]`) || editor?.querySelector('.bb-preview-pane');
        if (!editor || !textarea || !pane) return;
        const active = !editor.classList.toggle('is-split-preview');
        const isOpen = !active;
        pane.classList.toggle('d-none', !isOpen);
        btn.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
        btn.classList.toggle('btn-solid', isOpen);
        btn.classList.toggle('btn-outline', !isOpen);
        if (isOpen) {
            refreshBbPreview(textarea, pane);
        }
    });

    document.addEventListener('input', function (event) {
        if (!(event.target instanceof HTMLTextAreaElement)) return;
        const editor = event.target.closest('.bb-editor.is-split-preview');
        if (!editor) return;
        const pane = editor.querySelector('.bb-preview-pane');
        if (!pane || pane.classList.contains('d-none')) return;
        clearTimeout(bbPreviewTimers.get(event.target));
        const ta = event.target;
        bbPreviewTimers.set(ta, setTimeout(() => refreshBbPreview(ta, pane), 250));
    });

    // --- F5: Drag-and-drop / paste image upload into Gallery ---
    async function uploadEditorImage(textarea, file) {
        if (!textarea || !file || !String(file.type || '').startsWith('image/')) return;
        const fd = new FormData();
        fd.append('image_file', file);
        const headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (typeof jh_a === 'string' && jh_a !== '' && jh_a !== '0') {
            headers['X-AJAX-Token'] = jh_a;
        }
        window.jhToast?.('Uploading image...', 'info');
        try {
            const res = await fetch(`${jh_host}/gallery/quick-upload/`, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: fd,
            });
            const data = await res.json();
            if (res.ok && data?.status === '1' && data.bbcode) {
                if (typeof focusbb === 'function') {
                    focusbb(textarea, data.bbcode, null);
                } else {
                    const start = textarea.selectionStart ?? textarea.value.length;
                    const end = textarea.selectionEnd ?? textarea.value.length;
                    textarea.value = textarea.value.slice(0, start) + data.bbcode + textarea.value.slice(end);
                }
                textarea.dispatchEvent(new Event('input', { bubbles: true }));
                window.jhToast?.('Image uploaded and inserted.', 'success');
            } else {
                window.jhToast?.(data?.error || 'Image upload failed.', 'danger');
            }
        } catch {
            window.jhToast?.('Image upload failed.', 'danger');
        }
    }

    document.addEventListener('dragover', function (event) {
        const editor = event.target instanceof Element ? event.target.closest('.bb-editor[data-bb-drop-upload="1"]') : null;
        if (!editor) return;
        if (Array.from(event.dataTransfer?.types || []).includes('Files')) {
            event.preventDefault();
            editor.classList.add('is-dragover');
        }
    });

    document.addEventListener('dragleave', function (event) {
        const editor = event.target instanceof Element ? event.target.closest('.bb-editor[data-bb-drop-upload="1"]') : null;
        if (editor && !editor.contains(event.relatedTarget)) {
            editor.classList.remove('is-dragover');
        }
    });

    document.addEventListener('drop', function (event) {
        const editor = event.target instanceof Element ? event.target.closest('.bb-editor[data-bb-drop-upload="1"]') : null;
        if (!editor) return;
        editor.classList.remove('is-dragover');
        const img = Array.from(event.dataTransfer?.files || []).find(f => String(f.type || '').startsWith('image/'));
        if (!img) return;
        event.preventDefault();
        const ta = editor.querySelector('textarea');
        if (ta) uploadEditorImage(ta, img);
    });

    document.addEventListener('paste', function (event) {
        if (!(event.target instanceof HTMLTextAreaElement)) return;
        const editor = event.target.closest('.bb-editor[data-bb-drop-upload="1"]');
        if (!editor) return;
        const items = Array.from(event.clipboardData?.items || []);
        const imgItem = items.find(it => it.kind === 'file' && String(it.type || '').startsWith('image/'));
        if (!imgItem) return;
        const file = imgItem.getAsFile();
        if (!file) return;
        event.preventDefault();
        uploadEditorImage(event.target, file);
    });

window.rcmt = async function rcmt(i) {
    if (!i || !(await authuser())) {
        pinfo(0);
        return;
    }
    const isWall = document.querySelector('#pncmt input[name="type"]')?.value === 'uwall'
        || document.getElementById('mcbt')?.dataset.pgt === 'l';
    const endpoint = isWall ? '/account/wall/' : '/comment/update/';
    const source = isWall ? 'userwall' : 'comment';
    try {
        const responseText = await postText(jh_host + endpoint, { ci: i, t: 'r' });
        const data = JSON.parse(responseText);
        if (data?.status == '1' && data.comment) {
            const commentEl = document.getElementById('cmt_' + i);
            const wrapper = commentEl?.querySelector(':scope > .comment-wrapper');
            if (wrapper) {
                const tpl = document.createElement('template');
                tpl.innerHTML = layoutcmt(data.comment, 0, source).trim();
                if (tpl.content.firstElementChild) wrapper.replaceWith(tpl.content.firstElementChild);
            }
            if (typeof Timeago !== 'undefined') new Timeago('time.timeago');
            if (window.jhToast) window.jhToast('Comment restored.', 'success');
        } else {
            pinfo(1, jhTE('error', 'Error'), jhAttrEsc(data?.response || 'Unable to restore comment.'), 1);
        }
    } catch {
        pinfo(2);
    }
};

function jhNotifyToast(item) {
    if (!item || !item.title) return;
    let container = document.getElementById('jhToastContainer');
    if (!container) {
        container = document.createElement('div');
        container.id = 'jhToastContainer';
        container.className = 'jh-toast-container';
        container.setAttribute('aria-live', 'polite');
        container.setAttribute('aria-atomic', 'true');
        document.body.appendChild(container);
    }

    const metaMap = {
        message:         ['bi-envelope-fill', 'primary', 'New Message'],
        comment_reply:   ['bi-chat-dots-fill', 'info', 'New Reply'],
        mention:         ['bi-at', 'warning', 'New Mention'],
        follow:          ['bi-person-plus-fill', 'success', 'New Follower'],
        bookmark_update: ['bi-bookmark-fill', 'primary', 'Bookmark Update'],
        follow_torrent:  ['bi-cloud-arrow-up-fill', 'success', 'New Upload'],
        follow_blog:     ['bi-journal-text', 'info', 'New Blog Post'],
        mod_report:      ['bi-flag-fill', 'danger', 'Moderation Report'],
    };
    const [iconClass, accent, label] = metaMap[item.type] || ['bi-bell-fill', 'primary', 'New Notification'];

    const toast = document.createElement('div');
    toast.className = `jh-toast jh-toast--notif jh-toast--${accent}`;
    toast.setAttribute('role', 'status');

    const iconWrap = document.createElement('span');
    iconWrap.className = 'jh-toast-icon';
    iconWrap.setAttribute('aria-hidden', 'true');
    const iconEl = document.createElement('i');
    iconEl.className = `bi ${iconClass}`;
    iconWrap.appendChild(iconEl);

    const safeUrl = (typeof item.url === 'string' && item.url.startsWith('/') && !item.url.startsWith('//')) ? item.url : '';
    const content = safeUrl ? document.createElement('a') : document.createElement('div');
    if (safeUrl) {
        content.href = safeUrl;
        content.className = 'text-decoration-none fg-body flex-grow-1 min-w-0';
    } else {
        content.className = 'flex-grow-1 min-w-0';
    }

    const kickerEl = document.createElement('div');
    kickerEl.className = 'jh-toast-kicker';
    kickerEl.textContent = label;
    content.appendChild(kickerEl);

    const titleEl = document.createElement('div');
    titleEl.className = 'jh-toast-title';
    titleEl.textContent = String(item.title);
    content.appendChild(titleEl);

    if (item.body) {
        const bodyEl = document.createElement('div');
        bodyEl.className = 'jh-toast-body';
        bodyEl.textContent = String(item.body);
        content.appendChild(bodyEl);
    }

    let timer = null;
    const dismiss = () => {
        if (toast.classList.contains('jh-toast-leaving')) return;
        clearTimeout(timer);
        toast.classList.add('jh-toast-leaving');
        setTimeout(() => toast.remove(), 220);
    };

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'btn-close btn-close-sm flex-shrink-0 ms-1';
    closeBtn.setAttribute('aria-label', 'Close');
    closeBtn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dismiss();
    });

    toast.addEventListener('mouseenter', () => clearTimeout(timer));
    toast.addEventListener('mouseleave', () => {
        clearTimeout(timer);
        timer = setTimeout(dismiss, 3000);
    });

    toast.appendChild(iconWrap);
    toast.appendChild(content);
    toast.appendChild(closeBtn);
    container.appendChild(toast);
    timer = setTimeout(dismiss, 6500);
}
window.jhNotifyToast = jhNotifyToast;

    // --- F1: Real-time Server-Sent Events (notifications & shoutbox) ---
    function initEventStream() {
        if (typeof EventSource !== 'function' || typeof jh_a !== 'string' || jh_a.trim() === '' || jh_a === '0') return;
        let source = null;
        let stopped = false;
        const memSeen = Object.create(null);
        const readSeen = (key) => {
            try {
                const v = localStorage.getItem(key);
                return v !== null ? v : (key in memSeen ? memSeen[key] : null);
            } catch {
                return key in memSeen ? memSeen[key] : null;
            }
        };
        const writeSeen = (key, val) => {
            memSeen[key] = String(val);
            try {
                localStorage.setItem(key, String(val));
            } catch {}
        };

        const connect = () => {
            if (stopped || document.hidden || source) return;
            source = new EventSource(`${jh_host}/events/stream/`);
            source.addEventListener('notifications', (ev) => {
                try {
                    const data = JSON.parse(ev.data || '{}');
                    const uid = Number(data?.uid || 0);
                    const storeKey = uid > 0 ? `jh_last_notif_id_${uid}` : 'jh_last_notif_id';
                    const count = Math.max(0, Number(data?.unread || 0));
                    const msgCount = Math.max(0, Number(data?.unread_messages || 0));
                    document.querySelectorAll('[data-unread-notifications-badge]').forEach((badge) => {
                        badge.textContent = String(count);
                        badge.classList.toggle('d-none', count <= 0);
                    });
                    if (Object.prototype.hasOwnProperty.call(data || {}, 'unread_messages')) {
                        document.querySelectorAll('[data-unread-messages-badge]').forEach((badge) => {
                            badge.textContent = String(msgCount);
                            badge.classList.toggle('d-none', msgCount <= 0);
                        });
                    }
                    document.querySelectorAll('[data-account-alert-dot]').forEach((dot) => {
                        dot.classList.toggle('d-none', count <= 0 && msgCount <= 0);
                    });
                    const latest = Array.isArray(data?.latest) ? data.latest : [];
                    const rawPrev = readSeen(storeKey);
                    const shouldSkip = (n) => !document.hidden && n?.type === 'message' && typeof n?.url === 'string' && location.pathname === n.url;
                    if (latest.length === 0) {
                        if (rawPrev === null) {
                            writeSeen(storeKey, '0');
                        }
                    } else {
                        const maxId = Math.max(...latest.map((n) => Number(n?.id || 0)));
                        let newItems = [];
                        if (rawPrev === null) {
                            writeSeen(storeKey, String(maxId));
                            newItems = latest.filter((n) => Number(n?.age) <= 90);
                        } else {
                            const prevId = Number(rawPrev) || 0;
                            if (maxId > prevId) {
                                writeSeen(storeKey, String(maxId));
                                newItems = latest.filter((n) => Number(n?.id || 0) > prevId);
                            }
                        }
                        if (newItems.length > 0) {
                            if (newItems.some((n) => n?.type === 'mod_report')) {
                                document.dispatchEvent(new Event('moderation-reports-changed'));
                            }
                            if (data?.toasts !== false) {
                                newItems
                                    .filter((n) => !shouldSkip(n))
                                    .reverse()
                                    .slice(-3)
                                    .forEach((n) => jhNotifyToast(n));
                            }
                        }
                    }
                } catch {}
            });
            source.addEventListener('shoutbox', () => {
                document.dispatchEvent(new CustomEvent('jh:shoutbox-update'));
            });
            source.onerror = () => {
                if (source && source.readyState === EventSource.CLOSED) {
                    stopped = true;
                    source = null;
                }
            };
        };

        const disconnect = () => {
            if (source) {
                source.close();
                source = null;
            }
        };

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) disconnect();
            else connect();
        });
        window.addEventListener('pagehide', disconnect);
        window.addEventListener('beforeunload', disconnect);

        setTimeout(connect, 400);
    }

    if (document.readyState === 'complete') {
        initEventStream();
    } else {
        window.addEventListener('load', initEventStream, { once: true });
    }

    // --- ROI 4: Live @mention & :smiley: autocomplete in BBCode editor & shoutbox ---
    (function initMentionAndSmileyAutocomplete() {
        const SELECTOR = '.bb-editor textarea, #jh-shoutbox-input';
        let menuEl = null;
        let activeInput = null;
        let activeToken = null; // { kind: 'user'|'smiley', start: number, end: number, query: string }
        let items = [];
        let activeIndex = 0;
        let userTimer = null;
        let smileyCache = null;

        const ensureMenu = () => {
            if (!menuEl) {
                menuEl = document.createElement('div');
                menuEl.className = 'jh-autocomplete-menu d-none';
                menuEl.setAttribute('role', 'listbox');
                document.body.appendChild(menuEl);
            }
            return menuEl;
        };

        const hideMenu = () => {
            if (menuEl) menuEl.classList.add('d-none');
            activeInput = null;
            activeToken = null;
            items = [];
            activeIndex = 0;
        };

        const positionMenu = (el) => {
            const m = ensureMenu();
            const r = el.getBoundingClientRect();
            const top = Math.min(window.innerHeight - 250, r.bottom + 4);
            const left = Math.max(8, Math.min(window.innerWidth - 310, r.left));
            m.style.top = `${Math.max(8, top)}px`;
            m.style.left = `${left}px`;
        };

        const insertChoice = (choice) => {
            if (!activeInput || !activeToken || !choice) return;
            const replacement = activeToken.kind === 'user' ? `@${choice.username} ` : `${choice.code} `;
            const val = activeInput.value;
            activeInput.value = val.slice(0, activeToken.start) + replacement + val.slice(activeToken.end);
            const caret = activeToken.start + replacement.length;
            activeInput.setSelectionRange(caret, caret);
            activeInput.focus();
            activeInput.dispatchEvent(new Event('input', { bubbles: true }));
            hideMenu();
        };

        const renderMenu = () => {
            const m = ensureMenu();
            if (!activeInput || !items.length) {
                hideMenu();
                return;
            }
            m.innerHTML = '';
            items.forEach((it, idx) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'jh-autocomplete-item' + (idx === activeIndex ? ' is-active' : '');
                btn.setAttribute('role', 'option');
                btn.setAttribute('aria-selected', idx === activeIndex ? 'true' : 'false');
                if (activeToken.kind === 'user') {
                    const img = document.createElement('img');
                    img.src = it.avatar || '';
                    img.alt = '';
                    img.loading = 'lazy';
                    const span = document.createElement('span');
                    span.textContent = `@${it.username}`;
                    btn.append(img, span);
                } else {
                    if (it.src) {
                        const img = document.createElement('img');
                        img.src = it.src;
                        img.alt = '';
                        img.className = 'jh-ac-emote';
                        img.loading = 'lazy';
                        btn.append(img);
                    }
                    const span = document.createElement('span');
                    span.textContent = it.code;
                    const sub = document.createElement('small');
                    sub.className = 'fg-2 ms-auto';
                    sub.textContent = it.name || '';
                    btn.append(span, sub);
                }
                btn.addEventListener('mousedown', (ev) => {
                    ev.preventDefault();
                    insertChoice(it);
                });
                m.append(btn);
            });
            positionMenu(activeInput);
            m.classList.remove('d-none');
        };

        const detectToken = (el) => {
            const pos = el.selectionStart ?? 0;
            if (pos <= 0 || el.selectionStart !== el.selectionEnd) return null;
            const before = el.value.slice(0, pos);
            const userMatch = before.match(/(?:^|\s)@([A-Za-z0-9_.\-]{1,24})$/);
            if (userMatch) {
                const q = userMatch[1];
                return { kind: 'user', start: pos - q.length - 1, end: pos, query: q };
            }
            const smileyMatch = before.match(/(?:^|\s)(:[a-zA-Z0-9_\-]{2,20}|a-[a-zA-Z0-9_\-]{1,20})$/);
            if (smileyMatch) {
                const q = smileyMatch[1];
                return { kind: 'smiley', start: pos - q.length, end: pos, query: q.toLowerCase() };
            }
            return null;
        };

        const loadSmilies = async () => {
            if (smileyCache) return smileyCache;
            try {
                const res = await fetch(`${jh_host}/autocomplete/smilies/`, { credentials: 'same-origin' });
                const data = res.ok ? await res.json() : null;
                smileyCache = Array.isArray(data?.items) ? data.items : [];
            } catch {
                smileyCache = [];
            }
            return smileyCache;
        };

        document.addEventListener('input', async (ev) => {
            const el = ev.target instanceof Element ? ev.target.closest(SELECTOR) : null;
            if (!el) return;
            const tok = detectToken(el);
            if (!tok) {
                hideMenu();
                return;
            }
            activeInput = el;
            activeToken = tok;
            activeIndex = 0;

            if (tok.kind === 'user') {
                if (typeof jh_a !== 'string' || jh_a.trim() === '' || jh_a === '0') {
                    hideMenu();
                    return;
                }
                clearTimeout(userTimer);
                userTimer = setTimeout(async () => {
                    try {
                        const res = await fetch(`${jh_host}/autocomplete/users/?q=${encodeURIComponent(tok.query)}`, {
                            credentials: 'same-origin',
                            headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        if (!res.ok) return;
                        const data = await res.json();
                        if (activeInput !== el || !activeToken || activeToken.query !== tok.query) return;
                        items = Array.isArray(data?.items) ? data.items : [];
                        activeIndex = 0;
                        renderMenu();
                    } catch {
                        hideMenu();
                    }
                }, 150);
            } else {
                const list = await loadSmilies();
                if (activeInput !== el || !activeToken || activeToken.query !== tok.query) return;
                items = list.filter((s) =>
                    String(s.code || '').toLowerCase().includes(tok.query) ||
                    String(s.name || '').toLowerCase().includes(tok.query.replace(/^:/, ''))
                ).slice(0, 8);
                activeIndex = 0;
                renderMenu();
            }
        });

        document.addEventListener('keydown', (ev) => {
            if (!menuEl || menuEl.classList.contains('d-none') || !items.length) return;
            if (ev.target !== activeInput) return;
            if (ev.key === 'ArrowDown') {
                ev.preventDefault();
                activeIndex = (activeIndex + 1) % items.length;
                renderMenu();
            } else if (ev.key === 'ArrowUp') {
                ev.preventDefault();
                activeIndex = (activeIndex - 1 + items.length) % items.length;
                renderMenu();
            } else if (ev.key === 'Enter' || ev.key === 'Tab') {
                ev.preventDefault();
                insertChoice(items[activeIndex]);
            } else if (ev.key === 'Escape') {
                ev.preventDefault();
                hideMenu();
            }
        }, true);

        document.addEventListener('blur', (ev) => {
            if (ev.target === activeInput) {
                setTimeout(hideMenu, 120);
            }
        }, true);
    })();
})();