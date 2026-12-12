/* global self, clients */

self.addEventListener('push', function (event) {
	var data = {
		title: 'Notifications',
		body: 'New admin notification',
		url: '/wp-admin/admin.php?page=wp-notifications-center',
		icon: ''
	};

	if (event.data) {
		try {
			var parsed = event.data.json();
			if (parsed && typeof parsed === 'object') {
				data.title = parsed.title || data.title;
				data.body = parsed.body || data.body;
				data.url = parsed.url || data.url;
				data.icon = parsed.icon || '';
			}
		} catch (error) {
			data.body = event.data.text();
		}
	}

	event.waitUntil(
		self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (windowClients) {
			var focusedAdmin = windowClients.some(function (client) {
				return client.focused && client.url.indexOf('/wp-admin') !== -1;
			});
			if (focusedAdmin) {
				return;
			}
			var options = {
				body: data.body,
				data: { url: data.url }
			};
			if (data.icon) {
				options.icon = data.icon;
			}
			return self.registration.showNotification(data.title, options);
		})
	);
});

self.addEventListener('notificationclick', function (event) {
	event.notification.close();
	var url = (event.notification.data && event.notification.data.url) || '/wp-admin/';
	event.waitUntil(self.clients.openWindow(url));
});
