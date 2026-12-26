/* Spinix Migration & Backup — admin app (vanilla JS, no build step) */
(function () {
	'use strict';

	var C = window.SpinixConfig || {};
	var root = document.getElementById('spinix-app');
	if (!root) {
		return;
	}
	// Public extension API for add-ons (e.g. Spinix Migration & Backup Pro). Add-ons register views and
	// hooks before the app boots on DOMContentLoaded.
	var Spinix = (window.Spinix = window.Spinix || {});
	Spinix.views = Spinix.views || {};
	Spinix.hooks = Spinix.hooks || {};
	Spinix.successViews = Spinix.successViews || {};
	[
		'backupDialog',
		'backupActions',
		'backupBadges',
		'backupSuccess',
		'dashboard',
		'tools',
		'settings',
		'restoreDialog'
	].forEach(function (k) {
		Spinix.hooks[k] = Spinix.hooks[k] || [];
	});
	function runHooks(name) {
		var args = Array.prototype.slice.call(arguments, 1),
			out = [];
		(Spinix.hooks[name] || []).forEach(function (fn) {
			try {
				var r = fn.apply(null, args);
				if (r) {
					out.push(r);
				}
			} catch (e) {
				if (window.console) {
					console.error('Spinix hook ' + name, e);
				}
			}
		});
		return out;
	}
	var BR = C.branding || {};

	/* ------------------------------------------------------------------ *
	 * Icons
	 * ------------------------------------------------------------------ */
	var P = {
		logo:
			'<path d="M12 3a9 9 0 1 0 9 9h-3a6 6 0 1 1-6-6V3z" fill="#fff" stroke="none"/>' +
			'<path d="M12 8a4 4 0 1 0 4 4h-2.5A1.5 1.5 0 1 1 12 10.5V8z" fill="#fff" stroke="none" opacity=".85"/>' +
			'<path d="M14 3v5l4-2.5z" fill="#fff" stroke="none"/>',
		home: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
		archive:
			'<rect x="3" y="4" width="18" height="5" rx="1.5"/><path d="M5 9v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/>',
		upload: '<path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/>',
		download:
			'<path d="M12 4v12"/><path d="m7 11 5 5 5-5"/><path d="M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/>',
		restore: '<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/>',
		tools: '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z"/>',
		settings:
			'<circle cx="12" cy="12" r="3"/>' +
			'<path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
		pulse: '<path d="M3 12h4l3-8 4 16 3-8h4"/>',
		check: '<path d="m5 12 5 5L20 7"/>',
		x: '<path d="M18 6 6 18M6 6l12 12"/>',
		alert: '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
		info: '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
		db:
			'<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/>' +
			'<path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
		file: '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/>',
		folder: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
		zip: '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/>',
		plug: '<path d="M9 2v6M15 2v6M6 8h12v3a6 6 0 0 1-12 0z"/><path d="M12 17v5"/>',
		palette:
			'<circle cx="12" cy="12" r="9"/><circle cx="7.5" cy="10.5" r="1"/>' +
			'<circle cx="12" cy="7.5" r="1"/><circle cx="16.5" cy="10.5" r="1"/>' +
			'<path d="M12 21a3 3 0 0 1 0-6h1.5a2 2 0 0 0 2-2"/>',
		clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		trash: '<path d="M3 6h18M8 6V4h8v2M6 6l1 14a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-14"/>',
		lock: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
		arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
		refresh: '<path d="M21 12a9 9 0 1 1-2.6-6.4"/><path d="M21 4v5h-5"/>',
		copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
		shield: '<path d="M12 3 4 6v6c0 5 3.5 8.5 8 9 4.5-.5 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
		play: '<path d="M7 4v16l13-8z"/>',
		storage:
			'<rect x="3" y="4" width="18" height="7" rx="2"/>' +
			'<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/>',
		undo: '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
		bolt: '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
		search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
		eye: '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'
	};
	function svg(name, extra) {
		return (
			'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"' +
			(extra || '') +
			'>' +
			(P[name] || '') +
			'</svg>'
		);
	}

	/* ------------------------------------------------------------------ *
	 * DOM helpers
	 * ------------------------------------------------------------------ */
	function h(tag, attrs) {
		var el = document.createElement(tag);
		var kids = Array.prototype.slice.call(arguments, 2);
		attrs = attrs || {};
		Object.keys(attrs).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) {
				return;
			}
			if (k === 'class') {
				el.className = v;
			} else if (k === 'html') {
				el.innerHTML = v;
			} else if (k === 'text') {
				el.textContent = v;
			} else if (k.indexOf('on') === 0 && typeof v === 'function') {
				el.addEventListener(k.slice(2), v);
			} else if (k === 'style' && typeof v === 'object') {
				Object.assign(el.style, v);
			} else {
				el.setAttribute(k, v === true ? '' : v);
			}
		});
		append(el, kids);
		return el;
	}
	function append(el, kids) {
		kids.forEach(function (c) {
			if (c === null || c === undefined || c === false) {
				return;
			}
			if (Array.isArray(c)) {
				append(el, c);
				return;
			}
			el.appendChild(
				typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c
			);
		});
	}
	function icon(name, cls) {
		return h('span', { class: cls || '', html: svg(name), style: { display: 'inline-flex' } });
	}
	function btn(label, opts) {
		opts = opts || {};
		var b = h('button', {
			type: 'button',
			class: 'spx-btn ' + (opts.cls || ''),
			onclick: opts.onclick,
			disabled: opts.disabled,
			title: opts.title
		});
		if (opts.icon) {
			b.insertAdjacentHTML('beforeend', svg(opts.icon));
		}
		if (label) {
			b.appendChild(h('span', null, label));
		}
		return b;
	}
	function esc(s) {
		var d = document.createElement('div');
		d.textContent = s == null ? '' : String(s);
		return d.innerHTML;
	}
	function fmtBytes(n) {
		n = Number(n) || 0;
		var u = ['B', 'KB', 'MB', 'GB', 'TB'],
			i = 0;
		while (n >= 1024 && i < u.length - 1) {
			n /= 1024;
			i++;
		}
		return (i ? n.toFixed(n < 10 ? 1 : 0) : n) + ' ' + u[i];
	}
	function fmtDate(ts) {
		if (!ts) {
			return '—';
		}
		var d = new Date(ts * 1000);
		return (
			d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) +
			', ' +
			d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
		);
	}
	function ago(ts) {
		if (!ts) {
			return 'never';
		}
		var s = Math.max(0, Math.floor(Date.now() / 1000 - ts));
		if (s < 60) {
			return 'just now';
		}
		if (s < 3600) {
			return Math.floor(s / 60) + ' min ago';
		}
		if (s < 86400) {
			return Math.floor(s / 3600) + ' h ago';
		}
		var d = Math.floor(s / 86400);
		return d === 1 ? 'yesterday' : d + ' days ago';
	}
	function fmtDuration(s) {
		s = Math.max(0, Math.round(s));
		if (s < 60) {
			return s + 's';
		}
		var m = Math.floor(s / 60);
		return m + 'm ' + (s % 60) + 's';
	}
	function t(key, fallback) {
		return (C.i18n && C.i18n[key]) || fallback;
	}
	function sleep(ms) {
		return new Promise(function (r) {
			setTimeout(r, ms);
		});
	}

	function toast(msg) {
		var el = h('div', { class: 'spx-toast', role: 'status' });
		el.innerHTML = svg('check');
		el.appendChild(h('span', null, msg));
		document.body.appendChild(el);
		setTimeout(function () {
			el.style.transition = 'opacity .3s';
			el.style.opacity = '0';
			setTimeout(function () {
				el.remove();
			}, 300);
		}, 3200);
	}

	function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		var ta = h('textarea', { style: { position: 'fixed', top: '-1000px' } });
		ta.value = text;
		document.body.appendChild(ta);
		ta.select();
		try {
			document.execCommand('copy');
		} catch (e) {
			/* ignore */
		}
		ta.remove();
		return Promise.resolve();
	}

	function downloadUrl(kind, name) {
		return C.download + '&kind=' + encodeURIComponent(kind) + '&name=' + encodeURIComponent(name);
	}
	function startDownload(kind, name) {
		var a = h('a', { href: downloadUrl(kind, name), style: { display: 'none' } });
		document.body.appendChild(a);
		a.click();
		setTimeout(function () {
			a.remove();
		}, 1000);
	}

	/* ------------------------------------------------------------------ *
	 * Errors in plain English for HTTP-level problems
	 * ------------------------------------------------------------------ */
	var HOST_TIP =
		'If you are not comfortable doing this yourself, click "Copy message for my host" and send it to your hosting provider\'s support team.';
	function stripHtml(s) {
		return String(s || '')
			.replace(/<style[\s\S]*?<\/style>/gi, '')
			.replace(/<script[\s\S]*?<\/script>/gi, '')
			.replace(/<[^>]+>/g, ' ')
			.replace(/\s+/g, ' ')
			.trim();
	}
	function httpError(status, text) {
		var plain = stripHtml(text).slice(0, 800);
		var e = {
			code: 'http_' + status,
			details: 'HTTP ' + status + (plain ? ': ' + plain : ''),
			retryable: false
		};
		if (/Allowed memory size of (\d+)/i.test(text)) {
			var lim = fmtBytes(Number(RegExp.$1));
			return Object.assign(e, {
				title: 'PHP ran out of memory',
				message:
					'The server stopped the operation because PHP used its whole memory allowance (' +
					lim +
					').',
				fix: [
					'Increase the PHP "memory_limit" to at least 256M in your hosting control panel (look for "PHP Options" or "MultiPHP INI Editor").',
					"Or add this line to wp-config.php: define( 'WP_MEMORY_LIMIT', '256M' );",
					'Then click "Try again". Spinix will continue from where it stopped.'
				]
			});
		}
		if (/Maximum execution time of (\d+)/i.test(text)) {
			return Object.assign(e, {
				retryable: true,
				title: 'The server stopped a step because it took too long',
				message: 'PHP has a time limit of ' + RegExp.$1 + ' seconds on this server.',
				fix: [
					'Click "Try again" — Spinix continues where it stopped.',
					'If it keeps happening, increase "max_execution_time" to 60 or more.'
				]
			});
		}
		if (status === 0) {
			return Object.assign(e, {
				retryable: true,
				title: 'Connection to your website was lost',
				message:
					'Your browser could not reach the server. This is usually a short internet or server hiccup.',
				fix: [
					'Check your internet connection.',
					'Click "Try again" — nothing is lost, Spinix continues where it stopped.'
				],
				details: 'Network error (no response)'
			});
		}
		if (status === 403) {
			return Object.assign(e, {
				title: "The server's firewall blocked the request",
				message:
					'Your hosting security firewall (often "ModSecurity", Imunify360 or a security plugin like Wordfence) refused a request from Spinix.',
				fix: [
					"Temporarily disable your security plugin's firewall, or whitelist your own IP address.",
					'Ask your host to whitelist "admin-ajax.php" requests with action "spinix_*" for your site (ModSecurity).',
					HOST_TIP
				]
			});
		}
		if (status === 413) {
			return Object.assign(e, {
				title: 'The server rejected a request because it was too large',
				message: 'The web server limits the size of uploads/requests (HTTP 413).',
				fix: [
					'Spinix reduces the upload piece size automatically — click "Try again".',
					'Or upload the .spinix file with FTP into the Spinix backups folder (shown on the Backups page).'
				]
			});
		}
		if (status === 429) {
			return Object.assign(e, {
				retryable: true,
				title: 'The server asked Spinix to slow down',
				message: 'Your host rate-limited the requests (HTTP 429).',
				fix: ['Wait a minute and click "Try again".']
			});
		}
		if (status === 401) {
			return Object.assign(e, {
				title: 'The website is password protected',
				message:
					'The server asked for a password (HTTP 401), usually from a password-protected folder (basic auth).',
				fix: [
					'Temporarily remove the folder password protection in your hosting control panel and try again.'
				]
			});
		}
		if (status === 404) {
			return Object.assign(e, {
				title: 'The WordPress AJAX handler was not found',
				message:
					'The server answered "not found" (HTTP 404) for the WordPress AJAX address ' +
					C.ajax +
					'.',
				fix: ['Make sure this address is reachable and not blocked by a security plugin.', HOST_TIP]
			});
		}
		if (
			status === 502 ||
			status === 503 ||
			status === 504 ||
			status === 508 ||
			(status >= 520 && status <= 524)
		) {
			return Object.assign(e, {
				retryable: true,
				title: 'The server is busy or timed out',
				message:
					'The server (or a proxy like Cloudflare) did not answer in time (HTTP ' +
					status +
					'). This is usually temporary.',
				fix: [
					'Click "Try again" — Spinix continues where it stopped.',
					'If it keeps happening, ask your host to increase the PHP and proxy timeouts, or try at a quieter time.'
				]
			});
		}
		if (status >= 500) {
			return Object.assign(e, {
				title: 'The server had an internal error',
				message:
					'The server reported an internal error (HTTP ' +
					status +
					'). Usually a PHP fatal error or a server limit.',
				fix: [
					'Click "Try again" — Spinix continues where it stopped.',
					'Check the PHP error log in your hosting control panel for the exact cause.',
					HOST_TIP
				]
			});
		}
		if (text === '-1' || text === '0') {
			return Object.assign(e, {
				title: 'Your login session expired',
				message:
					'WordPress rejected the request because your login session expired or the page is outdated.',
				fix: ['Reload this page (and log in again if asked), then try again.']
			});
		}
		return Object.assign(e, {
			title: 'The server sent an unexpected answer',
			message:
				'Spinix expected data from the server but received something else (HTTP ' +
				status +
				'). Another plugin or the server may be printing errors.',
			fix: [
				'Click "Try again".',
				'Temporarily disable other plugins that might interfere, then retry.',
				HOST_TIP
			]
		});
	}

	/* ------------------------------------------------------------------ *
	 * AJAX
	 * ------------------------------------------------------------------ */
	function api(action, data, opts) {
		opts = opts || {};
		var fd = new FormData();
		fd.append('action', 'spinix_' + action);
		if (!opts.token) {
			fd.append('_nonce', C.nonce);
		}
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (v instanceof Blob) {
				fd.append(k, v, 'chunk.bin');
			} else if (v !== null && typeof v === 'object') {
				fd.append(k, JSON.stringify(v));
			} else if (v !== undefined && v !== null) {
				fd.append(k, v);
			}
		});
		var status = 0;
		return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(
				function (res) {
					status = res.status;
					return res.text();
				},
				function () {
					throw httpError(0, '');
				}
			)
			.then(function (text) {
				var json = null;
				try {
					json = JSON.parse(text);
				} catch (e) {
					var i = text.indexOf('{"success"');
					if (i >= 0) {
						try {
							json = JSON.parse(text.slice(i));
						} catch (e2) {
							json = null;
						}
					}
				}
				if (!json || typeof json !== 'object') {
					throw httpError(status, text);
				}
				if (!json.success) {
					throw json.data && json.data.error ? json.data.error : httpError(status, text);
				}
				return json.data;
			});
	}

	/* ------------------------------------------------------------------ *
	 * Modals
	 * ------------------------------------------------------------------ */
	function modal(opts) {
		var overlay = h('div', { class: 'spx-overlay', role: 'dialog', 'aria-modal': 'true' });
		var box = h('div', { class: 'spx-modal ' + (opts.wide ? 'wide' : '') });
		var head = h('div', { class: 'spx-modal-head' });
		var body = h('div', { class: 'spx-modal-body' });
		var foot = h('div', { class: 'spx-modal-foot' });
		var api2 = {
			el: box,
			body: body,
			foot: foot,
			closable: opts.closable !== false,
			remove: function () {
				overlay.remove();
				document.removeEventListener('keydown', onKey);
			},
			close: function () {
				api2.remove();
				if (opts.onclose) {
					opts.onclose();
				}
			},
			setHead: function (ic, title, sub, tone) {
				head.innerHTML = '';
				head.appendChild(h('div', { class: 'm-ico ' + (tone || ''), html: svg(ic) }));
				head.appendChild(h('div', null, h('h2', null, title), sub ? h('p', null, sub) : null));
				if (api2.closable) {
					var x = btn('', {
						cls: 'ghost icon spx-modal-close',
						icon: 'x',
						onclick: api2.close,
						title: 'Close'
					});
					head.appendChild(x);
				}
			}
		};
		// Popups only close with their X button (or their own Cancel/Close buttons),
		// never by clicking outside or pressing Escape, so no choices are lost by accident.
		function onKey() {}
		document.addEventListener('keydown', onKey);
		api2.setHead(opts.icon || 'info', opts.title || '', opts.sub || '', opts.tone);
		box.appendChild(head);
		box.appendChild(body);
		box.appendChild(foot);
		overlay.appendChild(box);
		document.body.appendChild(overlay);
		return api2;
	}

	function hostMessage(err) {
		return (
			'Hello,\n\nI am getting this error on my WordPress website ' +
			C.home +
			' while using the Spinix Migration & Backup plugin:\n\n' +
			err.title +
			'\n' +
			err.message +
			'\n\nTechnical details:\n' +
			(err.details || '(none)') +
			'\n\nPHP version: ' +
			C.php +
			'\n\nSuggested fixes:\n- ' +
			(err.fix || []).join('\n- ') +
			'\n\nCould you please help me fix this? Thank you!'
		);
	}

	/**
	 * Show an error in plain English. Resolves with the chosen action.
	 */
	function showError(err, opts) {
		opts = opts || {};
		return new Promise(function (resolve) {
			var m = modal({
				icon: 'alert',
				tone: 'bad',
				title: err.title || 'Something went wrong',
				closable: !!opts.closable,
				onclose: function () {
					resolve('close');
				}
			});
			var b = m.body;
			b.appendChild(h('p', { style: { fontSize: '14.5px' } }, err.message || ''));
			if (opts.note) {
				b.appendChild(
					h('div', {
						class: 'spx-alert ' + (opts.noteTone || 'info') + ' spx-mt',
						html: svg('info') + '<div>' + esc(opts.note) + '</div>'
					})
				);
			}
			if (err.fix && err.fix.length) {
				b.appendChild(h('h4', { class: 'spx-mt' }, 'How to fix it'));
				var ol = h('ol', { class: 'spx-fix' });
				err.fix.forEach(function (f) {
					ol.appendChild(h('li', null, f));
				});
				b.appendChild(ol);
			}
			if (err.details) {
				var d = h(
					'details',
					{ class: 'spx-details' },
					h('summary', null, 'Technical details (for your host)'),
					h('div', { class: 'inner' }, h('pre', { class: 'spx-pre' }, err.details))
				);
				b.appendChild(d);
			}
			function done(v) {
				return function () {
					m.remove();
					resolve(v);
				};
			}
			var copy = btn('Copy message for my host', {
				icon: 'copy',
				onclick: function () {
					copyText(hostMessage(err)).then(function () {
						toast('Message copied — paste it into an email or support ticket.');
					});
				}
			});
			m.foot.appendChild(copy);
			m.foot.appendChild(h('span', { style: { flex: '1' } }));
			(opts.extra || []).forEach(function (x) {
				m.foot.appendChild(btn(x.label, { cls: x.cls || '', icon: x.icon, onclick: done(x.value) }));
			});
			if (opts.retry !== false) {
				m.foot.appendChild(
					btn(opts.retryLabel || 'Try again', {
						cls: 'primary',
						icon: 'refresh',
						onclick: done('retry')
					})
				);
			} else {
				m.foot.appendChild(btn('Close', { cls: 'primary', onclick: done('close') }));
			}
		});
	}

	function confirmBox(title, message, okLabel, tone) {
		return new Promise(function (resolve) {
			var m = modal({
				icon: tone === 'bad' ? 'trash' : 'info',
				tone: tone,
				title: title,
				onclose: function () {
					resolve(false);
				}
			});
			m.body.appendChild(h('p', null, message));
			m.foot.appendChild(
				btn('Cancel', {
					onclick: function () {
						m.close();
					}
				})
			);
			m.foot.appendChild(
				btn(okLabel || 'OK', {
					cls: tone === 'bad' ? 'danger' : 'primary',
					onclick: function () {
						m.remove();
						resolve(true);
					}
				})
			);
		});
	}

	/* ------------------------------------------------------------------ *
	 * Job runner with live progress
	 * ------------------------------------------------------------------ */
	var TITLES = {
		backup: [
			'archive',
			'Creating backup',
			'Your website keeps working normally while Spinix backs it up.'
		],
		restore: ['restore', 'Restoring website', 'Spinix is restoring the backup onto this website.'],
		rollback: ['undo', 'Undoing last restore', 'Putting your previous website back.'],
		export: ['download', 'Preparing download', 'Spinix is preparing your file.'],
		verify: ['shield', 'Verifying backup', 'Checking every part of the backup for damage.']
	};

	function Runner(status, token, opts) {
		this.opts = opts || {};
		this.s = status;
		this.token = token || status.token || null;
		this.stopped = false;
		this.started = Date.now() - (status.elapsed || 0) * 1000;
		this.isRestore = status.type === 'restore' || status.type === 'rollback';
	}
	Runner.prototype.open = function () {
		var self = this,
			ti = this.opts.title ||
				TITLES[this.s.type] || ['bolt', 'Working…', 'Please keep this tab open until it finishes.'];
		this.m = modal({ icon: ti[0], title: ti[1], sub: ti[2], closable: false, wide: true });
		var body = this.m.body;
		if (this.isRestore) {
			body.appendChild(
				h('div', {
					class: 'spx-alert bad pulse',
					style: { marginBottom: '18px' },
					html:
						svg('alert') +
						'<div>' +
						'<b>Do not close this tab or browser window until the restore finishes.</b>If you close it, the restore stops and your website may be left incomplete or broken. If that happens, come back to this page and Spinix will offer to finish the restore.</div>'
				})
			);
		}
		this.ringVal = null;
		var ring = h('div', {
			class: 'spx-ring',
			html:
				'<svg viewBox="0 0 120 120"><defs><linearGradient id="spxGrad" x1="0" y1="0" x2="1" y2="1">' +
				'<stop offset="0" stop-color="#5b4dff"/><stop offset="1" stop-color="#8b5cf6"/>' +
				'</linearGradient></defs>' +
				'<circle class="track" cx="60" cy="60" r="52" fill="none" stroke-width="10"/>' +
				'<circle class="val" cx="60" cy="60" r="52" fill="none" stroke-width="10" stroke-dasharray="326.7" stroke-dashoffset="326.7"/>' +
				'</svg><div class="num"><div><b>0%</b><small>overall</small></div></div>'
		});
		this.ring = ring;
		this.stagesEl = h('div', { class: 'spx-stages' });
		body.appendChild(h('div', { class: 'spx-progress-top' }, ring, this.stagesEl));
		this.msgEl = h('div', { class: 'spx-progress-msg' }, 'Starting…');
		body.appendChild(this.msgEl);
		this.footLeft = h('span', { class: 'left' }, '');
		this.m.foot.appendChild(this.footLeft);
		if (this.s.cancellable) {
			this.cancelBtn = btn('Cancel', {
				icon: 'x',
				onclick: function () {
					self.cancel();
				}
			});
			this.m.foot.appendChild(this.cancelBtn);
		}
		this.timer = setInterval(function () {
			self.footLeft.textContent = 'Elapsed ' + fmtDuration((Date.now() - self.started) / 1000);
		}, 1000);
		this.unload = function (e) {
			if (self.stopped) {
				return;
			}
			e.preventDefault();
			e.returnValue = self.isRestore
				? t('leaveWarning', 'A restore is running.')
				: t('leaveBackup', 'An operation is running.');
			return e.returnValue;
		};
		window.addEventListener('beforeunload', this.unload);
		this.render(this.s);
	};
	Runner.prototype.render = function (s) {
		this.s = s;
		var pct = Math.max(0, Math.min(100, Number(s.percent) || 0));
		var c = this.ring.querySelector('.val');
		c.setAttribute('stroke-dashoffset', String(326.7 * (1 - pct / 100)));
		this.ring.querySelector('b').textContent = Math.floor(pct) + '%';
		var el = this.stagesEl;
		el.innerHTML = '';
		(s.stages || []).forEach(function (st) {
			var ic =
				st.status === 'done'
					? svg('check')
					: st.status === 'active'
						? '<span class="spx-spinner sm"></span>'
						: st.status === 'skipped'
							? svg('x')
							: '';
			var row = h(
				'div',
				{ class: 'spx-stage ' + st.status },
				h('div', { class: 's-ico', html: ic }),
				h('div', { class: 's-label' }, st.label + (st.status === 'skipped' ? ' (skipped)' : '')),
				h('div', { class: 's-pct' }, st.status === 'pending' ? '' : st.progress + '%')
			);
			if (st.status === 'active') {
				row.appendChild(
					h('div', { class: 'spx-bar anim' }, h('i', { style: { width: st.progress + '%' } }))
				);
			}
			el.appendChild(row);
		});
		if (s.message) {
			this.msgEl.textContent = s.message;
		}
	};
	Runner.prototype.call = function () {
		if (this.isRestore) {
			return api('restore_step', { id: this.s.id, spinix_token: this.token }, { token: true });
		}
		return api('step', { id: this.s.id });
	};
	Runner.prototype.cancel = function () {
		var self = this;
		this.cancelRequested = true;
		if (this.cancelBtn) {
			this.cancelBtn.disabled = true;
			this.cancelBtn.querySelector('span').textContent = 'Cancelling…';
		}
		this.msgEl.textContent = 'Cancelling after the current step…';
		return self.pending;
	};
	Runner.prototype.run = function () {
		var self = this;
		this.open();
		return new Promise(function (resolve) {
			self.resolve = resolve;
			self.loop();
		});
	};
	Runner.prototype.finish = function (result) {
		this.stopped = true;
		clearInterval(this.timer);
		window.removeEventListener('beforeunload', this.unload);
		if (this.resolve) {
			this.resolve(result);
		}
	};
	Runner.prototype.loop = async function () {
		var self = this,
			attempt = 0;
		while (!this.stopped) {
			if (this.cancelRequested && !this.isRestore) {
				try {
					await api('cancel', { id: this.s.id });
				} catch (e) {
					/* ignore */
				}
				this.m.closable = true;
				this.m.close();
				toast('Operation cancelled. Partial files were removed.');
				this.finish({ status: 'cancelled' });
				return;
			}
			var s;
			try {
				this.pending = this.call();
				s = await this.pending;
				attempt = 0;
			} catch (err) {
				if (err && err.retryable && attempt < 6) {
					attempt++;
					var wait = [2, 4, 8, 15, 30, 30][attempt - 1];
					for (var i = wait; i > 0 && !this.stopped; i--) {
						this.msgEl.textContent =
							(err.title || 'Connection problem') +
							' — retrying automatically in ' +
							i +
							's (attempt ' +
							attempt +
							' of 6)…';
						await sleep(1000);
					}
					continue;
				}
				// A PHP fatal may have been recorded by the server: fetch the plain-English version.
				if (!this.isRestore && err && /^http_/.test(err.code || '')) {
					try {
						var st = await api('status', { id: this.s.id });
						if (st && st.error) {
							err = st.error;
						}
					} catch (e2) {
						/* keep original */
					}
				}
				var choice = await this.ask(err);
				if (choice === 'stop') {
					return;
				}
				attempt = 0;
				continue;
			}
			this.render(s);
			if (s.status === 'done') {
				this.success(s);
				return;
			}
			if (s.status === 'cancelled') {
				this.m.closable = true;
				this.m.close();
				this.finish(s);
				return;
			}
			if (s.status === 'paused' && s.error) {
				var c = await this.ask(s.error, s);
				if (c === 'stop') {
					return;
				}
			}
		}
	};
	Runner.prototype.ask = async function (err, s) {
		var self = this,
			extra = [];
		s = s || this.s;
		var note = null;
		if (this.isRestore) {
			if (s.abortable) {
				extra.push({ label: 'Stop restore (keep my current site)', value: 'abort', icon: 'x' });
				note =
					'Your live website has NOT been changed yet. Fix the problem and click "Try again", or stop the restore.';
			} else if (s.type === 'restore') {
				note =
					'The restore is in its final stage. Please fix the problem and click "Try again" to complete it — do not leave this page.';
			}
		} else {
			extra.push({ label: 'Cancel operation', value: 'cancel', icon: 'x' });
			note = 'Nothing is lost: Spinix continues exactly where it stopped when you click "Try again".';
		}
		var choice = await showError(err, {
			extra: extra,
			note: note,
			noteTone: this.isRestore && !s.abortable ? 'warn' : 'info'
		});
		if (choice === 'abort') {
			try {
				var r = await api('restore_abort', { id: s.id, spinix_token: this.token }, { token: true });
				this.m.closable = true;
				this.m.close();
				toast('Restore stopped. Your website was not changed.');
				this.finish(r);
			} catch (e) {
				await showError(e, { retry: false });
			}
			return 'stop';
		}
		if (choice === 'cancel') {
			this.cancelRequested = true;
			return 'retry';
		}
		this.msgEl.textContent = 'Retrying…';
		return 'retry';
	};
	Runner.prototype.success = function (s) {
		var self = this,
			r = s.result || {},
			m = this.m;
		if (this.opts.chain) {
			// The caller continues with another step: no success screen.
			m.remove();
			this.finish(s);
			return;
		}
		this.finish(s);
		m.closable = true;
		if (Spinix.successViews[s.type]) {
			m.body.innerHTML = '';
			m.foot.innerHTML = '';
			Spinix.successViews[s.type](s, m, fmtDuration(Date.now() / 1000 - this.started / 1000));
			if (self.onDone) {
				self.onDone(s);
			}
			return;
		}
		m.setHead(
			'check',
			s.type === 'restore'
				? 'Website restored'
				: s.type === 'rollback'
					? 'Previous website restored'
					: s.type === 'verify'
						? 'Backup verified'
						: s.type === 'repair'
							? 'Backup repaired'
						: s.type === 'export'
							? 'Your download is ready'
							: 'Backup complete',
			'Finished in ' + fmtDuration(Date.now() / 1000 - this.started / 1000),
			'ok'
		);
		var b = m.body;
		b.innerHTML = '';
		m.foot.innerHTML = '';
		var hero = h('div', { class: 'spx-success-hero' }, h('div', { class: 'big', html: svg('check') }));
		b.appendChild(hero);
		if (s.type === 'backup') {
			hero.appendChild(h('h3', null, r.file));
			hero.appendChild(
				h(
					'p',
					null,
					r.size_h +
						' · ' +
						Number(r.files || 0).toLocaleString() +
						' files · ' +
						Number(r.db_rows || 0).toLocaleString() +
						' database rows' +
						(r.encrypted ? ' · encrypted' : '')
				)
			);
			m.foot.appendChild(
				btn('Close', {
					onclick: function () {
						m.close();
					}
				})
			);
			m.foot.appendChild(
				btn('Download backup', {
					cls: 'primary',
					icon: 'download',
					onclick: function () {
						startDownload('backup', r.file);
					}
				})
			);
			runHooks('backupSuccess', s, m, b);
		} else if (s.type === 'export') {
			hero.appendChild(h('h3', null, r.download));
			hero.appendChild(h('p', null, r.size_h + ' — the download starts automatically.'));
			m.foot.appendChild(
				btn('Close', {
					onclick: function () {
						m.close();
					}
				})
			);
			m.foot.appendChild(
				btn('Download again', {
					cls: 'primary',
					icon: 'download',
					onclick: function () {
						startDownload('export', r.download);
					}
				})
			);
			startDownload('export', r.download);
		} else if (s.type === 'verify' || s.type === 'repair') {
			hero.appendChild(h('h3', null, s.type === 'repair' ? 'The backup is repaired and ready to restore' : 'The backup is intact'));
			hero.appendChild(h('p', null, r.summary));
			m.foot.appendChild(
				btn('Close', {
					cls: 'primary',
					onclick: function () {
						m.close();
					}
				})
			);
		} else {
			hero.appendChild(
				h(
					'h3',
					null,
					s.type === 'restore'
						? 'Your website has been restored successfully'
						: 'Your previous website is back'
				)
			);
			if (r.from) {
				hero.appendChild(
					h(
						'p',
						null,
						'Restored from ' +
							r.from +
							' to ' +
							r.home +
							'. All links were updated automatically.'
					)
				);
			}
			if (r.disabled && r.disabled.length) {
				var dl = h('div', { class: 'spx-linklist' });
				r.disabled.forEach(function (x) {
					dl.appendChild(
						h(
							'div',
							null,
							h(
								'b',
								{ style: { display: 'inline' } },
								(x.kind === 'plugin' ? 'Plugin: ' : x.kind === 'theme' ? 'Theme: ' : '') +
									x.name
							),
							h(
								'div',
								{ class: 'spx-muted', style: { fontSize: '12px', wordBreak: 'break-word' } },
								x.why
							)
						)
					);
				});
				var dbox = h('div', { class: 'spx-alert warn spx-mt', style: { textAlign: 'left' } });
				dbox.innerHTML = svg('alert');
				dbox.appendChild(
					h(
						'div',
						{ style: { flex: '1', minWidth: 0 } },
						h(
							'b',
							null,
							'Spinix switched off ' +
								r.disabled.length +
								' item' +
								(r.disabled.length > 1 ? 's' : '') +
								' that crashed on this server'
						),
						h(
							'div',
							null,
							"After restoring, Spinix tested the site and found code that does not work on this server — usually a hosting company's own plugin (for example Hostinger, GoDaddy or WP Engine tools) that only runs on their servers. It was deactivated so your site and wp-admin keep working. Nothing was deleted; you can re-activate it from the Plugins page if you need it."
						),
						dl
					)
				);
				b.appendChild(dbox);
			}
			b.appendChild(
				h('div', {
					class: 'spx-alert info spx-mt',
					html:
						svg('info') +
						'<div>' +
						'<b>Please log in again.</b>The user accounts now come from the restored database. Log in with the username and password of the ' +
						(s.type === 'restore' ? 'site the backup was made from' : 'previous site') +
						'.' +
						(s.type === 'restore'
							? ' Made a mistake? You can undo this restore from the Spinix dashboard.'
							: '') +
						'</div>'
				})
			);
			m.foot.appendChild(
				btn('Visit site', {
					icon: 'eye',
					onclick: function () {
						window.open(r.home, '_blank');
					}
				})
			);
			m.foot.appendChild(
				btn('Log in', {
					cls: 'primary',
					icon: 'arrow',
					onclick: function () {
						window.location.href = r.login;
					}
				})
			);
		}
		if (s.warnings && s.warnings.length) {
			var list = h('div', { class: 'spx-mini-list' });
			s.warnings.forEach(function (w) {
				list.appendChild(
					h(
						'div',
						{ class: 'spx-tl' },
						h('div', { class: 'dot', html: svg('alert') }),
						h('div', { class: 's', style: { whiteSpace: 'normal' } }, w)
					)
				);
			});
			b.appendChild(
				h(
					'details',
					{ class: 'spx-details' },
					h(
						'summary',
						null,
						s.warnings.length +
							' warning' +
							(s.warnings.length > 1 ? 's' : '') +
							' — some items need your attention'
					),
					h('div', { class: 'inner' }, list)
				)
			);
		}
		if (self.onDone) {
			self.onDone(s);
		}
	};

	function runJob(status, token, opts) {
		if (state.runner) {
			return Promise.resolve(null);
		}
		var r = new Runner(status, token, opts);
		state.runner = r;
		r.onDone = function () {
			if (state.refresh) {
				state.refresh();
			}
		};
		return r.run().then(function (res) {
			state.runner = null;
			refreshCount();
			if (state.refresh) {
				state.refresh();
			}
			return res;
		});
	}

	function refreshCount() {
		return api('backups').then(
			function (d) {
				setBackupCount((d.backups || []).length);
			},
			function () {
				/* logged out after a restore */
			}
		);
	}

	function startJob(type, options, force, runOpts) {
		return api('start', { type: type, options: options || {}, force: force ? 1 : '' }).then(
			function (s) {
				return runJob(s, s.token, runOpts);
			},
			function (err) {
				if (err && err.code === 'job_locked') {
					return showError(err, {
						retry: false,
						extra: [{ label: 'Open running operation', value: 'open', cls: 'primary' }]
					}).then(function (c) {
						if (c === 'open') {
							resumeActive();
						}
					});
				}
				return showError(err, { retry: false });
			}
		);
	}

	function resumeActive() {
		return api('overview').then(function (o) {
			if (o.active) {
				return runJob(o.active, o.active.token);
			}
			toast('Nothing is running right now.');
		});
	}

	/* ------------------------------------------------------------------ *
	 * App shell
	 * ------------------------------------------------------------------ */
	var state = { view: C.view || 'dashboard', overview: null, refresh: null };
	var NAV = C.nav || [
		['dashboard', 'home', 'Dashboard'],
		['backups', 'archive', 'Backups'],
		['import', 'upload', 'Import / Restore'],
		['tools', 'tools', 'Downloads & Tools'],
		['settings', 'clock', 'Schedule & Settings'],
		['health', 'pulse', 'System Health']
	];
	var main, healthChip;

	function shell() {
		root.innerHTML = '';
		var header = h('div', { class: 'spx-header' });
		var top = h(
			'div',
			{ class: 'spx-header-top' },
			h('div', {
				class: 'spx-logo',
				html: BR.logo
					? /^(https?:|data:)/.test(BR.logo)
						? '<img src="' + esc(BR.logo) + '" alt="">'
						: BR.logo
					: '<svg viewBox="0 0 24 24">' + P.logo + '</svg>'
			}),
			h(
				'div',
				{ class: 'spx-brand' },
				h('h1', null, BR.name || 'Spinix Migration & Backup'),
				h('span', null, BR.tagline || 'Backup · Migrate · Restore')
			),
			BR.show_version === false
				? null
				: h(
						'span',
						{ class: 'spx-pill' },
						'v' + C.version + (C.proVersion ? ' · Pro ' + C.proVersion : '')
					)
		);
		if (BR.color) {
			root.style.setProperty('--spx-brand', BR.color);
			root.style.setProperty('--spx-brand-2', BR.color2 || BR.color);
		}
		healthChip = h(
			'span',
			{
				class: 'spx-pill spx-health-chip',
				title: 'System health',
				onclick: function () {
					go('health');
				}
			},
			h('span', { class: 'dot' }),
			'Health …'
		);
		top.appendChild(h('div', { class: 'spx-header-right' }, healthChip));
		header.appendChild(top);
		var nav = h('nav', { class: 'spx-nav', 'aria-label': 'Spinix' });
		NAV.forEach(function (n) {
			var a = h('a', {
				href: C.urls[n[0]] || '#',
				class: state.view === n[0] ? 'active' : '',
				'data-view': n[0],
				html:
					svg(n[1]) +
					'<span>' +
					esc(n[2]) +
					'</span>' +
					(n[0] === 'backups'
						? '<span class="spx-count">' + (parseInt(C.backupCount, 10) || 0) + '</span>'
						: '')
			});
			a.addEventListener('click', function (e) {
				if (e.metaKey || e.ctrlKey) {
					return;
				}
				e.preventDefault();
				go(n[0]);
			});
			nav.appendChild(a);
		});
		header.appendChild(nav);
		root.appendChild(header);
		main = h('div', { class: 'spx-main' });
		root.appendChild(main);
	}

	function go(view) {
		state.view = view;
		root.querySelectorAll('.spx-nav a').forEach(function (a) {
			a.classList.toggle('active', a.getAttribute('data-view') === view);
		});
		if (C.urls[view] && window.history && history.replaceState) {
			history.replaceState(null, '', C.urls[view]);
		}
		syncWpMenu(view);
		render();
	}
	function syncWpMenu(view) {
		var url = C.urls[view];
		if (!url) {
			return;
		}
		document.querySelectorAll('#adminmenu .wp-submenu a').forEach(function (a) {
			var li = a.parentNode;
			if (a.href === url) {
				li.classList.add('current');
				a.classList.add('current');
			} else if (a.href.indexOf('page=spinix') > -1) {
				li.classList.remove('current');
				a.classList.remove('current');
			}
		});
	}

	function loading() {
		main.innerHTML = '';
		main.appendChild(h('div', { class: 'spx-boot' }, h('div', { class: 'spx-spinner' })));
	}

	function render() {
		var views = {
			dashboard: viewDashboard,
			backups: viewBackups,
			import: viewImport,
			tools: viewTools,
			settings: viewSettings,
			health: viewHealth
		};
		state.refresh = null;
		loading();
		if (Spinix.views[state.view]) {
			main.innerHTML = '';
			try {
				Spinix.views[state.view](main);
			} catch (e) {
				failView({
					title: 'This page could not be displayed',
					message: String((e && e.message) || e)
				});
			}
			return;
		}
		(views[state.view] || viewDashboard)();
	}

	function pageTitle(title, sub, actions) {
		return h(
			'div',
			{ class: 'spx-section-title spx-page-title', style: { marginTop: 0 } },
			h('div', null, h('h2', null, title), sub ? h('p', null, sub) : null),
			actions ? h('div', { class: 'spx-actions' }, actions) : null
		);
	}

	/* Backup count badges: the "Backups" tab and the WordPress admin menu item. */
	function setBackupCount(n) {
		n = Math.max(0, parseInt(n, 10) || 0);
		C.backupCount = n;
		var tab = root.querySelector('.spx-nav a[data-view=backups] .spx-count');
		if (tab) {
			tab.textContent = String(n);
			tab.setAttribute('aria-label', n + (n === 1 ? ' backup' : ' backups'));
		}
		document.querySelectorAll('#adminmenu .spinix-count').forEach(function (el) {
			el.textContent = String(n);
		});
	}

	function updateHealthChip(summary) {
		if (!summary || !healthChip) {
			return;
		}
		healthChip.className =
			'spx-pill spx-health-chip ' + (summary.fail ? 'bad' : summary.warn ? 'warn' : '');
		healthChip.lastChild.textContent = 'Health ' + summary.score + '%';
	}

	function loadOverview() {
		return api('overview').then(function (o) {
			state.overview = o;
			updateHealthChip(o.health);
			setBackupCount(o.count);
			return o;
		});
	}

	function failView(err) {
		main.innerHTML = '';
		main.appendChild(
			h(
				'div',
				{ class: 'spx-card' },
				h('div', {
					class: 'spx-alert bad',
					html:
						svg('alert') +
						'<div><b>' +
						esc(err.title || 'Error') +
						'</b>' +
						esc(err.message || '') +
						'</div>'
				}),
				h(
					'div',
					{ class: 'spx-mt' },
					btn('Try again', { cls: 'primary', icon: 'refresh', onclick: render })
				)
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Dashboard
	 * ------------------------------------------------------------------ */
	function stat(ic, label, value, hint) {
		return h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-stat' },
				h('div', { class: 'ico', html: svg(ic) }),
				h(
					'div',
					null,
					h('div', { class: 'label' }, label),
					h('div', { class: 'value' }, value),
					hint ? h('div', { class: 'hint' }, hint) : null
				)
			)
		);
	}

	function activeBanner(a) {
		if (!a) {
			return null;
		}
		var isRestore = a.type === 'restore' || a.type === 'rollback';
		var label =
			{
				backup: 'backup',
				restore: 'restore',
				rollback: 'undo',
				export: 'export',
				verify: 'verification'
			}[a.type] || a.type;
		var box = h('div', {
			class: 'spx-alert ' + (isRestore ? 'bad pulse' : 'warn'),
			style: { marginBottom: '18px', alignItems: 'center' }
		});
		box.innerHTML = svg('alert');
		box.appendChild(
			h(
				'div',
				{ style: { flex: '1' } },
				h(
					'b',
					null,
					isRestore
						? 'A restore was interrupted and must be completed'
						: 'An unfinished ' + label + ' was found'
				),
				isRestore
					? 'Click "Finish restore" to complete it now. Your site may not work correctly until it is finished.'
					: 'It stopped at ' +
							Math.floor(a.percent) +
							'%. You can resume exactly where it stopped, or discard it.'
			)
		);
		var acts = h('div', { class: 'spx-actions' });
		acts.appendChild(
			btn(isRestore ? 'Finish restore' : 'Resume', {
				cls: 'primary',
				icon: 'play',
				onclick: function () {
					runJob(a, a.token);
				}
			})
		);
		if (!isRestore) {
			acts.appendChild(
				btn('Discard', {
					icon: 'trash',
					onclick: function () {
						api('discard', { id: a.id }).then(function () {
							toast('Discarded.');
							render();
						});
					}
				})
			);
		} else if (a.abortable) {
			acts.appendChild(
				btn('Stop restore', {
					icon: 'x',
					onclick: function () {
						api('discard', { id: a.id }).then(function () {
							toast('Restore stopped. Your site was not changed.');
							render();
						});
					}
				})
			);
		}
		box.appendChild(acts);
		return box;
	}

	function viewDashboard() {
		state.refresh = viewDashboard;
		loadOverview().then(function (o) {
			main.innerHTML = '';
			var ab = activeBanner(o.active);
			if (ab) {
				main.appendChild(ab);
			}
			if (o.rollback) {
				var rb = h('div', {
					class: 'spx-alert info',
					style: { marginBottom: '18px', alignItems: 'center' }
				});
				rb.innerHTML = svg('undo');
				rb.appendChild(
					h(
						'div',
						{ style: { flex: '1' } },
						h('b', null, 'Undo is available for your last restore'),
						'Restored ' +
							ago(o.rollback.time) +
							' from ' +
							o.rollback.from +
							'. If something is not right, you can put the previous website back.'
					)
				);
				rb.appendChild(
					h(
						'div',
						{ class: 'spx-actions' },
						btn('Undo restore', {
							icon: 'undo',
							onclick: function () {
								confirmBox(
									'Undo the last restore?',
									'Your website (files and database) will go back to exactly how it was before the restore. You will need to log in again.',
									'Undo restore'
								).then(function (ok) {
									if (ok) {
										startJob('rollback', {});
									}
								});
							}
						}),
						btn('Delete undo data', {
							cls: 'ghost',
							icon: 'trash',
							onclick: function () {
								confirmBox(
									'Delete undo data?',
									'This frees disk space but you will no longer be able to undo the last restore.',
									'Delete',
									'bad'
								).then(function (ok) {
									if (ok) {
										api('rollback_discard').then(function () {
											toast('Undo data deleted.');
											render();
										});
									}
								});
							}
						})
					)
				);
				main.appendChild(rb);
			}
			var hero = h(
				'div',
				{ class: 'spx-hero' },
				h(
					'div',
					null,
					h('h2', null, 'Back up or move your website in one click'),
					h(
						'p',
						null,
						'Spinix packs your entire site — every file, the full database and all settings — into one .spinix file. Restore it here or on any other domain; links and permalinks are updated automatically.'
					)
				),
				h(
					'div',
					{ class: 'spx-actions' },
					btn('Create backup', { cls: 'primary lg', icon: 'archive', onclick: backupDialog }),
					btn('Import', {
						cls: 'lg',
						icon: 'upload',
						onclick: function () {
							go('import');
						}
					})
				)
			);
			main.appendChild(hero);
			var last = o.last;
			main.appendChild(
				h(
					'div',
					{ class: 'spx-grid cols-4 spx-mt' },
					stat('archive', 'Backups', String(o.count), o.used_h + ' on disk'),
					stat(
						'clock',
						'Last backup',
						last ? ago(last.created) : 'Never',
						last ? fmtDate(last.created) : 'Create your first backup'
					),
					stat(
						'shield',
						'Health score',
						o.health.score + '%',
						o.health.fail
							? o.health.fail + ' problem(s) to fix'
							: o.health.warn
								? o.health.warn + ' warning(s)'
								: 'All systems go'
					),
					stat(
						'bolt',
						'Auto backups',
						o.settings.schedule === 'off'
							? 'Off'
							: o.settings.schedule.replace('twicedaily', 'twice daily'),
						o.next_run ? 'Next ' + fmtDate(o.next_run) : 'Turn on in Schedule & Settings'
					)
				)
			);

			var grid = h('div', { class: 'spx-grid split spx-mt' });
			var recent = h(
				'div',
				{ class: 'spx-card' },
				h(
					'div',
					{ class: 'spx-card-head' },
					h('h2', null, 'Recent backups'),
					h(
						'div',
						{ class: 'actions' },
						btn('View all', {
							cls: 'sm',
							onclick: function () {
								go('backups');
							}
						})
					)
				)
			);
			recent.appendChild(backupList(o.backups.slice(0, 5), true));
			grid.appendChild(recent);
			var side = h('div', { class: 'spx-grid' });
			var quick = h(
				'div',
				{ class: 'spx-card' },
				h('div', { class: 'spx-card-head' }, h('h2', null, 'Quick downloads'))
			);
			quick.appendChild(
				h(
					'div',
					{ class: 'spx-list' },
					quickRow('db', 'Database only', 'MySQL dump (.sql)', function () {
						startJob('export', { kind: 'database', gzip: false });
					}),
					quickRow('zip', 'Website files', 'All files as .zip', function () {
						startJob('export', { kind: 'files', scope: 'all' });
					}),
					quickRow('plug', 'A plugin or theme', 'Single .zip download', function () {
						go('tools');
					})
				)
			);
			side.appendChild(quick);
			var hist = h(
				'div',
				{ class: 'spx-card' },
				h('div', { class: 'spx-card-head' }, h('h2', null, 'Activity'))
			);
			hist.appendChild(historyList(o.history));
			side.appendChild(hist);
			grid.appendChild(side);
			main.appendChild(grid);
			runHooks('dashboard', main, o);
			if (BR.show_footer !== false) {
				main.appendChild(
					h(
						'div',
						{ class: 'spx-footer' },
						(BR.name || 'Spinix Migration & Backup') + ' ' + C.version + ' · Backups folder: ',
						h('code', null, o.folder)
					)
				);
			}
		}, failView);
	}

	function quickRow(ic, title, sub, fn) {
		return h(
			'div',
			{ class: 'spx-row' },
			h('div', { class: 'file-ico', html: svg(ic) }),
			h('div', { class: 'meta' }, h('div', { class: 'title' }, title), h('div', { class: 'sub' }, sub)),
			h(
				'div',
				{ class: 'actions' },
				btn('', { cls: 'sm icon', icon: 'download', onclick: fn, title: 'Download' })
			)
		);
	}

	function historyList(list) {
		var wrap = h('div', { class: 'spx-timeline' });
		if (!list || !list.length) {
			wrap.appendChild(h('p', { class: 'spx-muted' }, 'No activity yet.'));
			return wrap;
		}
		var names = {
			backup: 'Backup',
			restore: 'Restore',
			rollback: 'Undo restore',
			export: 'Download',
			verify: 'Verification'
		};
		list.slice(0, 8).forEach(function (e) {
			var ok = e.status === 'done';
			wrap.appendChild(
				h(
					'div',
					{ class: 'spx-tl' },
					h('div', { class: 'dot ' + (ok ? 'ok' : 'bad'), html: svg(ok ? 'check' : 'x') }),
					h(
						'div',
						{ style: { minWidth: 0 } },
						h(
							'div',
							{ class: 't' },
							(names[e.type] || e.type) + (ok ? '' : ' (' + e.status + ')')
						),
						h(
							'div',
							{ class: 's' },
							e.summary || (e.duration ? 'in ' + fmtDuration(e.duration) : '')
						)
					),
					h('div', { class: 'when' }, ago(e.time))
				)
			);
		});
		return wrap;
	}

	/* ------------------------------------------------------------------ *
	 * Backups list
	 * ------------------------------------------------------------------ */
	function backupList(list, compact) {
		var wrap = h('div', { class: 'spx-list' });
		if (!list.length) {
			wrap.appendChild(
				h(
					'div',
					{ class: 'spx-empty' },
					h('div', { class: 'big', html: svg('archive') }),
					h('h3', null, 'No backups yet'),
					h('p', null, 'Create your first backup, or upload a .spinix file.'),
					h(
						'div',
						{ class: 'spx-actions', style: { justifyContent: 'center', marginTop: '14px' } },
						btn('Create backup', { cls: 'primary', icon: 'archive', onclick: backupDialog })
					)
				)
			);
			return wrap;
		}
		list.forEach(function (b) {
			var badges = [];
			if (b.status === 'incomplete') {
				badges.push(h('span', { class: 'spx-badge bad' }, 'Incomplete'));
			}
			if (b.status === 'invalid') {
				badges.push(h('span', { class: 'spx-badge bad' }, 'Not valid'));
			}
			if (b.encrypted) {
				badges.push(h('span', { class: 'spx-badge brand', html: svg('lock') + 'Encrypted' }));
			}
			if (b.auto) {
				badges.push(h('span', { class: 'spx-badge' }, 'Automatic'));
			}
			var kinds = {
				incremental: 'Incremental',
				snapshot: 'Safety snapshot',
				merged: 'Merged',
				staging: 'Staging',
				subsite: 'Subsite export',
				network: 'Network'
			};
			if (b.kind && kinds[b.kind]) {
				badges.push(h('span', { class: 'spx-badge brand' }, kinds[b.kind]));
			}
			var c = b.contents || {};
			if (c.database === false) {
				badges.push(h('span', { class: 'spx-badge warn' }, 'No database'));
			}
			if (c.media === false) {
				badges.push(h('span', { class: 'spx-badge warn' }, 'No media'));
			}
			runHooks('backupBadges', b, badges);
			var sub = h(
				'div',
				{ class: 'sub' },
				h('span', null, fmtDate(b.created)),
				h('span', null, b.size_h),
				b.source ? h('span', null, b.source.replace(/^https?:\/\//, '')) : null,
				b.note ? h('span', null, '“' + b.note + '”') : null
			);
			var acts = h('div', { class: 'actions' });
			if (b.status === 'ok') {
				acts.appendChild(
					btn(compact ? '' : 'Restore', {
						cls: 'sm ' + (compact ? 'icon' : ''),
						icon: 'restore',
						title: 'Restore',
						onclick: function () {
							inspect(b.name);
						}
					})
				);
			}
			acts.appendChild(
				btn(compact ? '' : 'Download', {
					cls: 'sm ' + (compact ? 'icon' : ''),
					icon: 'download',
					title: 'Download',
					onclick: function () {
						startDownload('backup', b.name);
					}
				})
			);
			if (!compact && b.status === 'ok') {
				acts.appendChild(
					btn('Verify', {
						cls: 'sm',
						icon: 'shield',
						onclick: function () {
							verify(b);
						}
					})
				);
			}
			if (!compact && b.status === 'invalid') {
				acts.appendChild(
					btn('Repair', {
						cls: 'sm primary',
						icon: 'shield',
						title: 'Undo changes a domain change or search-and-replace made to this file',
						onclick: function () {
							startJob('repair', { file: b.name }).then(function () {
								render();
							});
						}
					})
				);
			}
			if (!compact) {
				runHooks('backupActions', b, acts, compact);
				acts.appendChild(
					btn('', {
						cls: 'sm icon ghost',
						icon: 'trash',
						title: 'Delete',
						onclick: function () {
							confirmBox(
								'Delete backup?',
								'Delete "' + b.name + '" permanently? This cannot be undone.',
								'Delete',
								'bad'
							).then(function (ok) {
								if (ok) {
									api('backup_delete', { name: b.name }).then(
										function () {
											toast('Backup deleted.');
											render();
										},
										function (e) {
											showError(e, { retry: false });
										}
									);
								}
							});
						}
					})
				);
			}
			var row = h(
				'div',
				{ class: 'spx-row' },
				h('div', { class: 'file-ico', html: svg(b.status === 'ok' ? 'archive' : 'alert') }),
				h(
					'div',
					{ class: 'meta' },
					h('div', { class: 'title', title: b.name }, b.name, ' ', badges),
					sub
				),
				acts
			);
			if (b.error && !compact) {
				row.querySelector('.meta').appendChild(
					h('div', { class: 'sub', style: { color: 'var(--spx-bad)' } }, b.error.message)
				);
			}
			wrap.appendChild(row);
		});
		return wrap;
	}

	function verify(b) {
		var go2 = function (pw) {
			startJob('verify', { file: b.name, password: pw || '' });
		};
		if (b.encrypted) {
			askPassword('Enter the backup password to verify it.').then(function (pw) {
				if (pw !== null) {
					go2(pw);
				}
			});
		} else {
			go2('');
		}
	}

	function viewBackups() {
		state.refresh = viewBackups;
		loadOverview().then(function (o) {
			main.innerHTML = '';
			var ab = activeBanner(o.active);
			if (ab) {
				main.appendChild(ab);
			}
			main.appendChild(
				pageTitle(
					'Backups',
					'All backups stored on this server, including files you uploaded with FTP.',
					[
						btn('Refresh', { icon: 'refresh', onclick: render }),
						btn('Upload backup', {
							icon: 'upload',
							onclick: function () {
								go('import');
							}
						}),
						btn('Create backup', { cls: 'primary', icon: 'archive', onclick: backupDialog })
					]
				)
			);
			var card = h('div', { class: 'spx-card' });
			card.appendChild(backupList(o.backups, false));
			main.appendChild(card);
			main.appendChild(
				h('div', {
					class: 'spx-alert info spx-mt',
					html:
						svg('info') +
						'<div><b>Upload big backups with FTP</b>Copy any .spinix file into <code>' +
						esc(o.folder) +
						'</code> with FTP or your File Manager (use binary mode), then click Refresh — it appears here and you can restore it with one click. Backups in this folder are protected from public download.</div>'
				})
			);
		}, failView);
	}

	/* ------------------------------------------------------------------ *
	 * Backup dialog
	 * ------------------------------------------------------------------ */
	function toggle(label, desc, on, onchange) {
		var input = h('input', { type: 'checkbox' });
		input.checked = !!on;
		var el = h(
			'label',
			{ class: 'spx-toggle ' + (on ? 'on' : '') },
			input,
			h('span', { class: 'spx-switch' }),
			h('span', null, h('div', { class: 't' }, label), desc ? h('div', { class: 'd' }, desc) : null)
		);
		input.addEventListener('change', function () {
			el.classList.toggle('on', input.checked);
			if (onchange) {
				onchange(input.checked);
			}
		});
		el.input = input;
		return el;
	}

	function backupDialog() {
		var s = C.settings || {};
		var o = {
			db: true,
			media: true,
			plugins: true,
			themes: true,
			core: true,
			exclude_cache: false,
			exclude_other_backups: !!s.exclude_other_backups,
			exclude_vcs: false,
			exclude_spam: !!s.exclude_spam,
			exclude_revisions: false,
			exclude_transients: !!s.exclude_transients
		};
		var m = modal({
			icon: 'archive',
			title: 'Create a backup',
			sub: 'Everything is included by default — every file in your website folder, the full database and all settings.',
			wide: true
		});
		var b = m.body;
		b.appendChild(h('div', { class: 'spx-label', style: { marginBottom: '8px' } }, 'What to include'));
		b.appendChild(
			h(
				'div',
				{ class: 'spx-toggles' },
				toggle('Database', 'Posts, pages, users, settings', o.db, function (v) {
					o.db = v;
				}),
				toggle('Media library', 'wp-content/uploads', o.media, function (v) {
					o.media = v;
				}),
				toggle('Plugins', 'wp-content/plugins & mu-plugins', o.plugins, function (v) {
					o.plugins = v;
				}),
				toggle('Themes', 'wp-content/themes', o.themes, function (v) {
					o.themes = v;
				}),
				toggle(
					'WordPress core files',
					'wp-admin & wp-includes (root files like wp-config.php and .htaccess are always included)',
					o.core,
					function (v) {
						o.core = v;
					}
				)
			)
		);
		var adv = h('div', { class: 'inner' });
		adv.appendChild(
			h(
				'div',
				{ class: 'spx-toggles' },
				toggle(
					'Skip cache folders',
					'Page-cache files are rebuilt automatically',
					o.exclude_cache,
					function (v) {
						o.exclude_cache = v;
					}
				),
				toggle(
					"Skip other backup plugins' files",
					'UpdraftPlus, All-in-One WP Migration, Duplicator…',
					o.exclude_other_backups,
					function (v) {
						o.exclude_other_backups = v;
					}
				),
				toggle('Skip .git & node_modules', 'Developer folders', o.exclude_vcs, function (v) {
					o.exclude_vcs = v;
				}),
				toggle('Skip spam comments', 'Smaller database', o.exclude_spam, function (v) {
					o.exclude_spam = v;
				}),
				toggle('Skip post revisions', 'Old versions of posts', o.exclude_revisions, function (v) {
					o.exclude_revisions = v;
				}),
				toggle('Skip transients', 'Temporary cached data', o.exclude_transients, function (v) {
					o.exclude_transients = v;
				})
			)
		);
		var maxMb = h('input', { type: 'number', min: '0', step: '1', placeholder: 'No limit' });
		var paths = h('textarea', {
			placeholder:
				'One per line, relative to your WordPress folder, e.g.\nwp-content/uploads/videos\nold-site'
		});
		adv.appendChild(
			h(
				'div',
				{ class: 'spx-inline spx-mt' },
				h('div', { class: 'spx-field' }, h('label', null, 'Skip files larger than (MB)'), maxMb),
				h('div', { class: 'spx-field' }, h('label', null, 'Exclude folders or files'), paths)
			)
		);
		b.appendChild(h('details', { class: 'spx-details' }, h('summary', null, 'Advanced options'), adv));

		var pw = h('input', {
			type: 'password',
			autocomplete: 'new-password',
			placeholder: 'Leave empty for no encryption'
		});
		var pw2 = h('input', {
			type: 'password',
			autocomplete: 'new-password',
			placeholder: 'Repeat password'
		});
		var encInner = h('div', { class: 'inner' });
		if (C.encryption) {
			encInner.appendChild(
				h(
					'p',
					{ class: 'spx-muted', style: { marginBottom: '10px' } },
					'Encrypt the backup with AES-256. Nobody can restore or read it without the password — keep it safe, it cannot be recovered.'
				)
			);
			encInner.appendChild(
				h(
					'div',
					{ class: 'spx-inline' },
					h('div', { class: 'spx-field' }, h('label', null, 'Password'), pw),
					h('div', { class: 'spx-field' }, h('label', null, 'Confirm password'), pw2)
				)
			);
		} else {
			encInner.appendChild(
				h(
					'p',
					{ class: 'spx-muted' },
					'Encryption needs the PHP "openssl" extension, which is not available on this server.'
				)
			);
		}
		b.appendChild(
			h(
				'details',
				{ class: 'spx-details' },
				h(
					'summary',
					null,
					h('span', { html: svg('lock'), style: { display: 'inline-flex', width: '16px' } }),
					'Password protection (encryption)'
				),
				encInner
			)
		);
		var note = h('input', { type: 'text', placeholder: 'e.g. Before theme update', maxlength: '120' });
		b.appendChild(h('div', { class: 'spx-field spx-mt' }, h('label', null, 'Note (optional)'), note));
		// Add-on sections (each may return a function that adds its options).
		var extra = runHooks('backupDialog', b, o);

		m.foot.appendChild(
			btn('Cancel', {
				onclick: function () {
					m.close();
				}
			})
		);
		m.foot.appendChild(
			btn('Start backup', {
				cls: 'primary',
				icon: 'play',
				onclick: function () {
					if (!o.db && !o.media && !o.plugins && !o.themes && !o.core) {
						showError(
							{
								title: 'Nothing selected',
								message: 'Select at least one thing to back up.',
								fix: []
							},
							{ retry: false }
						);
						return;
					}
					if (pw.value && pw.value !== pw2.value) {
						showError(
							{
								title: 'Passwords do not match',
								message: 'Please type the same password in both fields.',
								fix: []
							},
							{ retry: false }
						);
						return;
					}
					var opts = {
						exclude_db: !o.db,
						exclude_media: !o.media,
						exclude_plugins: !o.plugins,
						exclude_themes: !o.themes,
						exclude_core: !o.core,
						exclude_cache: o.exclude_cache,
						exclude_other_backups: o.exclude_other_backups,
						exclude_vcs: o.exclude_vcs,
						exclude_spam: o.exclude_spam,
						exclude_revisions: o.exclude_revisions,
						exclude_transients: o.exclude_transients,
						max_file_mb: maxMb.value || 0,
						exclude_paths: paths.value,
						password: pw.value,
						note: note.value
					};
					var stop = false;
					extra.forEach(function (fn) {
						if (typeof fn === 'function' && fn(opts) === false) {
							stop = true;
						}
					});
					if (stop) {
						return;
					}
					m.close();
					startJob('backup', opts);
				}
			})
		);
	}

	/* ------------------------------------------------------------------ *
	 * Inspect & restore
	 * ------------------------------------------------------------------ */
	function askPassword(text) {
		return new Promise(function (resolve) {
			var m = modal({
				icon: 'lock',
				title: 'This backup is encrypted',
				sub: text || 'Enter the password that was used when the backup was created.',
				onclose: function () {
					resolve(null);
				}
			});
			var input = h('input', { type: 'password', autocomplete: 'off', placeholder: 'Backup password' });
			m.body.appendChild(h('div', { class: 'spx-field' }, h('label', null, 'Password'), input));
			var ok = function () {
				m.remove();
				resolve(input.value);
			};
			input.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					ok();
				}
			});
			m.foot.appendChild(
				btn('Cancel', {
					onclick: function () {
						m.close();
					}
				})
			);
			m.foot.appendChild(btn('Unlock', { cls: 'primary', icon: 'lock', onclick: ok }));
			setTimeout(function () {
				input.focus();
			}, 50);
		});
	}

	function inspect(name, password) {
		return api('inspect', { name: name, password: password || '' }).then(
			function (d) {
				if (d.needs_password) {
					return askPassword().then(function (pw) {
						if (pw !== null) {
							return inspect(name, pw);
						}
					});
				}
				restoreDialog(d, password || '');
			},
			function (err) {
				if (err.code === 'archive_password') {
					return showError(err, { retryLabel: 'Enter password again' }).then(function (c) {
						if (c === 'retry') {
							return askPassword().then(function (pw) {
								if (pw !== null) {
									return inspect(name, pw);
								}
							});
						}
					});
				}
				return showError(err, { retry: false });
			}
		);
	}

	function restoreDialog(d, password) {
		var man = d.manifest,
			site = man.site,
			inc = man.includes || {};
		var o = {
			restore_db: inc.database !== false,
			restore_media: inc.media !== false,
			restore_plugins: inc.plugins !== false,
			restore_themes: inc.themes !== false,
			restore_other: true,
			discourage_search: false,
			keep_config: false
		};
		var m = modal({ icon: 'restore', title: 'Restore this backup?', sub: d.name, wide: true });
		var b = m.body;
		b.appendChild(
			h(
				'div',
				{ class: 'spx-migrate' },
				h(
					'div',
					{ class: 'side' },
					h('div', { class: 'k' }, 'From backup of'),
					h('div', { class: 'v' }, site.home),
					h('div', { class: 'spx-muted', style: { fontSize: '12px' } }, fmtDate(man.created))
				),
				h('div', { class: 'arrow', html: svg('arrow') }),
				h(
					'div',
					{ class: 'side' },
					h('div', { class: 'k' }, 'Into this website'),
					h('div', { class: 'v' }, d.target),
					h('div', { class: 'spx-muted', style: { fontSize: '12px' } }, 'Will be replaced')
				)
			)
		);
		b.appendChild(
			h(
				'div',
				{ class: 'spx-kv' },
				kv('Files', Number(man.stats.files || 0).toLocaleString() + ' · ' + man.stats.bytes_h),
				kv(
					'Database',
					inc.database === false
						? 'Not included'
						: Number(man.stats.db_rows || 0).toLocaleString() + ' rows · ' + man.stats.db_bytes_h
				),
				kv('WordPress', site.wp_version),
				kv('PHP (source)', site.php_version),
				kv('Theme', site.theme || '—'),
				kv('Plugins', (site.plugins || []).length + ' active')
			)
		);
		var msgs = h('div', { class: 'spx-mt' });
		(d.warnings || []).forEach(function (w) {
			msgs.appendChild(
				h('div', {
					class: 'spx-alert ' + (w[0] === 'fail' ? 'bad' : 'warn'),
					html: svg('alert') + '<div>' + esc(w[1]) + '</div>'
				})
			);
		});
		(d.info || []).forEach(function (i) {
			msgs.appendChild(
				h('div', { class: 'spx-alert ok', html: svg('check') + '<div>' + esc(i) + '</div>' })
			);
		});
		b.appendChild(msgs);

		// Symbolic links: tell the user BEFORE the restore if this server cannot recreate them.
		var sl = d.symlinks || { count: 0, items: [], supported: true };
		var linkBox = h('div');
		b.appendChild(linkBox);
		var catKey = {
			media: 'restore_media',
			plugins: 'restore_plugins',
			themes: 'restore_themes',
			other: 'restore_other'
		};
		function relevantLinks() {
			if (sl.items.length < sl.count) {
				return sl.items.length ? sl.items : [['', '', 'other']];
			}
			return sl.items.filter(function (l) {
				return catKey[l[2]] && o[catKey[l[2]]];
			});
		}
		function linkBlocked() {
			return !sl.supported && relevantLinks().length > 0;
		}
		function renderLinks() {
			linkBox.innerHTML = '';
			if (!sl.count) {
				return;
			}
			var rel = relevantLinks();
			var list = h('div', { class: 'spx-linklist' });
			rel.slice(0, 10).forEach(function (l) {
				if (l[0]) {
					list.appendChild(
						h(
							'div',
							null,
							h('code', null, l[0].replace(/^root\//, '')),
							' → ',
							h('code', null, l[1])
						)
					);
				}
			});
			if (rel.length > 10 || sl.count > sl.items.length) {
				list.appendChild(h('div', { class: 'spx-muted' }, '…and more'));
			}
			if (linkBlocked()) {
				var box = h('div', { class: 'spx-alert bad spx-mt' });
				box.innerHTML = svg('alert');
				box.appendChild(
					h(
						'div',
						{ style: { flex: '1', minWidth: 0 } },
						h(
							'b',
							null,
							'This backup contains ' +
								sl.count +
								' symbolic link' +
								(sl.count > 1 ? 's' : '') +
								', but this server cannot create symbolic links'
						),
						h(
							'div',
							null,
							'A symbolic link is a shortcut file that points to another file or folder. To restore the website exactly, PHP must be allowed to use the "symlink" function, which is currently disabled on this server. Nothing has been changed yet.'
						),
						list,
						h(
							'div',
							{ class: 'spx-mt-s' },
							h('b', { style: { display: 'inline' } }, 'How to fix: '),
							'"symlink" is a built-in PHP function (nothing to install). Remove it from the "disable_functions" setting — on a VPS in php.ini, then restart PHP (e.g. systemctl restart php8.2-fpm or restart LiteSpeed); on cPanel/Plesk in "MultiPHP INI Editor" / "PHP Settings"; on shared hosting ask your host. Then click "Check again".'
						),
						h(
							'div',
							{ class: 'spx-actions spx-mt-s' },
							btn('Check again', {
								cls: 'sm primary',
								icon: 'refresh',
								onclick: function () {
									m.close();
									inspect(d.name, password);
								}
							}),
							btn('Copy message for my host', {
								cls: 'sm',
								icon: 'copy',
								onclick: function () {
									copyText(
										hostMessage({
											title: 'Please enable the PHP function "symlink"',
											message:
												'I need to restore a website backup that contains symbolic links, but the PHP function symlink() is disabled (disable_functions = ' +
												(sl.disabled || 'unknown') +
												'). Could you please remove "symlink" from disable_functions for my account?',
											details: rel
												.slice(0, 10)
												.map(function (l) {
													return l[0] + ' -> ' + l[1];
												})
												.join('\n'),
											fix: []
										})
									).then(function () {
										toast('Message copied.');
									});
								}
							})
						)
					)
				);
				linkBox.appendChild(box);
			} else if (rel.length) {
				var okBox = h('div', { class: 'spx-alert ok spx-mt' });
				okBox.innerHTML = svg('check');
				okBox.appendChild(
					h(
						'div',
						{ style: { flex: '1', minWidth: 0 } },
						h(
							'b',
							null,
							sl.count +
								' symbolic link' +
								(sl.count > 1 ? 's' : '') +
								' will be recreated exactly'
						),
						list
					)
				);
				linkBox.appendChild(okBox);
			}
		}

		var sel = h('div', { class: 'inner' });
		sel.appendChild(
			h(
				'div',
				{ class: 'spx-toggles' },
				inc.database !== false
					? toggle('Database', 'Content, users and settings', o.restore_db, function (v) {
							o.restore_db = v;
						})
					: null,
				inc.media !== false
					? toggle('Media library', 'Uploads folder', o.restore_media, function (v) {
							o.restore_media = v;
							update();
						})
					: null,
				inc.plugins !== false
					? toggle('Plugins', 'Plugins & must-use plugins', o.restore_plugins, function (v) {
							o.restore_plugins = v;
							update();
						})
					: null,
				inc.themes !== false
					? toggle('Themes', 'All themes', o.restore_themes, function (v) {
							o.restore_themes = v;
							update();
						})
					: null,
				toggle(
					'Core & other files',
					'WordPress core, wp-config.php, .htaccess and other files',
					o.restore_other,
					function (v) {
						o.restore_other = v;
						update();
					}
				)
			)
		);
		sel.appendChild(
			h(
				'div',
				{ class: 'spx-toggles spx-mt' },
				toggle(
					'Hide from search engines',
					'Turn on "Discourage search engines" (useful for staging copies)',
					o.discourage_search,
					function (v) {
						o.discourage_search = v;
					}
				),
				toggle(
					"Keep this site's wp-config.php",
					"By default the backup's wp-config.php is used, with this server's database login kept automatically",
					o.keep_config,
					function (v) {
						o.keep_config = v;
					}
				)
			)
		);
		b.appendChild(
			h(
				'details',
				{ class: 'spx-details' },
				h('summary', null, 'Choose what to restore (advanced)'),
				sel
			)
		);
		if ((site.plugins || []).length) {
			var pl = h(
				'div',
				{ class: 'inner spx-muted', style: { fontSize: '12.5px' } },
				site.plugins
					.map(function (p) {
						return p.name + (p.version ? ' ' + p.version : '');
					})
					.join(' · ')
			);
			b.appendChild(
				h(
					'details',
					{ class: 'spx-details' },
					h('summary', null, 'Active plugins in this backup'),
					pl
				)
			);
		}
		var rextra = runHooks('restoreDialog', b, o, d, password);
		b.appendChild(
			h('div', {
				class: 'spx-alert warn spx-mt',
				html:
					svg('alert') +
					'<div>' +
					'<b>Once the restore starts it cannot be cancelled.</b>Keep this tab open until it finishes. Your current website stays online and untouched until the final step, and you can undo the restore afterwards from the dashboard.</div>'
			})
		);
		var agree = h('input', { type: 'checkbox' });
		b.appendChild(
			h(
				'label',
				{ class: 'spx-check spx-mt' },
				agree,
				h('span', null, 'I understand that this website will be replaced by the backup.')
			)
		);
		var go3 = btn('Restore now', {
			cls: 'danger',
			icon: 'restore',
			disabled: true,
			onclick: function () {
				if (
					!o.restore_db &&
					!o.restore_media &&
					!o.restore_plugins &&
					!o.restore_themes &&
					!o.restore_other
				) {
					showError(
						{
							title: 'Nothing selected',
							message: 'Select at least one thing to restore.',
							fix: []
						},
						{ retry: false }
					);
					return;
				}
				var ropts = Object.assign({ file: d.name, password: password }, o),
					rstop = false;
				rextra.forEach(function (fn) {
					if (typeof fn === 'function' && fn(ropts) === false) {
						rstop = true;
					}
				});
				if (rstop) {
					return;
				}
				m.close();
				startJob('restore', ropts);
			}
		});
		var footNote = h('span', { class: 'left' });
		function update() {
			renderLinks();
			var blocked = d.blocked || linkBlocked();
			go3.disabled = !agree.checked || blocked;
			footNote.textContent = blocked ? 'Fix the problems above to continue.' : '';
		}
		agree.addEventListener('change', update);
		m.foot.appendChild(footNote);
		m.foot.appendChild(
			btn('Cancel', {
				onclick: function () {
					m.close();
				}
			})
		);
		m.foot.appendChild(go3);
		update();
	}
	function kv(k, v) {
		return h('div', null, h('div', { class: 'k' }, k), h('div', { class: 'v' }, v || '—'));
	}

	/* ------------------------------------------------------------------ *
	 * Import (chunked upload)
	 * ------------------------------------------------------------------ */
	function fileId(file) {
		var s = file.name + '|' + file.size + '|' + (file.lastModified || 0) + '|' + C.home;
		var h1 = 0x811c9dc5,
			h2 = 0x01000193 ^ 0x5bd1e995;
		for (var i = 0; i < s.length; i++) {
			var c = s.charCodeAt(i);
			h1 ^= c;
			h1 = Math.imul(h1, 0x01000193) >>> 0;
			h2 ^= c;
			h2 = Math.imul(h2, 0x5bd1e995) >>> 0;
		}
		return (
			('00000000' + h1.toString(16)).slice(-8) +
			('00000000' + h2.toString(16)).slice(-8) +
			('0000000000' + file.size.toString(16)).slice(-10)
		);
	}

	function Uploader(file, ui) {
		this.file = file;
		this.ui = ui;
		this.chunk = Number(C.chunk) || 1048576;
		this.cancelled = false;
	}
	Uploader.prototype.run = async function () {
		var f = this.file,
			id = fileId(f),
			off = 0,
			attempt = 0,
			started = Date.now(),
			base = 0;
		var st = await api('upload_status', { upload_id: id });
		off = Number(st.received) || 0;
		if (off > f.size) {
			off = 0;
		}
		base = off;
		if (off > 0) {
			this.ui.note('Resuming previous upload at ' + fmtBytes(off) + '…');
		}
		while (off < f.size) {
			if (this.cancelled) {
				throw { cancelled: true };
			}
			var end = Math.min(f.size, off + this.chunk);
			try {
				var r = await api('upload_chunk', {
					upload_id: id,
					offset: off,
					total: f.size,
					chunk: f.slice(off, end)
				});
				attempt = 0;
				if (r.retry_smaller) {
					this.chunk = Math.max(262144, Math.floor(this.chunk / 2));
					continue;
				}
				if (r.retry) {
					continue;
				}
				off = Number(r.received);
			} catch (err) {
				if (err && err.code === 'http_413' && this.chunk > 262144) {
					this.chunk = Math.max(262144, Math.floor(this.chunk / 2));
					continue;
				}
				if (err && err.retryable && attempt < 8) {
					attempt++;
					this.ui.note('Connection problem — retrying in ' + attempt * 2 + 's…');
					await sleep(attempt * 2000);
					var s2 = await api('upload_status', { upload_id: id }).catch(function () {
						return { received: off };
					});
					off = Number(s2.received) || off;
					continue;
				}
				throw err;
			}
			var secs = (Date.now() - started) / 1000;
			var speed = (off - base) / Math.max(0.5, secs);
			this.ui.progress(
				off / f.size,
				fmtBytes(off) +
					' of ' +
					fmtBytes(f.size) +
					' · ' +
					fmtBytes(speed) +
					'/s · ' +
					(speed > 0 ? fmtDuration((f.size - off) / speed) + ' left' : '')
			);
		}
		this.ui.progress(1, 'Checking the uploaded file…');
		return api('upload_finish', { upload_id: id, name: f.name, total: f.size });
	};

	function viewImport() {
		state.refresh = null;
		main.innerHTML = '';
		main.appendChild(
			pageTitle(
				'Import / Restore',
				'Upload a .spinix backup from any website. Spinix restores it here and updates every link to this domain automatically — no size limit.'
			)
		);
		var input = h('input', { type: 'file', accept: '.spinix', style: { display: 'none' } });
		var drop = h(
			'div',
			{ class: 'spx-drop', tabindex: '0', role: 'button' },
			h('div', { class: 'big', html: svg('upload') }),
			h('h3', null, 'Drop your .spinix file here'),
			h(
				'p',
				null,
				'or click to choose a file · no upload size limit · interrupted uploads resume automatically'
			)
		);
		var card = h('div', { class: 'spx-card' }, drop, input);
		main.appendChild(card);
		var status = h('div', { class: 'spx-card spx-mt spx-hide' });
		main.appendChild(status);
		main.appendChild(
			h(
				'div',
				{ class: 'spx-grid cols-3 spx-mt' },
				info(
					'bolt',
					'Fast & resumable',
					'Uploads in pieces sized for your server. If the connection drops, pick the same file again to resume.'
				),
				info(
					'shield',
					'Safe restore',
					'Your site stays online and untouched until the final step. You can undo the restore afterwards.'
				),
				info(
					'folder',
					'Prefer FTP?',
					'Upload the file to ' + C.folder + ' and restore it from the Backups page.'
				)
			)
		);

		drop.addEventListener('click', function () {
			input.click();
		});
		drop.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' || e.key === ' ') {
				input.click();
			}
		});
		['dragenter', 'dragover'].forEach(function (ev) {
			drop.addEventListener(ev, function (e) {
				e.preventDefault();
				drop.classList.add('over');
			});
		});
		['dragleave', 'drop'].forEach(function (ev) {
			drop.addEventListener(ev, function (e) {
				e.preventDefault();
				drop.classList.remove('over');
			});
		});
		drop.addEventListener('drop', function (e) {
			var f = e.dataTransfer.files[0];
			if (f) {
				handle(f);
			}
		});
		input.addEventListener('change', function () {
			if (input.files[0]) {
				handle(input.files[0]);
			}
			input.value = '';
		});

		function handle(file) {
			if (!/\.spinix$/i.test(file.name)) {
				showError(
					{
						title: 'This is not a .spinix file',
						message:
							'"' +
							file.name +
							'" is not a Spinix backup. Please choose a file that ends with .spinix.',
						fix: [
							'Create a backup with Spinix Migration & Backup on the original website and download it.'
						]
					},
					{ retry: false }
				);
				return;
			}
			status.classList.remove('spx-hide');
			status.innerHTML = '';
			var bar = h('div', { class: 'spx-bar anim' }, h('i'));
			var line = h(
				'div',
				{ class: 'spx-muted spx-mt-s', style: { fontSize: '12.5px' } },
				'Starting upload…'
			);
			var up;
			var cancel = btn('Cancel upload', {
				cls: 'sm',
				icon: 'x',
				onclick: function () {
					if (up) {
						up.cancelled = true;
					}
				}
			});
			status.appendChild(
				h(
					'div',
					{ class: 'spx-card-head' },
					h('div', {
						class: 'file-ico',
						html: svg('upload'),
						style: {
							width: '40px',
							height: '40px',
							borderRadius: '10px',
							background: 'var(--spx-brand-soft)',
							color: 'var(--spx-brand)',
							display: 'grid',
							placeItems: 'center'
						}
					}),
					h('div', null, h('h2', null, file.name), h('div', { class: 'sub' }, fmtBytes(file.size))),
					h('div', { class: 'actions' }, cancel)
				)
			);
			status.appendChild(bar);
			status.appendChild(line);
			var leave = function (e) {
				e.preventDefault();
				e.returnValue = 'Upload in progress';
				return e.returnValue;
			};
			window.addEventListener('beforeunload', leave);
			up = new Uploader(file, {
				progress: function (p, text) {
					bar.firstChild.style.width = (p * 100).toFixed(1) + '%';
					line.textContent = text;
				},
				note: function (text) {
					line.textContent = text;
				}
			});
			up.run().then(
				function (info2) {
					window.removeEventListener('beforeunload', leave);
					bar.classList.remove('anim');
					bar.classList.add('ok');
					line.textContent = 'Upload complete — ' + info2.size_h;
					cancel.remove();
					toast('Upload complete.');
					refreshCount();
					inspect(info2.name);
				},
				function (err) {
					window.removeEventListener('beforeunload', leave);
					if (err && err.cancelled) {
						status.classList.add('spx-hide');
						toast('Upload cancelled. Choose the same file again to resume later.');
						return;
					}
					bar.classList.remove('anim');
					line.textContent = 'Upload stopped.';
					showError(err, { retryLabel: 'Resume upload' }).then(function (c) {
						if (c === 'retry') {
							handle(file);
						}
					});
				}
			);
		}
	}
	function info(ic, title, text) {
		return h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-stat' },
				h('div', { class: 'ico', html: svg(ic) }),
				h(
					'div',
					null,
					h('div', { style: { fontWeight: 650 } }, title),
					h('div', { class: 'hint', style: { wordBreak: 'break-word' } }, text)
				)
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Tools
	 * ------------------------------------------------------------------ */
	function viewTools() {
		state.refresh = null;
		main.innerHTML = '';
		main.appendChild(
			pageTitle(
				'Downloads & Tools',
				'Download just the database, just the files, or a single plugin or theme as a ready-to-install ZIP.'
			)
		);
		var grid = h('div', { class: 'spx-grid cols-2' });

		// Database.
		var db = { gzip: false, exclude_spam: false, exclude_revisions: false, exclude_transients: false };
		var dbCard = h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-card-head' },
				h('div', {
					class: 'file-ico',
					html: svg('db'),
					style: {
						width: '40px',
						height: '40px',
						borderRadius: '10px',
						background: 'var(--spx-brand-soft)',
						color: 'var(--spx-brand)',
						display: 'grid',
						placeItems: 'center'
					}
				}),
				h(
					'div',
					null,
					h('h2', null, 'Database (MySQL dump)'),
					h(
						'div',
						{ class: 'sub' },
						'Standard .sql file — import with phpMyAdmin, Adminer or the mysql command.'
					)
				)
			)
		);
		dbCard.appendChild(
			h(
				'div',
				{ class: 'spx-toggles' },
				toggle('Compress (.sql.gz)', 'Much smaller download', db.gzip, function (v) {
					db.gzip = v;
				}),
				toggle('Skip spam comments', '', db.exclude_spam, function (v) {
					db.exclude_spam = v;
				}),
				toggle('Skip post revisions', '', db.exclude_revisions, function (v) {
					db.exclude_revisions = v;
				}),
				toggle('Skip transients', '', db.exclude_transients, function (v) {
					db.exclude_transients = v;
				})
			)
		);
		var rows = h('div');
		function addRow(a, b2) {
			var f = h('input', { type: 'text', placeholder: 'Find, e.g. ' + C.home });
			f.value = a || '';
			var r = h('input', { type: 'text', placeholder: 'Replace with, e.g. https://new-domain.com' });
			r.value = b2 || '';
			var row = h(
				'div',
				{ class: 'spx-replace-row' },
				f,
				r,
				btn('', {
					cls: 'icon ghost',
					icon: 'x',
					onclick: function () {
						row.remove();
					}
				})
			);
			row.f = f;
			row.r = r;
			rows.appendChild(row);
		}
		var fr = h(
			'div',
			{ class: 'inner' },
			h(
				'p',
				{ class: 'spx-muted', style: { marginBottom: '10px', fontSize: '12.5px' } },
				'Change text in the exported file only (your live database is not touched). Serialized data and JSON are updated safely.'
			),
			rows,
			btn('Add replacement', {
				cls: 'sm',
				icon: 'search',
				onclick: function () {
					addRow();
				}
			})
		);
		dbCard.appendChild(
			h('details', { class: 'spx-details' }, h('summary', null, 'Find & replace in the export'), fr)
		);
		dbCard.appendChild(
			h(
				'div',
				{ class: 'spx-actions spx-mt' },
				btn('Download database', {
					cls: 'primary',
					icon: 'download',
					onclick: function () {
						var pairs = [];
						rows.querySelectorAll('.spx-replace-row').forEach(function (r) {
							if (r.f.value) {
								pairs.push([r.f.value, r.r.value]);
							}
						});
						startJob('export', Object.assign({ kind: 'database', replace: pairs }, db));
					}
				})
			)
		);
		grid.appendChild(dbCard);

		// Files.
		var scope = h(
			'select',
			null,
			h('option', { value: 'all' }, 'Entire website folder (all files)'),
			h('option', { value: 'wp-content' }, 'wp-content folder only'),
			h('option', { value: 'uploads' }, 'Media library (uploads)'),
			h('option', { value: 'plugins' }, 'All plugins'),
			h('option', { value: 'themes' }, 'All themes')
		);
		var fopt = { exclude_cache: false };
		var fCard = h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-card-head' },
				h('div', {
					class: 'file-ico',
					html: svg('zip'),
					style: {
						width: '40px',
						height: '40px',
						borderRadius: '10px',
						background: 'var(--spx-brand-soft)',
						color: 'var(--spx-brand)',
						display: 'grid',
						placeItems: 'center'
					}
				}),
				h(
					'div',
					null,
					h('h2', null, 'Website files (ZIP)'),
					h(
						'div',
						{ class: 'sub' },
						'Every file including .htaccess and wp-config.php. Works without the ZipArchive extension.'
					)
				)
			)
		);
		fCard.appendChild(h('div', { class: 'spx-field' }, h('label', null, 'What to include'), scope));
		fCard.appendChild(
			h(
				'div',
				{ class: 'spx-toggles' },
				toggle('Skip cache folders', '', fopt.exclude_cache, function (v) {
					fopt.exclude_cache = v;
				})
			)
		);
		fCard.appendChild(
			h(
				'div',
				{ class: 'spx-actions spx-mt' },
				btn('Download ZIP', {
					cls: 'primary',
					icon: 'download',
					onclick: function () {
						startJob('export', {
							kind: 'files',
							scope: scope.value,
							exclude_cache: fopt.exclude_cache
						});
					}
				})
			)
		);
		grid.appendChild(fCard);
		main.appendChild(grid);

		var items = h('div', { class: 'spx-grid cols-2 spx-mt' });
		var pCard = h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-card-head' },
				h('h2', null, 'Plugins'),
				h('div', { class: 'sub' }, 'Download any plugin as an installable ZIP')
			)
		);
		var tCard = h(
			'div',
			{ class: 'spx-card' },
			h(
				'div',
				{ class: 'spx-card-head' },
				h('h2', null, 'Themes'),
				h('div', { class: 'sub' }, 'Download any theme as an installable ZIP')
			)
		);
		var pList = h('div', { class: 'spx-list spx-mini-list' }, h('div', { class: 'spx-spinner' }));
		var tList = h('div', { class: 'spx-list spx-mini-list' }, h('div', { class: 'spx-spinner' }));
		pCard.appendChild(pList);
		tCard.appendChild(tList);
		items.appendChild(pCard);
		items.appendChild(tCard);
		main.appendChild(items);
		api('items').then(
			function (d) {
				pList.innerHTML = '';
				tList.innerHTML = '';
				d.plugins.forEach(function (p) {
					pList.appendChild(
						itemRow('plug', p, function () {
							startJob('export', { kind: 'plugin', slug: p.slug });
						})
					);
				});
				d.themes.forEach(function (th) {
					tList.appendChild(
						itemRow('palette', th, function () {
							startJob('export', { kind: 'theme', slug: th.slug });
						})
					);
				});
			},
			function (e) {
				pList.textContent = e.message;
			}
		);
		runHooks('tools', main);
	}
	function itemRow(ic, it, fn) {
		return h(
			'div',
			{ class: 'spx-row' },
			h('div', { class: 'file-ico', html: svg(ic) }),
			h(
				'div',
				{ class: 'meta' },
				h(
					'div',
					{ class: 'title' },
					it.name,
					' ',
					it.active ? h('span', { class: 'spx-badge ok' }, 'Active') : null
				),
				h('div', { class: 'sub' }, 'Version ' + (it.version || '—'), h('span', null, it.slug))
			),
			h('div', { class: 'actions' }, btn('ZIP', { cls: 'sm', icon: 'download', onclick: fn }))
		);
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */
	function viewSettings() {
		state.refresh = null;
		loadOverview().then(function (o) {
			var s = Object.assign({}, o.settings);
			main.innerHTML = '';
			main.appendChild(
				pageTitle(
					'Schedule & Settings',
					'Automatic backups run in the background through WP-Cron. Old automatic backups are removed according to your retention setting.'
				)
			);
			var card = h('div', { class: 'spx-card' });
			var sched = h(
				'select',
				null,
				h('option', { value: 'off' }, 'Off'),
				h('option', { value: 'daily' }, 'Daily'),
				h('option', { value: 'twicedaily' }, 'Twice a day'),
				h('option', { value: 'weekly' }, 'Weekly')
			);
			sched.value = s.schedule;
			var hour = h('select');
			for (var i = 0; i < 24; i++) {
				hour.appendChild(h('option', { value: String(i) }, (i < 10 ? '0' : '') + i + ':00'));
			}
			hour.value = String(s.hour);
			var keep = h('input', { type: 'number', min: '1', max: '100' });
			keep.value = s.retention;
			var notify = h(
				'select',
				null,
				h('option', { value: 'failure' }, 'Only when a backup fails'),
				h('option', { value: 'always' }, 'After every backup'),
				h('option', { value: 'never' }, 'Never')
			);
			notify.value = s.notify;
			var email = h('input', { type: 'email' });
			email.value = s.email || '';
			card.appendChild(
				h(
					'div',
					{ class: 'spx-grid cols-2' },
					h(
						'div',
						{ class: 'spx-field' },
						h('label', null, 'Automatic backups'),
						sched,
						h(
							'div',
							{ class: 'help' },
							o.next_run ? 'Next run: ' + fmtDate(o.next_run) : 'Not scheduled'
						)
					),
					h('div', { class: 'spx-field' }, h('label', null, 'Time of day (site time zone)'), hour),
					h(
						'div',
						{ class: 'spx-field' },
						h('label', null, 'Keep this many automatic backups'),
						keep,
						h(
							'div',
							{ class: 'help' },
							'Older automatic backups are deleted. Manual backups are never deleted.'
						)
					),
					h('div', { class: 'spx-field' }, h('label', null, 'Email notifications'), notify),
					h('div', { class: 'spx-field' }, h('label', null, 'Send notifications to'), email)
				)
			);
			card.appendChild(
				h(
					'div',
					{ class: 'spx-label spx-mt', style: { marginBottom: '8px' } },
					'Automatic backups — options'
				)
			);
			card.appendChild(
				h(
					'div',
					{ class: 'spx-toggles' },
					toggle('Skip cache folders', '', s.exclude_cache, function (v) {
						s.exclude_cache = v;
					}),
					toggle("Skip other backup plugins' files", '', s.exclude_other_backups, function (v) {
						s.exclude_other_backups = v;
					}),
					toggle('Skip spam comments', '', s.exclude_spam, function (v) {
						s.exclude_spam = v;
					}),
					toggle('Skip transients', '', s.exclude_transients, function (v) {
						s.exclude_transients = v;
					}),
					toggle('Skip post revisions', '', s.exclude_revisions, function (v) {
						s.exclude_revisions = v;
					}),
					toggle('Skip media library', 'Database & code only', s.exclude_media, function (v) {
						s.exclude_media = v;
					})
				)
			);
			card.appendChild(
				h(
					'div',
					{ class: 'spx-actions spx-mt' },
					btn('Save settings', {
						cls: 'primary',
						icon: 'check',
						onclick: function () {
							s.schedule = sched.value;
							s.hour = hour.value;
							s.retention = keep.value;
							s.notify = notify.value;
							s.email = email.value;
							api('settings_save', { settings: s }).then(
								function (r) {
									C.settings = r.settings;
									toast(
										'Settings saved.' +
											(r.next_run
												? ' Next automatic backup: ' + fmtDate(r.next_run)
												: '')
									);
									viewSettings();
								},
								function (e) {
									showError(e, { retry: false });
								}
							);
						}
					})
				)
			);
			main.appendChild(card);
			runHooks('settings', main, o);
		}, failView);
	}

	/* ------------------------------------------------------------------ *
	 * Health
	 * ------------------------------------------------------------------ */
	function viewHealth() {
		state.refresh = null;
		Promise.all([api('health'), api('log')]).then(function (res) {
			var hl = res[0],
				lg = res[1];
			updateHealthChip(hl.summary);
			main.innerHTML = '';
			main.appendChild(
				pageTitle(
					'System Health',
					'Spinix checks your server before every operation and explains any problem in plain English.',
					[
						btn('Re-check', { icon: 'refresh', onclick: render }),
						btn('Download debug report', {
							icon: 'download',
							onclick: function () {
								debugReport(hl, lg);
							}
						})
					]
				)
			);
			var score = hl.summary.score;
			var ring = h('div', {
				class: 'spx-ring',
				html:
					'<svg viewBox="0 0 120 120"><defs><linearGradient id="spxGrad" x1="0" y1="0" x2="1" y2="1">' +
					'<stop offset="0" stop-color="#5b4dff"/><stop offset="1" stop-color="#8b5cf6"/>' +
					'</linearGradient></defs>' +
					'<circle class="track" cx="60" cy="60" r="52" fill="none" stroke-width="10"/>' +
					'<circle class="val" cx="60" cy="60" r="52" fill="none" stroke-width="10" stroke-dasharray="326.7" stroke-dashoffset="' +
					326.7 * (1 - score / 100) +
					'"/></svg><div class="num"><div><b>' +
					score +
					'%</b><small>health</small></div></div>'
			});
			var sum = h(
				'div',
				{ class: 'spx-card' },
				h(
					'div',
					{ class: 'spx-progress-top' },
					ring,
					h(
						'div',
						null,
						h(
							'h2',
							null,
							hl.summary.fail
								? 'Some problems need fixing'
								: hl.summary.warn
									? 'Good — a few things to review'
									: 'Everything looks great'
						),
						h(
							'p',
							{ class: 'spx-muted spx-mt-s' },
							hl.summary.ok +
								(hl.summary.info || 0) +
								' passed · ' +
								hl.summary.warn +
								' warnings · ' +
								hl.summary.fail +
								' problems'
						)
					)
				)
			);
			main.appendChild(sum);
			var list = h('div', { class: 'spx-checks' });
			hl.checks.forEach(function (c) {
				list.appendChild(
					h(
						'div',
						{ class: 'spx-checkrow ' + c.status },
						h('div', {
							class: 'c-ico',
							html: svg(
								c.status === 'ok'
									? 'check'
									: c.status === 'warn'
										? 'alert'
										: c.status === 'info'
											? 'info'
											: 'x'
							)
						}),
						h(
							'div',
							null,
							h('div', { class: 'c-label' }, c.label),
							c.help ? h('div', { class: 'c-help' }, c.help) : null
						),
						h('div', { class: 'c-val' }, c.value)
					)
				);
			});
			main.appendChild(h('div', { class: 'spx-card spx-mt' }, list));
			var logCard = h(
				'div',
				{ class: 'spx-card spx-mt' },
				h(
					'div',
					{ class: 'spx-card-head' },
					h('h2', null, 'Activity log'),
					h(
						'div',
						{ class: 'actions' },
						btn('Copy', {
							cls: 'sm',
							icon: 'copy',
							onclick: function () {
								copyText(lg.log).then(function () {
									toast('Log copied.');
								});
							}
						})
					)
				)
			);
			logCard.appendChild(h('pre', { class: 'spx-pre' }, lg.log || 'The log is empty.'));
			main.appendChild(logCard);
		}, failView);
	}
	function debugReport(hl, lg) {
		var lines = [
			'Spinix Migration & Backup ' + C.version + ' debug report',
			'Site: ' + C.home,
			'Date: ' + new Date().toISOString(),
			'',
			'== System health =='
		];
		hl.checks.forEach(function (c) {
			lines.push('[' + c.status.toUpperCase() + '] ' + c.label + ': ' + c.value);
		});
		lines.push('', '== Recent operations ==');
		(lg.history || []).forEach(function (e) {
			lines.push(
				new Date(e.time * 1000).toISOString() +
					' ' +
					e.type +
					' ' +
					e.status +
					' ' +
					(e.summary || '')
			);
		});
		lines.push('', '== Log ==', lg.log || '');
		var blob = new Blob([lines.join('\n')], { type: 'text/plain' });
		var a = h('a', { href: URL.createObjectURL(blob), download: 'spinix-debug-report.txt' });
		document.body.appendChild(a);
		a.click();
		a.remove();
	}

	/* ------------------------------------------------------------------ *
	 * Boot
	 * ------------------------------------------------------------------ */
	Object.assign(Spinix, {
		C: C,
		P: P,
		titles: TITLES,
		hostMessage: hostMessage,
		h: h,
		btn: btn,
		svg: svg,
		icon: icon,
		esc: esc,
		api: api,
		modal: modal,
		showError: showError,
		confirmBox: confirmBox,
		toast: toast,
		copyText: copyText,
		startJob: startJob,
		runJob: runJob,
		go: go,
		render: render,
		fmtBytes: fmtBytes,
		fmtDate: fmtDate,
		ago: ago,
		fmtDuration: fmtDuration,
		toggle: toggle,
		pageTitle: pageTitle,
		failView: failView,
		loadOverview: loadOverview,
		startDownload: startDownload,
		downloadUrl: downloadUrl,
		kv: kv,
		inspect: inspect,
		askPassword: askPassword,
		backupList: backupList,
		refreshCount: refreshCount,
		state: state,
		setRefresh: function (fn) {
			state.refresh = fn;
		},
		addIcon: function (name, paths) {
			P[name] = paths;
		}
	});

	function boot() {
		shell();
		render();
		// If a restore was interrupted, take the user straight back to it.
		api('overview').then(
			function (o) {
				updateHealthChip(o.health);
				setBackupCount(o.count);
				if (
					o.active &&
					(o.active.type === 'restore' || o.active.type === 'rollback') &&
					o.active.status !== 'paused'
				) {
					runJob(o.active, o.active.token);
				}
			},
			function () {
				/* shown by the view */
			}
		);
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		setTimeout(boot, 0);
	}
})();
