# WP Notification Center

Standalone WordPress plugin for [chartclock.com](https://chartclock.com). This repository is the plugin. Place it in `wp-content/plugins/` as its own directory and activate **WP Notifications Center**.

It is not part of the ChartClock plugin. Do not copy these files into a ChartClock plugin directory.

wp-admin only. The public site is unchanged.

* Admin notices and update nags are captured off the top of every wp-admin page, including the Notifications list and Settings. WordPress update data is not deleted.
* New notices toast at the top right and fade.
* The admin bar bell, with an unread count, sits immediately to the right of Howdy and opens the inbox.
* The left menu item **Notifications** has **All Notifications** and **Settings**.
* Settings cover toasts and optional browser Web Push. The plugin generates its own VAPID keys. Push stays off until an administrator enables it. No third-party push vendor.

WordPress plugin details are in `readme.txt`.
