=== My advanced self hosted mail gateway ===
Contributors: anton.aleksandrov
Donate link: https://wpmail.io/
Tags: smtp, api, wpmail, mail, gateway
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.1.9
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WordPress email through an HTTP API gateway instead of local SMTP, with a per-site local queue and delivery history. Host centralized mail gateway yourself and connect multiple Wordpress sites through it.

== Description ==

My advanced self hosted mail gateway replaces WordPress `wp_mail()` when activated so outbound messages are stored in a local queue first, then delivered over HTTPS to your email gateway. This approach is mainly ment to help those, who have their outgoing mail being blocked or requires central source of outgoing emails.

Email gateway can then have one or more gateways for your outgoing emails - deliver them through other SMTP service, push to another API or deliver as a message in Telegram. More gateway types to come. A no-delivery gateway is a great option, if you want to just test outgoing email in your Wordpress without actually sending anything. 


Features:

* Local queue with status tracking (new, sending, sent, error)
* Hosted gateway (api.wpmail.io), self-hosted gateway hostname, or offline / local-queue mode
* Per-site API keys and mail history under Tools → Email API settings
* Multisite support: network-activate once; each subsite keeps its own keys, queue, and settings
* Resend failed or previously sent messages when a live gateway is configured
* Forward a queued message to another recipient (creates a new queue row; original history kept)

Service documentation:

* Privacy: https://wpmail.io/privacy.html
* Terms of Use: https://wpmail.io/terms.html


== Installation ==

1. Upload the `my-advanced-self-hosted-mail-gateway` folder to `/wp-content/plugins/`.
2. On Multisite, network-activate the plugin from Network Admin → Plugins.
3. On each site, open Tools → Email API settings, enter your API keys (or choose Offline mode), save, then Activate.
4. On a single-site install that is not Multisite, activate the plugin and configure it under Tools → Email API settings.

== Frequently Asked Questions ==

= Does each Multisite subsite share the same API keys? =

No. The plugin must be network-activated, but keys, queue tables, and the settings UI are per site.

= What is Offline mode? =

Offline mode stores messages in the site database only and does not call a remote gateway. Useful for staging.

= When does the plugin contact a remote server? =

Only when a live gateway is selected: on Save/Activate the plugin may validate API keys, and when active it sends queued mail to the gateway over HTTPS. Offline mode does not make those calls.

= Where is privacy information? =

See the Privacy section below, https://wpmail.io/privacy.html, and https://wpmail.io/terms.html

== Privacy ==

When the plugin is active and not in offline mode, email content (recipients, subject, body, headers, and attachments) is sent over HTTPS to the configured gateway (api.wpmail.io or a self-hosted host you choose), using the API keys entered in that site's settings. Saving settings or activating may call the gateway validate API with those keys. Offline mode stores mail only in the site's WordPress database and does not send it to a remote gateway.

More information:

* https://wpmail.io/privacy.html
* https://wpmail.io/terms.html

== Changelog ==

= 0.1.9 =
* Minor text and visual changes.

= 0.1.8 =
* Require WordPress 6.2+ and escape custom table names with $wpdb->prepare( '%i' ).
* Clear Plugin Check DirectDatabaseQuery / UnescapedDBParameter / wp_mail prefix warnings.

= 0.1.7 =
* Align plugin slug, text domain, and display name for WordPress.org.
* Fix Stable Tag / Version match and translators comments for Plugin Check.

= 0.1 =
* Initial public release candidate: local queue, hosted/self-hosted/offline modes, Multisite per-site configuration.

== Upgrade Notice ==

= 0.1.8 =
Requires WordPress 6.2+. Plugin Check database and wp_mail warnings addressed.

