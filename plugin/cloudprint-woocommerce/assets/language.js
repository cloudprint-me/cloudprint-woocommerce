(() => {
  const catalogs = new Map();
  let listId = 0;
  function enhanceSelect(wrapper) {
    const select = wrapper.querySelector('select');
    const button = wrapper.querySelector('.cpwoo-select-trigger');
    const value = button.querySelector('.cpwoo-select-value');
    const list = wrapper.querySelector('[role="listbox"]');
    // Keep the native field usable without Popover support and for normal form submissions.
    if (!list.showPopover) return () => {};
    list.id = `cpwoo-language-list-${++listId}`;
    button.setAttribute('aria-controls', list.id);
    const options = Array.from(select.options);
    const rows = options.map((option, index) => {
      const row = document.createElement('span');
      row.id = `${list.id}-${index}`;
      row.setAttribute('role', 'option');
      const name = document.createElement('bdi');
      name.lang = option.lang;
      row.append(name);
      list.append(row);
      row.addEventListener('click', () => commit(index));
      return row;
    });
    let listeners;
    let active = select.selectedIndex;
    let search = '';
    let typedAt = 0;

    function refresh() {
      const selected = options[select.selectedIndex];
      const displayed = selected.value === 'auto' && select.dataset.auto
        ? options.find(option => option.value === select.dataset.auto) : selected;
      value.textContent = displayed.textContent;
      value.lang = displayed.lang;
      button.setAttribute('aria-label', select.getAttribute('aria-label'));
      list.setAttribute('aria-label', select.getAttribute('aria-label'));
      rows.forEach((row, i) => {
        row.firstChild.textContent = options[i].textContent;
        row.setAttribute('aria-selected', String(i === select.selectedIndex));
      });
    }

    function highlight(index) {
      rows[active].classList.remove('cpwoo-active');
      active = index;
      rows[active].classList.add('cpwoo-active');
      button.setAttribute('aria-activedescendant', rows[active].id);
      rows[active].scrollIntoView({block: 'nearest'});
    }

    function position() {
      const rect = button.getBoundingClientRect();
      if (rect.bottom <= 0 || rect.top >= document.documentElement.clientHeight) { close(); return; }
      const gap = 6;
      const edge = 8;
      const below = document.documentElement.clientHeight - rect.bottom - edge - gap;
      const above = rect.top - edge - gap;
      const upward = below < 280 && above > below;
      const width = Math.min(Math.max(250, rect.width), document.documentElement.clientWidth - 2 * edge);
      const rtl = getComputedStyle(button).direction === 'rtl';
      const left = rtl ? rect.right - width : rect.left;
      list.style.width = `${width}px`;
      list.style.left = `${Math.max(edge, Math.min(left, document.documentElement.clientWidth - width - edge))}px`;
      list.style.maxHeight = `${Math.max(44, Math.min(290, upward ? above : below))}px`;
      list.style.top = upward ? 'auto' : `${rect.bottom + gap}px`;
      list.style.bottom = upward ? `${document.documentElement.clientHeight - rect.top + gap}px` : 'auto';
    }

    function open() {
      if (listeners) return;
      listeners = new AbortController();
      const {signal} = listeners;
      button.focus({preventScroll: true});
      list.showPopover();
      position();
      if (!listeners) return;
      button.setAttribute('aria-expanded', 'true');
      highlight(select.selectedIndex);
      const dismissOutside = event => { if (!wrapper.contains(event.target)) close(); };
      document.addEventListener('pointerdown', dismissOutside, {capture: true, signal});
      document.addEventListener('focusin', dismissOutside, {signal});
      window.addEventListener('resize', position, {signal});
      document.addEventListener('scroll', event => { if (!list.contains(event.target)) position(); }, {capture: true, signal});
    }

    function close() {
      if (!listeners) return;
      listeners.abort();
      listeners = null;
      list.hidePopover();
      button.setAttribute('aria-expanded', 'false');
      button.removeAttribute('aria-activedescendant');
      search = '';
    }

    function commit(index) {
      close();
      if (select.selectedIndex !== index) {
        select.selectedIndex = index;
        select.dispatchEvent(new Event('change', {bubbles: true}));
      }
      button.focus({preventScroll: true});
    }

    list.addEventListener('mousedown', event => { if (event.target.closest('[role=option]')) event.preventDefault(); });
    button.addEventListener('click', () => listeners ? close() : open());
    button.addEventListener('keydown', event => {
      if (event.ctrlKey || event.metaKey || event.altKey || event.isComposing) return;
      if (event.key === 'Tab') { if (listeners) commit(active); return; }
      if (event.key === 'Escape') {
        if (listeners) { event.preventDefault(); event.stopPropagation(); close(); }
        return;
      }
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        if (listeners) commit(active); else open();
        return;
      }
      const step = {ArrowDown: 1, ArrowUp: -1};
      if (Object.hasOwn(step, event.key) || event.key === 'Home' || event.key === 'End') {
        event.preventDefault();
        const wasOpen = Boolean(listeners);
        open();
        if (event.key === 'Home') highlight(0);
        else if (event.key === 'End') highlight(rows.length - 1);
        else if (wasOpen) highlight(Math.max(0, Math.min(rows.length - 1, active + step[event.key])));
      } else if (event.key.length === 1) {
        event.preventDefault();
        open();
        const now = performance.now();
        search = (now - typedAt < 700 ? search : '') + event.key.toLowerCase();
        typedAt = now;
        const found = options.findIndex(option => option.textContent.toLowerCase().startsWith(search) || option.value.startsWith(search));
        if (found >= 0) highlight(found);
      }
    });
    select.addEventListener('change', refresh);
    refresh();
    select.hidden = true;
    button.hidden = false;
    list.hidden = false;
    return refresh;
  }

  document.querySelectorAll('.cpwoo-language').forEach(picker => {
    const root = picker.closest('.cpwoo-ui');
    const select = picker.querySelector('select');
    const {auto, cookie, catalog} = select.dataset;
    const controls = Array.from(root.querySelectorAll('.cpwoo-select'), enhanceSelect);
    const refresh = () => controls.forEach(update => update());
    let last = select.value;
    let revision = 0;
    async function apply(preference, save) {
      const current = ++revision;
      const code = preference === 'auto' ? auto : preference;
      const option = select.querySelector(`option[value="${CSS.escape(code)}"]`);
      if (!option || code === 'auto') return;
      try {
        if (!catalogs.has(code)) {
          const response = await fetch(new URL(`${code}.json`, catalog));
          if (!response.ok) throw new Error('catalog');
          catalogs.set(code, await response.json());
        }
        if (current !== revision) return;
        const messages = catalogs.get(code);
        root.querySelectorAll('[data-cpwoo-text]').forEach(el => { el.textContent = messages[el.dataset.cpwooText]; });
        root.querySelectorAll('[data-cpwoo-aria]').forEach(el => { el.setAttribute('aria-label', messages[el.dataset.cpwooAria]); });
        root.querySelectorAll('option[data-printer-name]').forEach(el => {
          const parts = [el.dataset.printerName, messages[el.dataset.printerStatus]];
          if (el.dataset.default === '1') parts.push(messages.defaultPrinter);
          el.textContent = parts.join(' · ');
        });
        root.querySelectorAll('option[data-store-name]').forEach(el => { el.textContent = `${messages.storeLocale} · ${el.dataset.storeName}`; });
        root.querySelectorAll('[data-cpwoo-title]').forEach(el => { el.title = messages[el.dataset.cpwooTitle]; });
        root.lang = code;
        root.dir = code === 'ar' ? 'rtl' : 'ltr';
        if (document.body.classList.contains('cpwoo-standalone')) {
          document.documentElement.lang = code;
          document.documentElement.dir = root.dir;
          document.title = `${root.querySelector('h1').textContent} · CloudPrint`;
        }
        select.options[0].textContent = `${messages.auto} · ${select.querySelector(`option[value="${auto}"]`).textContent}`;
        select.value = last = preference;
        refresh();
        if (save) {
          const secure = location.protocol === 'https:' ? '; Secure' : '';
          document.cookie = `${cookie}=${preference === 'auto' ? '' : code}; Max-Age=${preference === 'auto' ? 0 : 31536000}; Path=/; SameSite=Lax${secure}`;
        }
      } catch {
        if (current === revision) { select.value = last; refresh(); }
      }
    }
    function sync() {
      const saved = document.cookie.split('; ').find(entry => entry.startsWith(`${cookie}=`))?.slice(cookie.length + 1);
      const preference = [...select.options].some(o => o.value === saved) ? saved : 'auto';
      if (preference !== last) apply(preference, false);
    }
    select.addEventListener('change', () => apply(select.value, true));
    window.addEventListener('pageshow', () => { refresh(); sync(); });
    window.addEventListener('focus', sync);
    picker.hidden = false;
  });
})();
