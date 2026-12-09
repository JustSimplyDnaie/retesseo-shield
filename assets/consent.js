/**
 * Retesseo Shield: cookie consent in the browser.
 * Code by JustSimplyDnaie (https://dnaie.com).
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
(function () {
	'use strict';
	var C = window.SSS_CONSENT;
	if (!C || window.SSSConsent) { return; }
	var KEY = 'sss_consent', DAY = 864e5, doc = document, root = doc.documentElement;
	var CATS = C.cats.map(function (c) { return c.key; });
	var state = read(), applied = {}, banner = null, prefs = null, lastFocus = null;

	/* ---------- storage ---------- */
	function getCookie(name) {
		var m = doc.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
		return m ? decodeURIComponent(m[1]) : null;
	}
	function ok(s) { // Well formed, under the lifetime (12 months), made after the last "Ask everyone again".
		return !!(s && s.c && s.id && typeof s.t === 'number' && (Date.now() - s.t) < C.days * DAY && s.t >= (C.after || 0));
	}
	function read() { // The newest of the cookies called sss_consent (this site's own, and the family's shared one).
		var best = null;
		doc.cookie.split('; ').forEach(function (x) {
			if (x.indexOf(KEY + '=') !== 0) { return; }
			try { var s = JSON.parse(decodeURIComponent(x.slice(KEY.length + 1))); if (ok(s) && (!best || s.t > best.t)) { best = s; } } catch (e) {}
		});
		return best;
	}
	function vendors(cat) { return (C.vend && C.vend[cat]) || []; }
	function current() { // A choice that still counts: every offered category answered, and no new service in an accepted one.
		if (!ok(state)) { return null; }
		for (var i = 0; i < CATS.length; i++) {
			var k = CATS[i];
			if (!(k in state.c)) { return null; }
			if (state.c[k] && state.v && vendors(k).some(function (v) { return state.v.indexOf(v) < 0; })) { return null; }
		}
		if (!state.v) { state.v = known([]); } // Saved before services were recorded (2026.12.9): counts for what's here now.
		return state;
	}
	function known(v) { // Services the person has been told about: earlier ones plus this site's.
		var out = (v || []).slice();
		CATS.forEach(function (k) { vendors(k).forEach(function (x) { if (out.indexOf(x) < 0) { out.push(x); } }); });
		return out.slice(-60);
	}
	function uuid() {
		if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (ch) { var r = Math.random() * 16 | 0; return (ch === 'x' ? r : (r & 3 | 8)).toString(16); });
	}
	function gpc() { return C.gpc && navigator.globalPrivacyControl === true; }

	function write(s) {
		var secure = location.protocol === 'https:' ? '; Secure' : '', life = Math.max(60, Math.round((s.t + C.days * DAY - Date.now()) / 1000));
		if (C.domain) { doc.cookie = KEY + '=; Max-Age=0; Path=/'; } // One copy only: the family's.
		doc.cookie = KEY + '=' + encodeURIComponent(JSON.stringify(s)) + '; Max-Age=' + life + '; Path=/; SameSite=Lax' + secure + (C.domain ? '; Domain=.' + C.domain : '');
	}
	function tell(s, source, push) { // Consent log (and, when signed in on a family site, the person's account).
		if (!C.api || (!C.log && !push)) { return; }
		var h = { 'Content-Type': 'application/json' };
		if (C.nonce) { h['X-WP-Nonce'] = C.nonce; }
		try {
			fetch(C.api, { method: 'POST', keepalive: true, credentials: C.nonce ? 'same-origin' : 'omit', headers: h,
				body: JSON.stringify({ id: s.id, c: s.c, t: s.t, v: s.v, rev: C.rev, source: source || 'banner', gpc: gpc(), page: location.pathname, push: !!push }) }).catch(function () {});
		} catch (e) {}
	}
	function save(c, source) {
		var before = state && state.c ? state.c : {};
		var s = { id: (state && state.id) || uuid(), rev: C.rev, t: Date.now(), c: {}, v: known(state && state.v) };
		CATS.forEach(function (k) { s.c[k] = c[k] ? 1 : 0; });
		if (state && state.c) { for (var k in state.c) { if (!(k in s.c) && Object.prototype.hasOwnProperty.call(state.c, k)) { s.c[k] = state.c[k] ? 1 : 0; } } } // Keep answers for categories other family sites ask about.
		write(s);
		state = s;
		tell(s, source, C.acct !== undefined && C.nonce && C.domain);
		var withdrawn = CATS.filter(function (k) { return before[k] && !s.c[k]; });
		if (withdrawn.length) { // Take back what was allowed: delete its cookies and reload so its scripts stop.
			withdrawn.forEach(clearCookies);
			location.reload();
			return;
		}
		apply();
	}

	/* ---------- earlier choices from the tools this replaces ---------- */
	function carryOver() {
		if (state) { return; }
		var c = null, id = null, t = 0;
		try { // An earlier SureCookie choice (sites moving over from SureCookie).
			var names = doc.cookie.split('; ').map(function (x) { return x.split('=')[0]; });
			var sc = names.filter(function (n) { return n.indexOf('surecookie_user_consent') === 0; })[0];
			if (sc) {
				var v = JSON.parse(getCookie(sc)), p = v && v.preferences;
				t = v && v.timestamp ? Date.parse(v.timestamp) : 0;
				if (p && t && Date.now() - t < 365 * DAY) {
					c = { functional: !!p.functional, analytics: !!p.analytics, marketing: !!(p.marketing || p.uncategorized) };
					var sid = names.filter(function (n) { return n.indexOf('surecookie_session_id') === 0; })[0];
					id = sid ? getCookie(sid) : null;
				}
			}
		} catch (e) {}
		if (!c) { return; }
		state = { id: id && /^[a-zA-Z0-9-]{8,40}$/.test(id) ? id : uuid(), rev: C.rev, t: t, c: {} };
		var full = {};
		CATS.forEach(function (k) { full[k] = !!c[k]; });
		save(full, 'carried-over');
	}

	/* ---------- letting things run ---------- */
	function allowed(k) { var s = current(); return !!(s && s.c[k]); }

	function runScripts(cat) {
		var list = [].slice.call(doc.querySelectorAll('script[type="text/plain"][data-sss="' + cat + '"]'));
		(function next() {
			var el = list.shift();
			if (!el) { return; }
			var s = doc.createElement('script'), src = el.getAttribute('data-sss-src');
			[].slice.call(el.attributes).forEach(function (a) {
				if (a.name !== 'type' && a.name.indexOf('data-sss') !== 0) { s.setAttribute(a.name, a.value); }
			});
			if (el.hasAttribute('data-sss-module')) { s.type = 'module'; }
			if (src) {
				s.src = src;
				if (!el.hasAttribute('async') && !el.hasAttribute('defer')) { s.async = false; s.onload = s.onerror = next; el.parentNode.replaceChild(s, el); return; }
				s.async = true;
			} else {
				s.text = el.text;
			}
			el.parentNode.replaceChild(s, el);
			next();
		})();
	}
	function runFrames(cat) {
		[].slice.call(doc.querySelectorAll('iframe[data-sss="' + cat + '"][data-sss-src]')).forEach(function (f) {
			var src = f.getAttribute('data-sss-src');
			f.removeAttribute('data-sss-src');
			f.removeAttribute('srcdoc');
			f.src = src;
		});
	}
	function runCustom(cat) {
		if (!C.scripts || !C.scripts[cat]) { return; }
		var tpl = doc.createElement('template');
		tpl.innerHTML = C.scripts[cat];
		[].slice.call(tpl.content.childNodes).forEach(function (n) {
			if (n.nodeName === 'SCRIPT') {
				var s = doc.createElement('script');
				[].slice.call(n.attributes).forEach(function (a) { s.setAttribute(a.name, a.value); });
				s.text = n.text;
				doc.body.appendChild(s);
			} else if (n.nodeType === 1) {
				doc.body.appendChild(n);
			}
		});
	}
	function apply() {
		var s = current();
		if (!s) { return; }
		var g = function (k) { return s.c[k] ? 'granted' : 'denied'; };
		if (C.gcm && typeof window.gtag === 'function') {
			window.gtag('consent', 'update', { analytics_storage: g('analytics'), ad_storage: g('marketing'), ad_user_data: g('marketing'), ad_personalization: g('marketing'), functionality_storage: g('functional'), personalization_storage: g('functional') });
		}
		CATS.forEach(function (k) {
			if (!s.c[k] || applied[k]) { return; }
			applied[k] = true;
			runScripts(k);
			runFrames(k);
			runCustom(k);
		});
		if (s.c.marketing && window.wc_order_attribution && typeof window.wc_order_attribution.setOrderTracking === 'function') {
			try { window.wc_order_attribution.setOrderTracking(true); } catch (e) {}
		}
		if (s.c.analytics) {
			var tries = 0, t = setInterval(function () { // Tell Clarity, once it has loaded.
				if (typeof window.clarity === 'function') { try { window.clarity('consentv2', { ad_Storage: g('marketing'), analytics_Storage: 'granted' }); } catch (e) {} clearInterval(t); }
				if (++tries > 40) { clearInterval(t); }
			}, 500);
		}
		try { window.dispatchEvent(new CustomEvent('sss:consent', { detail: { categories: s.c, id: s.id } })); } catch (e) {}
	}

	function clearCookies(cat) {
		var names = (C.cookies && C.cookies[cat]) || [], all = doc.cookie.split('; ').map(function (x) { return x.split('=')[0]; });
		var parts = location.hostname.split('.'), domains = [''];
		for (var i = 0; i < parts.length - 1; i++) { domains.push('; domain=.' + parts.slice(i).join('.')); }
		all.forEach(function (n) {
			var hit = names.some(function (p) { return p.slice(-1) === '*' ? n.indexOf(p.slice(0, -1)) === 0 : n === p; });
			if (hit) { domains.forEach(function (d) { doc.cookie = n + '=; Max-Age=0; path=/' + d; }); }
		});
	}

	/* ---------- look: follow the site's light/dark mode ---------- */
	function isDark() {
		if (C.theme !== 'auto') { return C.theme === 'dark'; }
		var els = [root, doc.body], attrs = ['data-theme', 'data-mode', 'data-color-scheme', 'data-bs-theme', 'data-color-mode'];
		for (var i = 0; i < els.length; i++) {
			if (!els[i]) { continue; }
			for (var j = 0; j < attrs.length; j++) {
				var v = (els[i].getAttribute(attrs[j]) || '').toLowerCase();
				if (v === 'dark') { return true; }
				if (v === 'light') { return false; }
			}
			if (/(^|\s)(dark|is-dark|dark-mode|theme-dark)(\s|$)/.test(els[i].className || '')) { return true; }
		}
		return window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
	}
	function paint() {
		var d = isDark() ? 'dark' : 'light';
		[banner, prefs, doc.getElementById('sss-float')].forEach(function (el) { if (el) { el.setAttribute('data-sss-theme', d); } });
	}

	/* ---------- banner and preferences ---------- */
	function el(tag, attrs, html) {
		var e = doc.createElement(tag);
		for (var k in attrs) { if (Object.prototype.hasOwnProperty.call(attrs, k)) { e.setAttribute(k, attrs[k]); } }
		if (html != null) { e.innerHTML = html; }
		return e;
	}
	function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function policyLinks() {
		var p = C.policy || {}, out = [];
		if (p.cookie) { out.push('<a href="' + esc(p.cookie) + '">Cookie policy</a>'); }
		if (p.privacy && p.privacy !== p.cookie) { out.push('<a href="' + esc(p.privacy) + '">Privacy policy</a>'); }
		return out.join(' · ');
	}
	function all(v) { var c = {}; CATS.forEach(function (k) { c[k] = v; }); return c; }

	function showBanner() {
		if (banner || !CATS.length) { return; }
		var T = C.texts;
		banner = el('div', { id: 'sss-banner', class: 'sss sss--' + C.position + (C.tint ? ' sss--tint' : ''), role: 'region', 'aria-label': T.title || 'Cookies' });
		banner.innerHTML = '<p class="sss__t">' + esc(T.title) + '</p><p class="sss__m">' + C.message + (policyLinks() ? ' ' + policyLinks() : '') + '</p>' +
			(gpc() ? '<p class="sss__gpc">Your browser asks sites not to track you (Global Privacy Control), so marketing stays off unless you choose it.</p>' : '') +
			'<div class="sss__b"><button type="button" class="sss-btn" data-sss-do="all">' + esc(T.accept) + '</button>' +
			'<button type="button" class="sss-btn" data-sss-do="none">' + esc(T.reject) + '</button>' +
			'<button type="button" class="sss-btn sss-btn--ghost" data-sss-do="prefs">' + esc(T.prefs) + '</button></div>';
		doc.body.appendChild(banner);
		paint();
	}
	function hideBanner() { if (banner) { banner.remove(); banner = null; } }

	function openPrefs() {
		closePrefs();
		lastFocus = doc.activeElement;
		var T = C.texts, s = current() || state, rows = '';
		rows += '<div class="sss-cat"><div class="sss-cat__h"><span class="sss-cat__l">Strictly necessary</span><span class="sss-cat__on">Always on</span></div><p>Needed for the site to work and stay secure, and to remember your choices here. They don’t track you.</p>' + (C.needed && C.needed.length ? '<p class="sss-cat__s">Used here: ' + esc(C.needed.join(', ')) + '</p>' : '') + '</div>';
		C.cats.forEach(function (c) {
			var on = s && s.c && c.key in s.c ? !!s.c[c.key] : false;
			rows += '<div class="sss-cat"><div class="sss-cat__h"><label class="sss-cat__l" for="sss-c-' + c.key + '">' + esc(c.label) + '</label>' +
				'<span class="sss-sw"><input type="checkbox" role="switch" id="sss-c-' + c.key + '" data-sss-cat="' + c.key + '"' + (on ? ' checked' : '') + '><span aria-hidden="true"></span></span></div>' +
				'<p>' + esc(c.desc) + '</p>' + (c.services.length ? '<p class="sss-cat__s">Used here: ' + esc(c.services.join(', ')) + '</p>' : '') + '</div>';
		});
		var meta = s && s.id ? '<p class="sss-meta">Your consent ID: <code>' + esc(s.id) + '</code>' + (s.t ? ' · saved ' + esc(new Date(s.t).toLocaleDateString()) : '') + '</p>' : '';
		prefs = el('div', { id: 'sss-prefs', class: 'sss-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'sss-prefs-t' });
		prefs.innerHTML = '<div class="sss-modal__box" tabindex="-1"><button type="button" class="sss-x" data-sss-do="close" aria-label="Close">×</button>' +
			'<p class="sss__t" id="sss-prefs-t">' + esc(T.settings || 'Cookie settings') + '</p><p class="sss__m">Choose which optional cookies ' + esc(C.site) + ' may use. You can change this at any time. ' + policyLinks() + '</p>' +
			rows + meta +
			'<div class="sss__b"><button type="button" class="sss-btn" data-sss-do="save">' + esc(T.save) + '</button>' +
			'<button type="button" class="sss-btn sss-btn--ghost" data-sss-do="all">' + esc(T.accept) + '</button>' +
			'<button type="button" class="sss-btn sss-btn--ghost" data-sss-do="none">' + esc(T.reject) + '</button></div>' +
			'<p class="sss-credit">Retesseo Shield · maintained by <a href="https://dnaie.com" target="_blank" rel="noopener">JustSimplyDnaie</a></p></div>';
		doc.body.appendChild(prefs);
		paint();
		root.classList.add('sss-open');
		prefs.querySelector('.sss-modal__box').focus();
	}
	function closePrefs() {
		if (!prefs) { return; }
		prefs.remove(); prefs = null;
		root.classList.remove('sss-open');
		if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
	}

	doc.addEventListener('click', function (e) {
		var t = e.target;
		var hook = t.closest && t.closest('[data-cookie-settings], a[href$="#cookie-settings"], .sss-settings-link, #sss-float');
		if (hook) { e.preventDefault(); openPrefs(); return; }
		var b = t.closest && t.closest('[data-sss-do]');
		if (!b) { if (prefs && t === prefs) { closePrefs(); } return; }
		var d = b.getAttribute('data-sss-do');
		var src = prefs && prefs.contains(b) ? 'preferences' : 'banner';
		if (d === 'prefs') { openPrefs(); return; }
		if (d === 'close') { closePrefs(); return; }
		if (d === 'all') { hideBanner(); closePrefs(); save(all(true), src); }
		if (d === 'none') { hideBanner(); closePrefs(); save(all(false), src); }
		if (d === 'save') {
			var c = {};
			[].slice.call(prefs.querySelectorAll('[data-sss-cat]')).forEach(function (i) { c[i.getAttribute('data-sss-cat')] = i.checked; });
			hideBanner(); closePrefs(); save(c, 'preferences');
		}
		floating();
	});
	doc.addEventListener('keydown', function (e) {
		if (!prefs) { return; }
		if (e.key === 'Escape') { closePrefs(); return; }
		if (e.key === 'Tab') { // Keep focus inside the dialog.
			var f = [].slice.call(prefs.querySelectorAll('button, input, a[href]')), first = f[0], last = f[f.length - 1];
			if (e.shiftKey && doc.activeElement === first) { e.preventDefault(); last.focus(); } else if (!e.shiftKey && doc.activeElement === last) { e.preventDefault(); first.focus(); }
		}
	});
	// "Show map" / "Show video" inside a held embed.
	window.addEventListener('message', function (e) {
		var d = e.data;
		if (!d || d.sss !== 'allow' || CATS.indexOf(d.cat) < 0) { return; }
		var ok = [].slice.call(doc.querySelectorAll('iframe[data-sss]')).some(function (f) { return f.contentWindow === e.source; });
		if (!ok) { return; }
		var c = {}, s = current() || state;
		CATS.forEach(function (k) { c[k] = !!(s && s.c && s.c[k]); });
		c[d.cat] = true;
		if (!current() && C.mode === 'banner') { hideBanner(); }
		save(c, 'embed');
		floating();
	});

	/* ---------- a way back to the settings, always ---------- */
	function footerLink() {
		if (doc.querySelector('[data-cookie-settings], a[href$="#cookie-settings"], .sss-settings-link')) { return true; }
		if (!C.footer) { return false; }
		var pl = doc.querySelector('footer a[href*="privacy"], .site-footer a[href*="privacy"], #colophon a[href*="privacy"], footer a[href*="cookie"], .site-footer a[href*="cookie"]');
		if (!pl) { return false; }
		var s = el('button', { type: 'button', class: 'sss-settings-link', 'data-cookie-settings': '' });
		s.textContent = C.texts.settings || 'Cookie settings';
		pl.insertAdjacentElement('afterend', s);
		pl.insertAdjacentText('afterend', ' · ');
		return true;
	}
	var hasLink = false;
	function floating() {
		var want = (C.floating || !hasLink) && (current() || C.mode === 'embeds') && CATS.length;
		var f = doc.getElementById('sss-float');
		if (!want) { if (f) { f.remove(); } return; }
		if (f) { return; }
		f = el('button', { type: 'button', id: 'sss-float', 'aria-label': C.texts.settings || 'Cookie settings', title: C.texts.settings || 'Cookie settings' },
			'<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M12 2a10 10 0 1 0 10 10 4 4 0 0 1-5-5 4 4 0 0 1-5-5zm-3.5 7a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zm2 6a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zm6-1a1 1 0 1 1 0 2 1 1 0 0 1 0-2z"/></svg>');
		doc.body.appendChild(f);
		var back = doc.getElementById('sss-back');
		if (back && !back.hidden && getComputedStyle(back).position === 'fixed') { f.style.bottom = '72px'; }
		paint();
	}

	function optional() { // Anything here that needs a choice at all?
		return CATS.some(function (k) { return vendors(k).length || (C.scripts && C.scripts[k]); });
	}
	function account() { // Signed in on a family site: the newer of the account's choice and this browser's wins.
		if (!C.domain || !C.nonce) { return; }
		var a = ok(C.acct) ? C.acct : null;
		if (a && (!state || a.t > state.t)) {
			state = { id: a.id, rev: C.rev, t: a.t, c: a.c, v: a.v && a.v.length ? a.v : null };
			write(state);
			tell(state, 'account', false);
		} else if (state && current() && (!a || state.t > a.t)) {
			tell(state, 'family', true); // Made in this browser while signed out (or on another site): keep it on the account.
		}
	}
	function start() {
		carryOver();
		account();
		hasLink = footerLink();
		if (!current() && gpc() && optional()) { save(all(false), 'gpc'); } // Global Privacy Control: optional cookies off, no banner.
		if (current()) { apply(); } else if (C.mode === 'banner' && optional()) { showBanner(); }
		floating();
		if (location.hash === '#cookie-settings') { openPrefs(); }
		paint();
		try {
			new MutationObserver(paint).observe(root, { attributes: true, attributeFilter: ['class', 'data-theme', 'data-mode', 'data-color-scheme'] });
			if (doc.body) { new MutationObserver(paint).observe(doc.body, { attributes: true, attributeFilter: ['class', 'data-theme', 'data-mode'] }); }
			if (window.matchMedia) { matchMedia('(prefers-color-scheme: dark)').addEventListener('change', paint); }
		} catch (e) {}
	}

	window.SSSConsent = {
		open: openPrefs,
		get: function () { var s = current(); return s ? JSON.parse(JSON.stringify(s.c)) : null; },
		allowed: allowed,
		set: function (c) { save(c, 'preferences'); }
	};
	if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
