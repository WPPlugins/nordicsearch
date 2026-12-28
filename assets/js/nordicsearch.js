/**
 * NordicSearch autocomplete. Vanilla ES2017, no dependencies, no build step.
 *
 * Display modes (decided each time the list opens):
 *  - desktop: dropdown portal in <body>, opens up or down
 *  - mobile (<600px): own full-screen overlay (focus restore, scroll lock, visualViewport)
 *  - field inside a modal ([role=dialog], [aria-modal=true], <dialog>): portal inside the modal;
 *    if it cannot be placed safely, results render inline in the modal flow
 *  - unsupported browser or any error: enhancement is dropped, the form stays a plain GET search
 */
(function () {
	'use strict';

	if (!window.fetch || !window.Map || !window.URL || !window.MutationObserver || !window.Promise) { return; }

	var DATA = window.nordicsearchData || {};
	var I18N = DATA.i18n || {};
	var MIN = Math.max(2, Math.min(3, parseInt(DATA.minChars, 10) || 2));
	var DEBOUNCE = DATA.debounce || 180;
	var MAXLEN = DATA.maxChars || 128;
	var LIMIT = DATA.limit || 8;
	var REST = DATA.restUrl || '/wp-json/nordicsearch/v1/search';
	var TIMEOUT = 8000;
	var ALLOWED_TAGS = { SPAN: 1, BDI: 1, DEL: 1, INS: 1, SMALL: 1 };
	var DROP_TAGS = { SCRIPT: 1, STYLE: 1, IFRAME: 1, OBJECT: 1, EMBED: 1, TEMPLATE: 1, NOSCRIPT: 1 };
	var MODAL_SEL = '[role="dialog"],[aria-modal="true"],dialog';
	var MOBILE = window.matchMedia ? window.matchMedia('(max-width: 599.98px)') : { matches: false };
	var uid = 0;
	var DARK_MQ = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
	var fields = [];
	// Escape: one short-lived state shared by all fields. Set by the keydown that we handled, consumed by the matching keyup (which may land
	// on another element once our overlay is gone and focus has moved), so the theme's own Escape handling does not also fire.
	var escPending = false;
	var escTimer = 0;
	function clearEsc() { escPending = false; clearTimeout(escTimer); }
	function armEsc() { escPending = true; clearTimeout(escTimer); escTimer = setTimeout(clearEsc, 1000); }
	// A held Escape: the repeat keydowns that follow our handled keydown are swallowed too (otherwise the theme closes its modal on the repeat), and
	// each one extends the state until the keyup. Any other keydown, including a new (non-repeat) Escape, starts clean; our own handler arms again.
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && e.repeat && escPending) { armEsc(); e.stopPropagation(); e.stopImmediatePropagation(); e.preventDefault(); return; }
		clearEsc();
	}, true);
	document.addEventListener('keyup', function (e) {
		if (e.key === 'Escape' && escPending) { clearEsc(); e.stopPropagation(); e.stopImmediatePropagation(); }
	}, true);
	window.addEventListener('blur', clearEsc);
	document.addEventListener('visibilitychange', clearEsc);

	function t(key, fallback) { return I18N[key] || fallback; }
	function fmt(str, n) { return str.replace('%d', String(n)); }

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		if (text != null) { node.textContent = text; }
		return node;
	}

	function foldChar(ch) { return ch.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); }

	/** Fold a string (lowercase, no diacritics) and keep a map from folded index to original index. */
	function fold(str) {
		var out = '';
		var map = [];
		var i = 0;
		for (var ch of str) {
			var f = foldChar(ch);
			for (var k = 0; k < f.length; k++) { map.push(i); }
			out += f;
			i += ch.length;
		}
		return { text: out, map: map };
	}

	/** Append text to parent with query tokens wrapped in <mark>. Text nodes only, never innerHTML. */
	function appendHighlighted(parent, text, query) {
		var tokens = fold(query).text.split(/\s+/).filter(Boolean);
		if (!tokens.length) { parent.appendChild(document.createTextNode(text)); return; }
		var f = fold(text);
		var hit = new Array(text.length).fill(false);
		tokens.forEach(function (tok) {
			var from = 0;
			var pos;
			while ((pos = f.text.indexOf(tok, from)) !== -1) {
				var start = f.map[pos];
				var end = f.map[pos + tok.length - 1] + 1;
				while (end < text.length && /[̀-ͯ\uDC00-\uDFFF]/.test(text.charAt(end))) { end++; }
				for (var j = start; j < end; j++) { hit[j] = true; }
				from = pos + tok.length;
			}
		});
		var i = 0;
		while (i < text.length) {
			var j2 = i;
			while (j2 < text.length && hit[j2] === hit[i]) { j2++; }
			var chunk = text.slice(i, j2);
			if (hit[i]) { parent.appendChild(el('mark', 'nordicsearch-mark', chunk)); } else { parent.appendChild(document.createTextNode(chunk)); }
			i = j2;
		}
	}

	/** Allow-list sanitizer for Woo price HTML. Unknown elements are unwrapped, attributes except class dropped. */
	function priceFragment(html) {
		var frag = document.createDocumentFragment();
		if (!html) { return frag; }
		var doc;
		try {
			doc = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html');
		} catch (e) {
			frag.appendChild(document.createTextNode(String(html).replace(/<[^>]*>/g, '')));
			return frag;
		}
		(function walk(src, dest) {
			src.childNodes.forEach(function (node) {
				if (node.nodeType === 3) {
					dest.appendChild(document.createTextNode(node.nodeValue));
				} else if (node.nodeType === 1 && !DROP_TAGS[node.tagName]) {
					if (ALLOWED_TAGS[node.tagName]) {
						var copy = document.createElement(node.tagName.toLowerCase());
						var cls = (node.getAttribute('class') || '').split(/\s+/).filter(function (c) { return /^[A-Za-z0-9_-]+$/.test(c); });
						if (cls.length) { copy.className = cls.join(' '); }
						walk(node, copy);
						dest.appendChild(copy);
					} else {
						walk(node, dest);
					}
				}
			});
		})(doc.body, frag);
		return frag;
	}

	function safeUrl(url) {
		try {
			var u = new URL(url, window.location.href);
			return (u.protocol === 'http:' || u.protocol === 'https:') ? u.href : '#';
		} catch (e) {
			return '#';
		}
	}

	/* ----------------------------------------------------------------- Theme */

	var ANNOUNCE_DELAY = DATA.announceDelay || 600;
	var DARK_BELOW = 0.179; // relative luminance where white and black text have equal contrast

	/** Parse a computed CSS colour into [r, g, b, a] (0-255, a 0-1), or null. */
	function parseColor(css) {
		var m = /^rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)$/.exec(css || '');
		if (m) {
			var a = m[4] == null ? 1 : (m[4].slice(-1) === '%' ? parseFloat(m[4]) / 100 : parseFloat(m[4]));
			return [parseFloat(m[1]), parseFloat(m[2]), parseFloat(m[3]), a];
		}
		try { // modern colour syntaxes (oklch, color-mix, color()): let a canvas convert them
			var ctx = document.createElement('canvas').getContext('2d');
			// An invalid colour leaves fillStyle unchanged, so it is painted with two different sentinels: differing results = invalid.
			var paint = function (sentinel) {
				ctx.clearRect(0, 0, 1, 1);
				ctx.fillStyle = sentinel;
				ctx.fillStyle = css;
				ctx.fillRect(0, 0, 1, 1);
				return ctx.getImageData(0, 0, 1, 1).data;
			};
			var d1 = paint('#010203');
			var d2 = paint('#040506');
			if (d1[0] !== d2[0] || d1[1] !== d2[1] || d1[2] !== d2[2] || d1[3] !== d2[3]) { return null; }
			return [d1[0], d1[1], d1[2], d1[3] / 255];
		} catch (e) {
			return null;
		}
	}

	function luminance(c) {
		var v = c.slice(0, 3).map(function (x) { x = x / 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); });
		return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
	}

	/**
	 * 'dark' or 'light'. Explicit setting wins; auto reads the first fully opaque background at or above the field.
	 * Any doubt (a background image or gradient on the way up, a colour that cannot be parsed, only translucent colours): light.
	 * Known limit: a transparent header over a dark hero image or video cannot be detected; set the colour mode to Dark manually.
	 */
	function themeFor(node) {
		var mode = DATA.colorMode;
		if (mode === 'light' || mode === 'dark') { return mode; }
		try {
			for (var n = node; n && n.nodeType === 1; n = n.parentElement) {
				var cs = window.getComputedStyle(n);
				if (cs.backgroundImage && cs.backgroundImage !== 'none') { return 'light'; }
				var c = parseColor(cs.backgroundColor);
				if (!c) { return 'light'; }
				if (c[3] >= 0.99) { return luminance(c) < DARK_BELOW ? 'dark' : 'light'; }
			}
		} catch (e) { /* fall through */ }
		return 'light';
	}

	/* ------------------------------------------------------------------ Core */

	/**
	 * Combobox logic bound to one input + listbox. `owner` supplies layout:
	 * owner.toggle(open), owner.canShow(), owner.loadEl, optional owner.escape(), owner.submit().
	 */
	function Core(input, list, status, owner) {
		this.input = input;
		this.list = list;
		this.status = status;
		this.owner = owner;
		this.options = [];
		this.active = -1;
		this.timer = null;
		this.ctrl = null;
		this.seq = 0;
		this.cache = new Map();
		this.open = false;
		this.box = list;
		this.groups = 0;

		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('aria-controls', list.id);
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-haspopup', 'listbox');

		var self = this;
		input.addEventListener('input', function () { self.onInput(); });
		input.addEventListener('keydown', function (e) { self.onKey(e); });
		input.addEventListener('focus', function () { if (self.options.length && self.value().length >= MIN) { self.setOpen(true); } });
		// Hover marks the keyboard-active option only after real pointer movement, so a resting
		// pointer under a freshly rendered list never hijacks Enter. Plain hover is styled via CSS :hover.
		var lx = -1;
		var ly = -1;
		list.addEventListener('mousemove', function (e) {
			if ((!e.movementX && !e.movementY) || (e.clientX === lx && e.clientY === ly)) { return; }
			lx = e.clientX;
			ly = e.clientY;
			var li = e.target.closest ? e.target.closest('[role="option"]') : null;
			if (li && self.options.indexOf(li) !== self.active) { self.setActive(self.options.indexOf(li), true); }
		});
	}

	Core.prototype.value = function () { return this.input.value.trim().slice(0, MAXLEN); };

	/** One debounced status message (count of results), never one per keystroke. */
	Core.prototype.announce = function (msg) {
		var self = this;
		var seq = this.seq; // bound to the current request: a newer request, clear() or a close drops the message
		clearTimeout(this.annTimer);
		if (!this.status) { return; }
		this.annTimer = setTimeout(function () {
			if (seq !== self.seq || !self.open) { return; }
			self.status.textContent = '';
			self.status.textContent = msg;
		}, ANNOUNCE_DELAY);
	};

	Core.prototype.setOpen = function (open) {
		if (open && !this.owner.canShow()) { open = false; }
		this.open = open;
		this.input.setAttribute('aria-expanded', open ? 'true' : 'false');
		if (!open) { clearTimeout(this.annTimer); this.setActive(-1); }
		this.owner.toggle(open);
	};

	Core.prototype.cancel = function () {
		clearTimeout(this.timer);
		clearTimeout(this.tmo);
		clearTimeout(this.annTimer);
		this.seq++;
		if (this.ctrl) { this.ctrl.abort(); this.ctrl = null; }
		this.setLoading(false);
	};

	Core.prototype.setLoading = function (on) {
		this.owner.loadEl.classList.toggle('is-loading', on);
		this.input.setAttribute('aria-busy', on ? 'true' : 'false');
	};

	Core.prototype.onInput = function () {
		var q = this.value();
		clearTimeout(this.timer);
		clearTimeout(this.annTimer);
		if (q.length < MIN) {
			this.cancel();
			this.clear();
			this.setOpen(false);
			return;
		}
		var self = this;
		this.timer = setTimeout(function () { self.load(q); }, DEBOUNCE);
	};

	Core.prototype.load = function (q) {
		var self = this;
		if (this.cache.has(q)) { this.cancel(); this.render(this.cache.get(q), q); return; }
		if (this.ctrl) { this.ctrl.abort(); }
		clearTimeout(this.tmo);
		var seq = ++this.seq;
		var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
		var timedOut = false;
		this.ctrl = ctrl;
		if (ctrl) { this.tmo = setTimeout(function () { timedOut = true; ctrl.abort(); }, TIMEOUT); }
		this.setLoading(true);
		var url = REST + (REST.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q) + '&limit=' + encodeURIComponent(LIMIT);
		window.fetch(url, { signal: ctrl ? ctrl.signal : undefined, credentials: 'same-origin', headers: { Accept: 'application/json' } })
			.then(function (r) {
				if (!r.ok) { throw new Error('http ' + r.status); }
				return r.json();
			})
			.then(function (data) {
				if (seq !== self.seq) { return; }
				clearTimeout(self.tmo);
				self.setLoading(false);
				if (self.cache.size > 30) { self.cache.clear(); }
				self.cache.set(q, data);
				self.render(data, q);
			})
			.catch(function (err) {
				if (seq !== self.seq) { return; }
				if (err && err.name === 'AbortError' && !timedOut) { return; }
				clearTimeout(self.tmo);
				self.setLoading(false);
				self.message(t('error', 'Search is temporarily unavailable'));
			});
	};

	Core.prototype.clear = function () {
		clearTimeout(this.annTimer);
		this.list.textContent = '';
		this.options = [];
		this.box = this.list;
		this.setActive(-1);
	};

	Core.prototype.message = function (msg) {
		if (!this.owner.canShow()) { return; }
		this.clear();
		var li = el('li', 'nordicsearch-empty', msg);
		li.setAttribute('role', 'presentation');
		this.list.appendChild(li);
		this.announce(msg);
		this.setOpen(true);
	};

	Core.prototype.render = function (data, q) {
		if (!this.owner.canShow()) { this.clear(); return; } // field or modal is gone: render nothing
		var results = data && Array.isArray(data.results) ? data.results : [];
		var sug = data && data.suggest ? data.suggest : {};
		var cats = Array.isArray(sug.categories) ? sug.categories.slice(0, 3) : [];
		var brands = Array.isArray(sug.brands) ? sug.brands.slice(0, 2) : [];
		var go = data && data.goto && data.goto.url && data.goto.title ? data.goto : null;
		var extra = cats.length + brands.length + (go ? 1 : 0);
		this.clear();
		if (!results.length && !extra) { this.message(t('noResults', 'No products found')); return; }
		var self = this;
		// Above the products: a "go to" suggestion (Pro), matching categories and brands. They do not change the products.
		if (go) { this.addTerm(t('goTo', 'Go to: %s').replace('%s', function () { return String(go.title); }), go.url, 'nordicsearch-goto', 'g'); }
		if (cats.length) { this.addGroup(t('categories', 'Categories')); cats.forEach(function (c, i) { self.addTerm(c.name, c.url, 'nordicsearch-term', 'c' + i); }); }
		if (brands.length) { this.addGroup(t('brands', 'Brands')); brands.forEach(function (c, i) { self.addTerm(c.name, c.url, 'nordicsearch-term', 'b' + i); }); }
		if (results.length && (cats.length || brands.length)) { this.addGroup(t('products', 'Products')); }
		results.forEach(function (item, i) { self.addOption(item, i, q); });
		if (data.more_url) {
			var total = typeof data.total === 'number' ? data.total : results.length;
			this.box = this.list;
			var more = el('a', 'nordicsearch-link', total > 0 ? fmt(t('seeAll', 'See all results (%d)'), total) : t('seeAllPlain', 'See all results'));
			more.href = safeUrl(data.more_url);
			this.addRow(more, 'nordicsearch-item nordicsearch-more', 'more');
		}
		this.announce(fmt(t('resultsN', '%d suggestions available. Use up and down arrows to browse.'), results.length + extra));
		this.setOpen(true);
	};

	/** Row = <li role=presentation> wrapping the link, which itself is the option (no nested interactive roles). */
	Core.prototype.addRow = function (a, cls, key) {
		var li = el('li', cls);
		li.setAttribute('role', 'presentation');
		a.id = this.list.id + '-' + key;
		a.classList.add('nordicsearch-option');
		a.setAttribute('role', 'option');
		a.setAttribute('aria-selected', 'false');
		a.tabIndex = -1;
		li.appendChild(a);
		this.box.appendChild(li);
		this.options.push(a);
	};

	/** Group: <li role=group aria-labelledby=heading> holding the heading and its rows. Following rows go inside it. */
	Core.prototype.addGroup = function (label) {
		var li = el('li', 'nordicsearch-groupbox');
		var head = el('div', 'nordicsearch-group', label);
		head.id = this.list.id + '-g' + (++this.groups);
		li.setAttribute('role', 'group');
		li.setAttribute('aria-labelledby', head.id);
		var ul = el('ul', 'nordicsearch-sublist');
		ul.setAttribute('role', 'presentation');
		li.appendChild(head);
		li.appendChild(ul);
		this.list.appendChild(li);
		this.box = ul;
	};

	/** A category, brand or "go to" row: a link that is an option like the products. */
	Core.prototype.addTerm = function (label, url, cls, key) {
		var a = el('a', 'nordicsearch-link');
		a.href = safeUrl(url);
		a.appendChild(el('span', 'nordicsearch-body', String(label)));
		this.addRow(a, 'nordicsearch-item ' + cls, key);
	};

	Core.prototype.addOption = function (item, i, q) {
		var a = el('a', 'nordicsearch-link');
		a.href = safeUrl(item.url);
		if (DATA.showImage !== false) {
			var thumb = el('span', 'nordicsearch-thumb');
			if (item.image) {
				var img = el('img');
				img.src = safeUrl(item.image);
				img.alt = '';
				img.loading = 'lazy';
				img.width = 52;
				img.height = 52;
				thumb.appendChild(img);
			}
			a.appendChild(thumb);
		}
		var body = el('span', 'nordicsearch-body');
		var name = el('span', 'nordicsearch-name');
		appendHighlighted(name, String(item.name == null ? '' : item.name), q);
		body.appendChild(name);
		if (DATA.showExcerpt && item.excerpt) { body.appendChild(el('span', 'nordicsearch-excerpt', String(item.excerpt).slice(0, 120))); }
		var meta = el('span', 'nordicsearch-meta');
		if (DATA.showSku !== false && item.sku) { meta.appendChild(el('span', 'nordicsearch-sku', t('sku', 'SKU') + ': ' + item.sku)); }
		if (item.in_stock === false) { meta.appendChild(el('span', 'nordicsearch-stock', t('outOfStock', 'Out of stock'))); }
		if (meta.childNodes.length) { body.appendChild(meta); }
		a.appendChild(body);
		if (DATA.showPrice !== false && item.price_html) {
			var price = el('span', 'nordicsearch-price');
			price.appendChild(priceFragment(String(item.price_html)));
			a.appendChild(price);
		}
		this.addRow(a, 'nordicsearch-item', 'o' + i);
	};

	Core.prototype.setActive = function (i, noScroll) {
		var prev = this.options[this.active];
		if (prev) { prev.classList.remove('is-active'); prev.setAttribute('aria-selected', 'false'); }
		var o = this.options[i];
		if (o) {
			this.active = i;
			o.classList.add('is-active');
			o.setAttribute('aria-selected', 'true');
			this.input.setAttribute('aria-activedescendant', o.id);
			if (!noScroll && o.scrollIntoView) { o.scrollIntoView({ block: 'nearest' }); }
		} else {
			this.active = -1;
			this.input.removeAttribute('aria-activedescendant');
		}
	};

	Core.prototype.onKey = function (e) {
		var n = this.options.length;
		switch (e.key) {
			case 'ArrowDown':
			case 'ArrowUp':
				if (!n) { return; }
				e.preventDefault();
				if (!this.open) { this.setOpen(true); }
				if (e.key === 'ArrowDown') { this.setActive(this.active + 1 >= n ? 0 : this.active + 1); } else { this.setActive(this.active <= 0 ? n - 1 : this.active - 1); }
				break;
			case 'Home':
			case 'End':
				if (this.open && this.active >= 0) { e.preventDefault(); this.setActive(e.key === 'Home' ? 0 : n - 1); }
				break;
			case 'Enter':
				if (this.open && this.active >= 0 && this.options[this.active]) {
					e.preventDefault();
					window.location.href = this.options[this.active].href;
				} else if (this.owner.submit) {
					e.preventDefault();
					this.owner.submit();
				}
				break;
			case 'Escape':
				// Only ours: when our list (or overlay) is open, the theme never sees this Esc.
				if (this.open || this.owner.escape) {
					e.preventDefault();
					e.stopPropagation();
					armEsc();
					if (this.owner.escape) { this.owner.escape(); } else { this.setOpen(false); }
				}
				break;
			case 'Tab':
				if (!this.owner.escape) { this.setOpen(false); }
				break;
			default:
		}
	};

	/* ----------------------------------------------------------------- Field */

	function Field(form) {
		this.form = form;
		this.input = form.querySelector('.nordicsearch-input,[data-ns-input]');
		this.field = form.querySelector('.nordicsearch-field,[data-ns-field]');
		this.panel = form.querySelector('.nordicsearch-dropdown');
		this.list = form.querySelector('.nordicsearch-list');
		this.status = form.querySelector('[data-nordicsearch-status]');
		if (!this.input || !this.field || !this.panel || !this.list) { return; }
		this.loadEl = form;
		this.home = this.panel.parentNode; // where the panel lives while closed (the portal returns it here)
		this.shown = false;
		this.overlay = null;
		this.restoring = false;
		this.disabled = false;
		this.core = new Core(this.input, this.list, this.status, this);
		this.refreshTheme();
		fields.push(this);

		var self = this;
		this.onDocClick = function (e) {
			if (!form.contains(e.target) && !self.panel.contains(e.target)) { self.core.setOpen(false); }
		};
		this.onMove = function (e) {
			if (e && e.target && self.panel.contains(e.target)) { return; }
			if (self.raf) { return; }
			self.raf = requestAnimationFrame(function () { self.raf = 0; if (self.shown) { self.place(); } });
		};
		this.mo = new MutationObserver(function () { if (!self.canShow()) { self.core.cancel(); self.core.setOpen(false); } });

		// WCAG 3.2.1: focus alone never opens the overlay, only a tap, typing or arrow down does. WCAG 3.2.2: on small screens
		// the field says so through aria-describedby (see syncHint).
		var maybeOverlay = function (e) {
			if (self.overlay || self.restoring || self.disabled || self.modal() || !MOBILE.matches) { return; }
			if (e && e.isComposing) { return; } // IME composition: wait for compositionend
			self.core.cancel(); // no request or open dropdown behind the overlay
			self.core.setOpen(false);
			self.openOverlay();
		};
		this.input.addEventListener('input', maybeOverlay);
		this.input.addEventListener('click', maybeOverlay);
		this.input.addEventListener('compositionend', function () { maybeOverlay(); });
		this.input.addEventListener('keydown', function (e) {
			if (e.key === 'ArrowDown' && !e.isComposing && self.input.value.trim() && !self.overlay && MOBILE.matches && !self.modal()) {
				e.preventDefault();
				maybeOverlay();
			}
		});
		this.hint = el('span', 'nordicsearch-sr', t('overlayHint', 'Type to open the search'));
		this.hint.id = 'nordicsearch-hint-' + (++uid);
		form.appendChild(this.hint);
		this.syncHint = function () {
			var ids = (self.input.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && x !== self.hint.id; });
			if (MOBILE.matches && !self.modal()) { ids.push(self.hint.id); }
			if (ids.length) { self.input.setAttribute('aria-describedby', ids.join(' ')); } else { self.input.removeAttribute('aria-describedby'); }
		};
		this.syncHint();
		if (MOBILE.addEventListener) { MOBILE.addEventListener('change', this.syncHint); } else if (MOBILE.addListener) { MOBILE.addListener(this.syncHint); }
		this.input.addEventListener('focus', function () { self.refreshTheme(); });
		this.input.addEventListener('blur', function () {
			setTimeout(function () { if (self.shown && !form.contains(document.activeElement) && !self.panel.contains(document.activeElement)) { self.core.setOpen(false); } }, 120);
		});
		this.panel.addEventListener('mousedown', function (e) { e.preventDefault(); });
		form.addEventListener('submit', function () { self.core.cancel(); self.core.setOpen(false); });
	}

	/** One place that sets the theme on the form, the (portal) panel and an open overlay. Called on focus, on open and on OS scheme change. */
	Field.prototype.refreshTheme = function () {
		var theme = themeFor(this.form.parentElement);
		this.form.setAttribute('data-ns-theme', theme);
		this.panel.setAttribute('data-ns-theme', theme);
		if (this.overlay && this.overlay.root) { this.overlay.root.setAttribute('data-ns-theme', theme); }
	};

	Field.prototype.modal = function () {
		var m = this.form.closest ? this.form.closest(MODAL_SEL) : null;
		return m && !m.classList.contains('nordicsearch-overlay') ? m : null;
	};

	/** Field is attached, visible, and its modal (if any) is still open. */
	Field.prototype.canShow = function () {
		var f = this.form;
		if (this.disabled || !f.isConnected || !this.input.getClientRects().length) { return false; }
		var m = this.modal();
		return !m || (m.isConnected && (m.tagName !== 'DIALOG' || m.open));
	};

	Field.prototype.toggle = function (open) {
		try {
			if (open) { this.show(); } else { this.hide(); }
		} catch (err) {
			// Unknown or broken context: drop the enhancement, plain GET search stays.
			this.disabled = true;
			this.core.cancel();
			this.hide();
			this.input.removeAttribute('role');
			this.input.removeAttribute('aria-expanded');
			this.input.removeAttribute('aria-controls');
			this.input.removeAttribute('aria-activedescendant');
		}
	};

	Field.prototype.show = function () {
		var panel = this.panel;
		if (this.shown) { this.place(); return; }
		this.shown = true;
		var modal = this.modal();
		panel.hidden = false;
		panel.classList.add('nordicsearch-portal');
		panel.style.cssText = '';
		this.refreshTheme();
		var accent = this.form.style.getPropertyValue('--nordicsearch-accent');
		if (accent) {
			panel.style.setProperty('--nordicsearch-accent', accent);
			panel.style.setProperty('--nordicsearch-accent-fg', this.form.style.getPropertyValue('--nordicsearch-accent-fg'));
		}
		(modal || document.body).appendChild(panel);
		if (!this.place()) { this.inline(); }
		document.addEventListener('click', this.onDocClick);
		window.addEventListener('resize', this.onMove);
		document.addEventListener('scroll', this.onMove, true);
		if (window.visualViewport) {
			window.visualViewport.addEventListener('resize', this.onMove);
			window.visualViewport.addEventListener('scroll', this.onMove);
		}
		this.mo.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['open', 'hidden', 'style', 'class', 'aria-hidden'] });
	};

	Field.prototype.hide = function () {
		if (!this.shown) { this.panel.hidden = true; return; }
		this.shown = false;
		var panel = this.panel;
		this.mo.disconnect();
		document.removeEventListener('click', this.onDocClick);
		window.removeEventListener('resize', this.onMove);
		document.removeEventListener('scroll', this.onMove, true);
		if (window.visualViewport) {
			window.visualViewport.removeEventListener('resize', this.onMove);
			window.visualViewport.removeEventListener('scroll', this.onMove);
		}
		if (this.raf) { cancelAnimationFrame(this.raf); this.raf = 0; }
		panel.hidden = true;
		panel.classList.remove('nordicsearch-portal', 'is-inline', 'is-up');
		panel.style.cssText = '';
		(this.home || this.field).appendChild(panel); // portal removed, panel returns home
	};

	/** Render results in the normal flow (modal fallback). */
	Field.prototype.inline = function () {
		var p = this.panel;
		p.style.cssText = '';
		p.classList.remove('nordicsearch-portal', 'is-up');
		p.classList.add('is-inline');
		this.form.appendChild(p);
	};

	/** Position the portal panel under (or over) the field. Returns false when it cannot be placed safely. */
	Field.prototype.place = function () {
		var p = this.panel;
		if (p.classList.contains('is-inline')) { return true; }
		var r = this.field.getBoundingClientRect();
		var vv = window.visualViewport;
		var vx = vv ? vv.offsetLeft : 0;
		var vy = vv ? vv.offsetTop : 0;
		var vw = vv ? vv.width : window.innerWidth;
		var vh = vv ? vv.height : window.innerHeight;
		var gap = 6;
		var below = vy + vh - r.bottom - gap - 8;
		var above = r.top - vy - gap - 8;
		var w = Math.min(Math.max(r.width, Math.min(360, vw - 32)), vw - 8); // min width keeps product names readable in narrow fields
		p.style.width = w + 'px';
		p.style.maxHeight = '';
		var natural = Math.min(p.scrollHeight, 520);
		var up = natural > below && above > below;
		var room = Math.max(120, Math.min(520, up ? above : below));
		p.style.maxHeight = room + 'px';
		var h = Math.min(p.offsetHeight, room);
		var left = Math.max(vx + 4, Math.min(r.left, vx + vw - w - 4));
		var top = up ? r.top - gap - h : r.bottom + gap;
		p.classList.toggle('is-up', up);
		p.style.left = left + 'px';
		p.style.top = top + 'px';
		// Correct for transformed ancestors (fixed then resolves against them).
		for (var n = 0; n < 2; n++) {
			var b = p.getBoundingClientRect();
			var dx = b.left - left;
			var dy = b.top - top;
			if (Math.abs(dx) < 1.5 && Math.abs(dy) < 1.5) { break; }
			left -= dx;
			top -= dy;
			p.style.left = left + 'px';
			p.style.top = top + 'px';
		}
		var b2 = p.getBoundingClientRect();
		if (Math.abs(b2.left - (left)) > 2 || Math.abs(b2.top - top) > 2) { return false; }
		// Hit test: if something clips or covers the panel, fall back to inline.
		var px = b2.left + Math.min(12, b2.width / 2);
		var py = b2.top + Math.min(12, b2.height / 2);
		if (px >= 0 && py >= 0 && px < window.innerWidth && py < window.innerHeight) {
			var hit = document.elementFromPoint(px, py);
			if (hit && !p.contains(hit)) { return false; }
		}
		return true;
	};

	Field.prototype.openOverlay = function () {
		if (this.overlay) { return; }
		try {
			this.overlay = new Overlay(this);
		} catch (err) {
			this.overlay = null;
			this.disabled = true; // plain GET search
		}
	};

	/* --------------------------------------------------------------- Overlay */

	function Overlay(field) {
		var self = this;
		this.field = field;
		this.prevFocus = document.activeElement;
		var label = (field.form.querySelector('label') || {}).textContent || t('overlayLabel', 'Search products');
		var root = el('div', 'nordicsearch-overlay');
		root.setAttribute('role', 'dialog');
		root.setAttribute('aria-modal', 'true');
		root.setAttribute('aria-label', label);
		root.setAttribute('data-ns-theme', themeFor(field.form.parentElement)); // later changes: Field.refreshTheme
		var accent = field.form.style.getPropertyValue('--nordicsearch-accent');
		if (accent) {
			root.style.setProperty('--nordicsearch-accent', accent);
			root.style.setProperty('--nordicsearch-accent-fg', field.form.style.getPropertyValue('--nordicsearch-accent-fg'));
		}
		var bar = el('div', 'nordicsearch-bar');
		var input = el('input', 'nordicsearch-input');
		input.type = 'search';
		input.id = 'nordicsearch-ov-' + (++uid) + '-input';
		input.placeholder = field.input.placeholder;
		input.maxLength = MAXLEN;
		input.autocomplete = 'off';
		input.setAttribute('aria-label', label);
		input.setAttribute('enterkeyhint', 'search');
		input.value = field.input.value;
		var selStart = field.input.selectionStart;
		var selEnd = field.input.selectionEnd;
		var close = el('button', 'nordicsearch-close', '×');
		close.type = 'button';
		close.setAttribute('aria-label', t('close', 'Close'));
		var list = el('ul', 'nordicsearch-list');
		list.id = 'nordicsearch-ov-' + uid + '-list';
		list.setAttribute('role', 'listbox');
		list.setAttribute('aria-label', label);
		var status = el('div', 'nordicsearch-sr');
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');
		bar.appendChild(input);
		bar.appendChild(close);
		root.appendChild(bar);
		var scroller = el('div', 'nordicsearch-dropdown is-overlay');
		scroller.tabIndex = 0; // scrollable region must be keyboard focusable (axe)
		scroller.appendChild(list);
		root.appendChild(scroller);
		root.appendChild(status);

		this.root = root;
		this.loadEl = root;
		this.input = input;
		this.core = new Core(input, list, status, this);

		// Scroll lock (restored on close).
		var de = document.documentElement;
		this.saved = [de.style.overflow, document.body.style.overflow];
		de.style.overflow = 'hidden';
		document.body.style.overflow = 'hidden';
		// Dialogs that are already open now (e.g. the theme's own search modal we open on top of): focus may be reclaimed from them. Only a dialog that
		// opens after us is respected.
		var preOpen = Array.prototype.filter.call(document.querySelectorAll(MODAL_SEL), function (m) { return m.tagName === 'DIALOG' ? m.open : m.getClientRects().length > 0; });
		document.body.appendChild(root);

		this.fit = function () {
			var vv = window.visualViewport;
			root.style.top = (vv ? vv.offsetTop : 0) + 'px';
			root.style.left = (vv ? vv.offsetLeft : 0) + 'px';
			root.style.width = (vv ? vv.width : window.innerWidth) + 'px';
			root.style.height = (vv ? vv.height : window.innerHeight) + 'px';
		};
		this.fit();
		if (window.visualViewport) {
			window.visualViewport.addEventListener('resize', this.fit);
			window.visualViewport.addEventListener('scroll', this.fit);
		}
		this.mo = new MutationObserver(function () { if (!field.form.isConnected) { self.close(true); } });
		this.mo.observe(document.documentElement, { childList: true, subtree: true });

		close.addEventListener('click', function () { self.close(); });
		root.addEventListener('keydown', function (e) {
			if (e.key === 'Tab') { // two focusable controls: keep focus inside
				var first = input;
				var last = close;
				if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
			}
		});
		root.addEventListener('mousedown', function (e) { if (e.target.closest && e.target.closest('.nordicsearch-list')) { e.preventDefault(); } });
		input.focus();
		// A theme that manages focus of its own search field (e.g. GeneratePress) may take it back right after the click. Reclaim it, but only while
		// we are still the active modal: never from a dialog that opened after ours (dialogs that were already open before are reclaimed from).
		// The first focusin outside us is caught (state based); the listener stays until such an event is handled or its lifetime (300 ms) ends,
		// not on focusin inside our own overlay. Two short timers stay as a compatibility fallback.
		var newerDialog = function (el) { var m = el && el.closest ? el.closest(MODAL_SEL) : null; return !!m && m !== root && !root.contains(m) && preOpen.indexOf(m) === -1; };
		var reclaim = function () { if (!self.closed && !root.contains(document.activeElement) && !newerDialog(document.activeElement)) { input.focus(); } };
		var onFocusIn = function (e) {
			if (self.closed) { document.removeEventListener('focusin', onFocusIn, true); return; }
			if (root.contains(e.target) || newerDialog(e.target)) { return; } // ours, or a newer dialog's: keep listening
			document.removeEventListener('focusin', onFocusIn, true);
			setTimeout(reclaim, 0);
		};
		document.addEventListener('focusin', onFocusIn, true);
		setTimeout(function () { document.removeEventListener('focusin', onFocusIn, true); }, 300);
		[80, 250].forEach(function (ms) { setTimeout(reclaim, ms); });
		try { // value and caret carry over from the field
			if (selStart != null) { input.setSelectionRange(selStart, selEnd == null ? selStart : selEnd); }
		} catch (e) { /* not selectable */ }
		if (input.value.trim().length >= MIN) { this.core.load(input.value.trim().slice(0, MAXLEN)); }
	}

	Overlay.prototype.canShow = function () { return !this.closed && this.root.isConnected; };
	Overlay.prototype.toggle = function () {};
	Overlay.prototype.escape = function () { this.close(); };
	Overlay.prototype.submit = function () {
		var f = this.field;
		f.input.value = this.input.value;
		this.close(true);
		if (f.form.requestSubmit) { f.form.requestSubmit(); } else { f.form.submit(); }
	};

	/** Close the overlay; focus goes back to the field unless noFocus is true. */
	Overlay.prototype.close = function (noFocus) {
		if (this.closed) { return; }
		this.closed = true;
		var f = this.field;
		this.core.cancel();
		this.mo.disconnect();
		if (window.visualViewport) {
			window.visualViewport.removeEventListener('resize', this.fit);
			window.visualViewport.removeEventListener('scroll', this.fit);
		}
		if (f.form.isConnected) { f.input.value = this.input.value; }
		this.root.remove();
		document.documentElement.style.overflow = this.saved[0];
		document.body.style.overflow = this.saved[1];
		f.overlay = null;
		if (noFocus === true) { return; }
		if (f.form.isConnected && f.input.getClientRects().length) {
			f.restoring = true;
			try { f.input.focus({ preventScroll: true }); } catch (e) { f.input.focus(); }
			setTimeout(function () { f.restoring = false; }, 50);
		}
	};

	/* ------------------------------------------------------------------ Init */

	// The OS light/dark preference changed: re-evaluate every field (forms that are gone are dropped).
	function onSchemeChange() {
		fields = fields.filter(function (f) { return f.form.isConnected; });
		fields.forEach(function (f) { f.refreshTheme(); });
	}
	if (DARK_MQ) {
		if (DARK_MQ.addEventListener) { DARK_MQ.addEventListener('change', onSchemeChange); } else if (DARK_MQ.addListener) { DARK_MQ.addListener(onSchemeChange); }
	}

	function init(root) {
		Array.prototype.forEach.call((root || document).querySelectorAll('form[data-nordicsearch]'), function (form) {
			if (form.__nordicsearch) { return; }
			try { form.__nordicsearch = new Field(form); } catch (e) { /* plain GET */ }
		});
	}

	/**
	 * A theme's own search form (a theme without a filter for its search field): the autocomplete is attached to the
	 * existing field. Only data attributes and an empty dropdown are added; no theme markup is replaced.
	 */
	function attach(form) {
		if (form.__nordicsearch || form.hasAttribute('data-nordicsearch')) { return; }
		var input = form.querySelector('input[name="s"]');
		if (!input) { return; }
		var pt = form.querySelector('input[name="post_type"]');
		if (!pt) {
			pt = el('input');
			pt.type = 'hidden';
			pt.name = 'post_type';
			pt.value = 'product';
			form.appendChild(pt);
		}
		if (pt.value !== 'product') { return; }
		input.setAttribute('data-ns-input', '');
		input.setAttribute('autocomplete', 'off');
		(input.parentNode && input.parentNode !== form ? input.parentNode : input).setAttribute('data-ns-field', ''); // input directly in the form: the input itself is the field
		var panel = el('div', 'nordicsearch-dropdown');
		panel.hidden = true;
		panel.tabIndex = 0;
		var ul = el('ul', 'nordicsearch-list');
		ul.setAttribute('role', 'listbox');
		attach.n = (attach.n || 0) + 1;
		ul.id = 'nordicsearch-attached-' + attach.n;
		panel.appendChild(ul);
		var st = el('div', 'nordicsearch-sr');
		st.setAttribute('role', 'status');
		st.setAttribute('aria-live', 'polite');
		st.setAttribute('data-nordicsearch-status', '');
		form.appendChild(panel);
		form.appendChild(st);
		form.setAttribute('data-nordicsearch', 'attached');
		try { form.__nordicsearch = new Field(form); } catch (e) { /* the theme's form keeps working */ }
	}

	function initAttach() {
		(DATA.attach || []).forEach(function (sel) {
			var nodes = [];
			try { nodes = document.querySelectorAll(sel); } catch (e) { /* bad selector */ }
			Array.prototype.forEach.call(nodes, attach);
		});
	}

	window.NordicSearch = { init: init, attach: attach };

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { init(); initAttach(); }); } else { init(); initAttach(); }
})();
