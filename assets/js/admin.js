(function ($) {
	'use strict';

	if (!window.wncBoot) {
		return;
	}

	var boot = window.wncBoot;
	var cursor = boot.cursor || 0;
	var seen = {};

	function ensureToaster() {
		var el = document.getElementById('wnc-toasts');
		if (el) {
			return el;
		}
		el = document.createElement('div');
		el.id = 'wnc-toasts';
		el.setAttribute('aria-live', 'polite');
		document.body.appendChild(el);
		return el;
	}

	function toast(notice) {
		if (!boot.toastsEnabled || !notice || !notice.id || seen[notice.id]) {
			return;
		}
		seen[notice.id] = true;
		var item = document.createElement('a');
		item.className = 'wnc-toast wnc-toast-' + (notice.type || 'info');
		item.href = boot.pageUrl;
		item.style.setProperty('--wnc-life', (boot.toastMs || 6000) + 'ms');
		var text = document.createElement('span');
		text.className = 'wnc-toast-text';
		text.textContent = notice.text || 'New notification';
		item.appendChild(text);
		ensureToaster().appendChild(item);

		var remove = function () {
			if (item.parentNode) {
				item.parentNode.removeChild(item);
			}
		};
		item.addEventListener('animationend', function (event) {
			if (event.animationName === 'wnc-out') {
				remove();
			}
		});
		window.setTimeout(remove, (boot.toastMs || 6000) + 800);
	}

	function showIncoming(list) {
		var items = list || [];
		var max = 3;
		items.slice(0, max).forEach(toast);
		if (items.length > max) {
			toast({
				id: 'wnc-more-' + cursor + '-' + items.length,
				type: 'info',
				text: (items.length - max) + ' more notifications'
			});
		}
	}

	function setUnread(count) {
		count = parseInt(count, 10) || 0;
		var link = document.querySelector('#wp-admin-bar-wnc-bell > a');
		if (link) {
			var label = link.querySelector('.ab-label');
			var sr = link.querySelector('.screen-reader-text');
			if (count > 0) {
				var shown = count > 99 ? '99+' : String(count);
				if (!label) {
					label = document.createElement('span');
					label.className = 'ab-label';
					var icon = link.querySelector('.ab-icon');
					if (icon && icon.nextSibling) {
						link.insertBefore(label, icon.nextSibling);
					} else {
						link.appendChild(label);
					}
				}
				label.textContent = shown;
			} else if (label && label.parentNode) {
				label.parentNode.removeChild(label);
			}
			if (sr) {
				if (count === 0) {
					sr.textContent = 'Notifications';
				} else if (count === 1) {
					sr.textContent = '1 unread notification';
				} else {
					sr.textContent = count + ' unread notifications';
				}
			}
		}

		var menu = document.querySelector('#toplevel_page_wp-notifications-center .wp-menu-name');
		if (!menu) {
			return;
		}
		var badge = menu.querySelector('.awaiting-mod');
		if (count > 0) {
			var shownMenu = count > 99 ? '99+' : String(count);
			if (!badge) {
				badge = document.createElement('span');
				badge.className = 'awaiting-mod';
				var pending = document.createElement('span');
				pending.className = 'pending-count';
				badge.appendChild(pending);
				menu.appendChild(document.createTextNode(' '));
				menu.appendChild(badge);
			}
			var pendingCount = badge.querySelector('.pending-count');
			if (pendingCount) {
				pendingCount.textContent = shownMenu;
			}
		} else if (badge && badge.parentNode) {
			badge.parentNode.removeChild(badge);
		}
	}

	function sweepStrayNotices() {
		if (!boot.sweepNotices || !document.querySelector) {
			return;
		}
		var nodes = document.querySelectorAll('div.notice, div.updated, div.error, div.update-nag, div.rank-math-notice, div.astra-notice, div.wp-helpers-notice');
		var list = [];
		var i;
		for (i = 0; i < nodes.length; i++) {
			if (nodes[i].closest('.wnc-body') || nodes[i].classList.contains('wnc-own-notice')) {
				continue;
			}
			list.push(nodes[i]);
		}
		var top = list.filter(function (node) {
			return !list.some(function (other) {
				return other !== node && other.contains(node);
			});
		});
		if (!top.length) {
			return;
		}
		var html = top.map(function (node) {
			return node.outerHTML;
		}).join('');
		top.forEach(function (node) {
			if (node.parentNode) {
				node.parentNode.removeChild(node);
			}
		});
		if (!boot.ajaxUrl || !boot.strayNonce || !window.jQuery) {
			return;
		}
		window.jQuery.post(boot.ajaxUrl, {
			action: 'wnc_capture_stray',
			_ajax_nonce: boot.strayNonce,
			wnc_page: boot.pageSlug || '',
			html: html
		}).done(function (res) {
			if (!res || !res.success || !res.data) {
				return;
			}
			if (res.data.fresh) {
				showIncoming(res.data.fresh);
			}
			if (typeof res.data.unread === 'number') {
				setUnread(res.data.unread);
			}
		});
	}

	showIncoming(boot.newNotices || []);
	setUnread(boot.unread || 0);
	sweepStrayNotices();
	$(document).ready(sweepStrayNotices);

	$(document).on('heartbeat-send.wnc', function (event, data) {
		data.wnc = { since: cursor };
	});

	$(document).on('heartbeat-tick.wnc', function (event, data) {
		if (!data || !data.wnc) {
			return;
		}
		if (typeof data.wnc.cursor === 'number') {
			cursor = data.wnc.cursor;
		}
		setUnread(data.wnc.unread);
		showIncoming(data.wnc.fresh || []);
	});

	var push = boot.push;
	if (!push) {
		return;
	}

	function urlB64ToUint8(base64String) {
		var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
		var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
		var raw = window.atob(base64);
		var out = new Uint8Array(raw.length);
		var i;
		for (i = 0; i < raw.length; i++) {
			out[i] = raw.charCodeAt(i);
		}
		return out;
	}

	function postPush(path, body) {
		var root = String(push.restRoot || '').replace(/\/$/, '');
		return window.fetch(root + '/' + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': push.nonce
			},
			body: JSON.stringify(body || {})
		}).then(function (res) {
			return res.json().catch(function () {
				return {};
			}).then(function (data) {
				if (!res.ok) {
					var message = (data && data.message) || 'Request failed';
					throw new Error(message);
				}
				return data;
			});
		});
	}

	function setMessage(text, isError) {
		var el = document.getElementById('wnc-push-message');
		if (!el) {
			return;
		}
		el.textContent = text || '';
		el.className = isError ? 'description wnc-push-error' : 'description';
	}

	function refreshButtons(enabled, thisBrowser) {
		var enableBtn = document.getElementById('wnc-push-enable');
		var disableBtn = document.getElementById('wnc-push-disable');
		var state = document.getElementById('wnc-push-state');
		if (state) {
			if (!enabled) {
				state.textContent = 'Off';
			} else if (thisBrowser) {
				state.textContent = 'On for this browser';
			} else {
				state.textContent = 'On, but this browser is not subscribed';
			}
		}
		if (enableBtn) {
			enableBtn.hidden = !!(enabled && thisBrowser);
			enableBtn.textContent = enabled ? 'Subscribe this browser' : 'Enable browser push';
		}
		if (disableBtn) {
			disableBtn.hidden = !enabled;
		}
	}

	function syncSubscription(reg) {
		if (!reg) {
			refreshButtons(!!push.enabled, false);
			return;
		}
		reg.pushManager.getSubscription().then(function (sub) {
			var thisBrowser = !!(sub && push.endpoints && push.endpoints.indexOf(sub.endpoint) !== -1);
			refreshButtons(!!push.enabled, thisBrowser);
		}).catch(function () {
			refreshButtons(!!push.enabled, false);
		});
	}

	if (push.enabled && push.swUrl && 'serviceWorker' in navigator) {
		navigator.serviceWorker.register(push.swUrl, { scope: push.swScope }).then(function (reg) {
			if (document.getElementById('wnc-push-enable')) {
				syncSubscription(reg);
			}
		}).catch(function () {});
	}

	var enableBtn = document.getElementById('wnc-push-enable');
	var disableBtn = document.getElementById('wnc-push-disable');
	if (!enableBtn) {
		return;
	}

	refreshButtons(!!push.enabled, false);

	enableBtn.addEventListener('click', function () {
		if (!window.isSecureContext && !push.secure) {
			setMessage('Browser push requires HTTPS.', true);
			return;
		}
		if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.Notification) {
			setMessage('This browser does not support Web Push.', true);
			return;
		}
		if (!push.publicKey) {
			setMessage('VAPID keys are not available.', true);
			return;
		}
		enableBtn.disabled = true;
		window.Notification.requestPermission().then(function (permission) {
			if (permission !== 'granted') {
				throw new Error('Notification permission was not granted.');
			}
			return navigator.serviceWorker.register(push.swUrl, { scope: push.swScope });
		}).then(function (reg) {
			return reg.pushManager.subscribe({
				userVisibleOnly: true,
				applicationServerKey: urlB64ToUint8(push.publicKey)
			});
		}).then(function (sub) {
			var json = sub.toJSON();
			return postPush('push/subscribe', {
				endpoint: json.endpoint,
				keys: json.keys
			}).then(function () {
				return json.endpoint;
			});
		}).then(function (endpoint) {
			push.enabled = true;
			push.endpoints = push.endpoints || [];
			if (push.endpoints.indexOf(endpoint) === -1) {
				push.endpoints.push(endpoint);
			}
			refreshButtons(true, true);
			setMessage('Browser push is on for this browser.', false);
		}).catch(function (err) {
			setMessage(err && err.message ? err.message : 'Could not enable browser push.', true);
		}).then(function () {
			enableBtn.disabled = false;
		});
	});

	if (disableBtn) {
		disableBtn.addEventListener('click', function () {
			disableBtn.disabled = true;
			var chain = window.Promise.resolve();
			if ('serviceWorker' in navigator) {
				chain = navigator.serviceWorker.getRegistration(push.swScope).then(function (reg) {
					if (!reg) {
						return;
					}
					return reg.pushManager.getSubscription().then(function (sub) {
						if (sub) {
							return sub.unsubscribe();
						}
					});
				});
			}
			chain.then(function () {
				return postPush('push/unsubscribe', { all: true });
			}).then(function () {
				push.enabled = false;
				push.endpoints = [];
				refreshButtons(false, false);
				setMessage('Browser push is off.', false);
			}).catch(function (err) {
				setMessage(err && err.message ? err.message : 'Could not turn off browser push.', true);
			}).then(function () {
				disableBtn.disabled = false;
			});
		});
	}
})(window.jQuery);
