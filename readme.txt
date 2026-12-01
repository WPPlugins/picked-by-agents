=== Picked by Agents ===
Contributors: gregm711
Tags: ai, seo, structured data, chatgpt, analytics
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your site to Picked by Agents. See visits from AI assistants and people, and make the fixes you approve, with undo and pause.

== Description ==

Picked by Agents checks how AI assistants like ChatGPT and Perplexity, and search engines, see your business, and finds what to fix. This plugin is how that work reaches your site. It needs a Picked by Agents account and does nothing until its key is added.

It does three things.

* It makes the fixes you approve in your Picked by Agents account. A page title, a page description, your business details as structured data, a file a search engine asks for to confirm you own the site, a redirect, or a new draft page for you to read and publish. Each change is kept in your WordPress, so your pages never wait on our service and keep their changes if it is down. Settings, Picked by Agents lists every change with Undo, and one switch pauses them all. Your choice wins, and we do not put back what you took off. It never edits a page you wrote; a new page arrives only as a draft.
* It works with Yoast SEO and All in One SEO through their supported filters. It reuses a matching business entity instead of adding another. With a recognized unsupported SEO plugin it leaves titles, descriptions and structured data alone.
* It counts visits. AI crawlers and assistants are counted when a visit reaches WordPress, so a page cache in front of your site means that count is partial. People are counted by a small script that is part of this plugin. It sets no cookies, keeps nothing in the browser, never reads what anyone types, and is not added for signed-in users who can edit posts.

== External services ==

This plugin connects to Picked by Agents (pickedbyagents.com), the service it is part of, once you add your key. Nothing is sent before that.

* About every 15 minutes it checks in with pickedbyagents.com. It sends which kinds of change it can make on your site, which SEO plugin you use, whether changes are paused, and where each change stands. It receives the changes you approved and the list of AI crawlers to watch for.
* When an AI crawler or assistant fetches a page, or a person arrives from one, it sends the page address, the user agent, the response status, the referring page, the time, and the IP address of crawlers (never of people).
* The script that counts people sends the page address, the referring page and the kind of step taken (a call, an email, a form, a link to another site) to pickedbyagents.com.

Terms of use https://pickedbyagents.com/terms
Privacy policy https://pickedbyagents.com/privacy

== Installation ==

1. If you downloaded the plugin from your Picked by Agents account, upload it in Plugins, Add New, Upload Plugin, then activate it. Its key is already inside.
2. Otherwise install it from the plugin directory, activate it, then add the key from your account in Settings, Picked by Agents.

You can also set the key in wp-config.php with define( 'PICKBYAG_KEY', 'pbac_...' );

The key stays when the plugin updates.

== Frequently Asked Questions ==

= How do I take a change off? =

Settings, Picked by Agents. Undo takes one change off, Pause takes them all off. Both work even when our service cannot be reached.

= Does it slow my site down? =

Pages use locally stored settings and do not fetch fixes from our service. Crawler reporting runs at shutdown, after sending the response where the host supports it.

== Changelog ==

= 0.4.1 =
Sanitizes visit data and uses a distinct WordPress prefix. Existing connection settings and local changes carry over.

= 0.4.0 =
Fixes are kept and applied in your WordPress, with undo and pause. Works with Yoast SEO and All in One SEO. Can make a new draft page. The script that counts people is now part of the plugin. Updates come from the plugin directory.

= 0.3.0 =
Can carry fixes we make for you.

= 0.2.0 =
Counts people and what they do.

= 0.1.0 =
First release.

== Upgrade Notice ==

= 0.4.0 =
Undo and pause for every change, and support for Yoast SEO and All in One SEO.
