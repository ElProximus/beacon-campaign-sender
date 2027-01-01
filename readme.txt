=== Beacon Campaign Sender ===
Contributors: Joe12345Campbell
Tags: email, newsletter, push notifications, ai, marketing
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-assisted email, push notification, and social campaigns for WordPress via Brevo or Amazon SES, Firebase, and Zernio.

== Description ==

**Run your entire audience — email, push, and social — from one WordPress dashboard, with AI drafting built in.**

Beacon Campaign Sender brings campaign management that usually takes three or four separate tools into a single plugin. Write once, let AI help you polish it in your own brand voice, and reach subscribers by email, mobile push, and social media — without copy-pasting between services or wiring up glue code.

**Key features**

- **Email campaigns through Brevo or Amazon SES** — compose, preview, schedule, and send with the service you choose.
- **Your own contact list (with Amazon SES)** — contacts, lists, unsubscribes, bounces, opens and clicks are kept on your own site.
- **Audience management & segmentation** — organize contacts, sync lists, and target the right people.
- **Mobile push notifications** — deliver to devices through Firebase Cloud Messaging.
- **Social publishing with Zernio** — post to 12+ platforms from the same composer.
- **AI-assisted drafting** — generate and refine campaign content with Claude (Opus 5.5, Fable 5.2, Sonnet 5.5, Haiku 5.5) and OpenAI (GPT-6.2 Sol, GPT-6.3 Astra, GPT-6 Luna) models, running as reliable background jobs.
- **Brand voice control** — keep every AI draft sounding like you.
- **Newsletter signup forms** — drop a form on any page with a shortcode, or build your own with custom HTML.
- **WordPress email routing (optional)** — route all of your site's `wp_mail()` traffic through Brevo or Amazon SES, replacing a separate SMTP plugin. If the service cannot take an email, your web host sends it instead.
- **Privacy-friendly** — subscriber, email-log, AI-job, and push-device data is stored locally on your own site. Subscriber, email-log, and push-device records integrate with WordPress personal-data exporters and erasers; AI-job records expire automatically within 30 days.

One dashboard, every channel, no glue code — so you can spend your time on the message, not the plumbing.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it through the WordPress plugins screen.
2. Activate the plugin through the `Plugins` screen in WordPress.
3. Open `Beacon Campaign Sender` in the WordPress admin.
4. Configure the integrations you plan to use.

== Frequently Asked Questions ==

= Does this plugin use external services? =

Yes. Beacon Campaign Sender can connect to external services depending on which features you enable.

= Which external services can Beacon Campaign Sender use? =

Beacon Campaign Sender can integrate with:

- Brevo for email delivery, contact lists, and campaign data
- Amazon SES for email delivery, with Amazon SNS for bounce and complaint reports
- OpenAI for AI content generation
- Anthropic for AI content generation
- Firebase Cloud Messaging for push notification delivery
- Zernio for social publishing and webhook status updates

= How do I set up Amazon SES? =

You need your own AWS account. Amazon bills you directly for what you send.

1. In Amazon SES, verify your domain and ask for production access. Until Amazon approves it, you can only write to addresses you verified.
2. In AWS IAM, make a user that may only use `ses:SendRawEmail`, `ses:SendEmail`, `ses:GetAccount` and `ses:GetEmailIdentity`, and create an access key for it.
3. In Beacon, open Settings > Email Service, enter the region and the key, save, and press Test Connection.
4. In Amazon SNS, make a topic, paste its ARN in the same screen and save. Add an HTTPS subscription to the topic with the address shown there, and choose the topic for bounces and complaints of your domain in SES. Newsletters need this, so Beacon can stop writing to dead addresses.
5. Coming from Brevo? Press Copy From Brevo before you switch newsletters to Amazon. The two are separate systems: Beacon copies once and does not keep them in step, so check Brevo yourself for anyone who unsubscribes there later.

Beacon checks the connection every night with one email to Amazon's test mailbox. Amazon bills it like any other email, about 30 a month. `ses:GetAccount` lets the check see whether your account is paused, under review or close to its daily limit.

The keys can also be set in `wp-config.php` with `BCSEND_SES_ACCESS_KEY` and `BCSEND_SES_SECRET_KEY`.

= How fast are newsletters sent through Amazon SES? =

Beacon sends in the background with WordPress's own timer (WP-Cron), a few emails per second and never faster than your Amazon limit. For large lists or sites with few visitors, let your server call `wp-cron.php` every five minutes.

Developers: `bcsend_newsletter_run_time` sets how many seconds one background run lasts (100), for web hosts that stop long jobs.

= My site is behind a proxy or CDN. Do sign-up forms work? =

Yes. Beacon knows Cloudflare and load balancers on your own network. Behind another service, visitors share a larger limit of 50 sign-ups per hour; use the `bcsend_client_ip` filter to give Beacon the visitor's real address, or `bcsend_subscribe_limits` to change the limits.

= Can someone who unsubscribed sign up again? =

Yes. With Amazon SES they get an email with a link to confirm it, because anyone can type any address into a form. With Brevo, Brevo decides.

= Does this plugin override `wp_mail()`? =

It can, but only when an administrator enables the `WordPress Email Routing` setting. When that setting is active, WordPress core emails and emails sent by other plugins can be routed through Brevo or Amazon SES instead of the site’s default mail transport.

= Will my SMTP plugin conflict? =

No. Campaign emails are always sent directly to the service you chose (Brevo or Amazon SES) and do not pass through `wp_mail()`, so your SMTP plugin is never involved in campaign delivery. If you do not enable `WordPress Email Routing`, your SMTP plugin will continue to handle all other site email normally. If you do enable `WordPress Email Routing`, Beacon Campaign Sender will route `wp_mail()` traffic from WordPress core and other plugins through that service, in which case a separate SMTP plugin is no longer needed — please deactivate it to avoid conflicts.

= How do I add an email signup form to my site? =

Add the shortcode `[bcsend_subscribe_form]` to any page, post, or text/shortcode widget. The form collects an email address and consent, plus optional first and last name. New subscribers are added to the list(s) set in Beacon Campaign Sender > Settings > Default Subscriber Lists.

If enabled (the default), the form works on any page via the shortcode or your own custom HTML. You can turn the entire signup feature off under Beacon Campaign Sender > Settings > Signup Forms, which also stops the submit script and form CSS from loading.

Optional shortcode attributes:

- `style` — "card" (default) or "inline"
- `show_names` — "true" (default) or "false"
- `button_text` — custom submit button label
- `list_ids` — comma-separated list IDs that override the default list
- `class` — extra CSS class(es) added to the form wrapper for styling

= How do I change the look of the signup form? =

You have three options, from easiest to most flexible:

1. Add CSS in Beacon Campaign Sender > Settings > Subscribe Form CSS. It applies to every subscribe form on the site, whether added by the shortcode or built as custom HTML, and is loaded after the built-in styles so your rules win. Scope rules to `.bcsend-subscribe-form` (or a class you add with the shortcode's `class` attribute) so they do not affect the rest of the page.
2. Target the form's class hooks from your theme stylesheet: `.bcsend-subscribe-form`, `.bcsend-subscribe-form-row`, `.bcsend-subscribe-form-consent`, `.bcsend-subscribe-form-fine-print`, and `.bcsend-subscribe-form-message`.
3. Use the `[bcsend_subscribe_form style="inline" class="my-form"]` attributes to drop most default styling and target your own class.

= Can I use my own HTML for the signup form? =

Yes. The plugin's submit script loads on every front-end page and handles any form that uses the expected markup, so you can build the form however you like. The required pieces are:

- The wrapper element has the class `bcsend-subscribe-form`.
- The wrapper has a `data-bcsend-rest-url` attribute pointing at the subscribe REST endpoint (`/wp-json/beacon-campaign-sender/v1/subscribe`).
- An `email` input and a `consent` checkbox.

Optional fields are `first_name`, `last_name`, `list_ids` (a hidden input; falls back to the default lists when empty), a `honeypot` anti-spam field, and a `.bcsend-subscribe-form-message` element for status messages. A ready-to-copy snippet is shown under Beacon Campaign Sender > Settings > Embed in Custom HTML.

== Uses External Services ==

= Brevo =

Beacon Campaign Sender sends email delivery requests and contact/list operations to Brevo when Brevo features are enabled.

If the optional `WordPress Email Routing` feature is enabled, Beacon Campaign Sender can also route global `wp_mail()` traffic from WordPress core and other plugins through Brevo.

Data sent:
- sender and recipient email addresses
- campaign subject and message content
- contact attributes and list identifiers

Service provider: Brevo
Service URL: https://www.brevo.com/
Privacy policy: https://www.brevo.com/legal/privacypolicy/
Terms: https://www.brevo.com/legal/termsofuse/

= Amazon SES and Amazon SNS =

If you choose Amazon SES, Beacon Campaign Sender sends email through the Amazon SES API in the AWS region you set, with your own AWS account. Contact lists, unsubscribes, opens and clicks are not sent to Amazon; they are kept in your own WordPress database.

Data sent to Amazon SES, each time an email is sent:
- sender and recipient email addresses
- email subject, message content and attachments

The connection test and the sending screens also ask Amazon SES for your account's sending limit and whether your domain is verified.

If you connect an Amazon SNS topic, Amazon SNS sends bounce and complaint reports to your site. Beacon answers Amazon's request to confirm the subscription, and downloads Amazon's public certificate to check that each report is genuine.

Service provider: Amazon Web Services
Service URL: https://aws.amazon.com/ses/ and https://aws.amazon.com/sns/
Privacy policy: https://aws.amazon.com/privacy/
Terms: https://aws.amazon.com/service-terms/

= OpenAI =

Beacon Campaign Sender sends prompts and selected campaign context to OpenAI when the OpenAI content-generation option is enabled.

Data sent:
- prompts entered by administrators
- selected post, product, image, or campaign context included in the generation request

Data stored by the service: generations run in OpenAI's background mode, which stores the request and response on OpenAI's servers (normally for at least 30 days; Zero Data Retention accounts store background responses for roughly ten minutes to enable polling) so interrupted results can be recovered.

Service provider: OpenAI
Service URL: https://openai.com/
Privacy policy: https://openai.com/policies/privacy-policy/
Terms: https://openai.com/policies/terms-of-use/

= Anthropic =

Beacon Campaign Sender sends prompts and selected campaign context to Anthropic when the Anthropic content-generation option is enabled.

Data sent:
- prompts entered by administrators
- selected post, product, image, or campaign context included in the generation request

Service provider: Anthropic
Service URL: https://www.anthropic.com/
Privacy policy: https://www.anthropic.com/privacy
Terms: https://www.anthropic.com/legal/consumer-terms

= Firebase Cloud Messaging =

Beacon Campaign Sender sends push notification requests to Firebase Cloud Messaging when manual Firebase push delivery is enabled.

Data sent:
- push notification title and message
- recipient device tokens
- optional deep link URLs

Service provider: Google Firebase
Service URL: https://firebase.google.com/
Privacy policy: https://policies.google.com/privacy
Terms: https://policies.google.com/terms

= Zernio =

Beacon Campaign Sender sends social-post publishing requests and webhook configuration data to Zernio when social publishing is enabled.

Data sent:
- social post content
- selected social account identifiers
- scheduling timestamps
- webhook endpoint URL and webhook status configuration

Service provider: Zernio
Service URL: https://zernio.com/
Privacy policy: https://zernio.com/privacy-policy
Terms: https://zernio.com/tos

= BuddyBoss App =

One-click integration with the BuddyBoss App, no configuration needed.

== Privacy ==

Beacon Campaign Sender stores the following data locally in your WordPress database:

- **Subscriber records** — email address, name, consent text, source, IP address, browser user agent, and referrer metadata for newsletter sign-ups.
- **Email logs** — recipient addresses, subject, message body, headers, attachment metadata, sender details, delivery status, and error details for transactional email troubleshooting.
- **Push-device tokens** — one token per subscribed browser or app, with its platform, subscription date, and (when the subscriber was logged in) the owning WordPress account. Tokens are deleted when a subscriber unsubscribes, on logout release, or automatically once Firebase reports them dead.
- **Newsletter contacts (with Amazon SES, or after copying from Brevo)** — email address, name and other details, lists, and whether the person may be emailed.
- **Newsletter results (with Amazon SES)** — who was sent each newsletter, and if and when that person opened it, clicked a link, unsubscribed, bounced or complained. Opens are counted with a one-pixel image and clicks with a redirect, both on your own site.
- **Addresses that may not be emailed** — kept after a contact is deleted or erased, so nobody who unsubscribed is written to again by mistake.
- **Waiting emails** — an email that neither the email service nor the web host could send is kept encrypted until it is sent, for at most 14 days.
- **AI generation jobs** — the prompt, selected campaign context, generated result, and job status for each AI generation. These records are retained for a maximum of 30 days and then deleted automatically.

WordPress personal-data export and erasure requests cover the subscriber, newsletter-contact, newsletter-result, email-log, waiting-email, and push-device records. AI-job records are not included in the exporters/erasers; they expire automatically on the 30-day schedule instead.

Data sent to external services (Brevo, Amazon SES, OpenAI, Anthropic, Firebase, Zernio) is described service-by-service in the Uses External Services section above.

== Third-Party Libraries ==

= Firebase JavaScript SDK 10.12.2 =

Beacon Campaign Sender bundles the Firebase JavaScript SDK (compat builds) for web push notifications, so no executable code is loaded from external servers at runtime.

- Files: `assets/js/vendor/firebase/firebase-app-compat.js`, `assets/js/vendor/firebase/firebase-messaging-compat.js`
- Official source: https://www.gstatic.com/firebasejs/10.12.2/firebase-app-compat.js and https://www.gstatic.com/firebasejs/10.12.2/firebase-messaging-compat.js
- Project: https://github.com/firebase/firebase-js-sdk
- License: Apache License 2.0 (Copyright Google LLC); a complete copy is bundled at `assets/js/vendor/firebase/LICENSE`

== Changelog ==

= 1.2.0 =
* New: Amazon SES as an alternative to Brevo. Choose the service for website emails and for newsletters separately under Settings > Email Service. Brevo stays the default
* New: if Amazon cannot take a website email, the web host sends it instead. If that fails too, it is kept encrypted and tried again four times over about 6 hours
* New: a red warning in the admin bar and wp-admin when an email has waited more than 6 hours, and the Email Log shows where each email stands, with Send Now
* Fixed: when Brevo refuses the API key, website emails go to the web host instead of being lost
* New: Contacts screen with search, lists, adding people, blocking and a CSV download, used when newsletters go through Amazon
* New: own unsubscribe page and one-click unsubscribe, open and click counts, and automatic blocking of dead addresses and spam complaints. Unsubscribing never stops receipts or account emails
* New: someone who unsubscribed can sign up again, and confirms it with a link in an email (Amazon SES)
* New: copy lists, contacts, blocked addresses and old reports from Brevo
* New: Stop Sending button for a newsletter that is on its way (Amazon SES). Send Now goes on with the people who did not get it yet
* New: disconnect Brevo by deleting its saved key
* New: personal data export and erasure include newsletter contacts
* New: opens and clicks can be switched off (Amazon SES)
* New: To Review on the Contacts screen lists addresses an email did not reach, with the reason in plain words and the buttons Take Off List and Keep. Beacon never takes anyone off by itself; dead addresses and spam complaints are still blocked at once (Amazon SES)
* New: automatic replies no longer count as bounces, and the reason for every bounce is kept. The queue shows how many people a newsletter reached (Amazon SES)
* New: an email on Monday morning when there are new addresses to review, and only then (Amazon SES)
* New: a nightly check that Amazon answers, that your account may send and that it takes a real email, plus a test of the bounce reports after a week without any. Beacon only tells you when something is wrong, and once when it works again. Check Now and an on/off switch are under Settings > Email Service
* New: when email stops going out through Amazon, Beacon checks again every 15 minutes for an hour and then every hour for a day, warns after 15 minutes, 4, 8, 16 and 24 hours, and says so in wp-admin until it works again. Choose who gets the warnings under Settings > Email Service (Amazon SES)
* Changed: with email routing on, WordPress email that Brevo cannot take goes to your web host, and the site's administrator gets one email a day about it
* Changed: email routing respects the `wp_mail_content_type` filter, and accepts named attachments
* Changed: sign-ups are limited to 200 an hour for the whole site. Filter: `bcsend_subscribe_limits`
* For developers: with Amazon SES, `Bcsend_Subscriber_Ingest::register()` can also return the status `confirm_email` or `blocked`; `bcsend_subscriber_registered` does not fire for those
* Changed: sign-up forms count attempts by the visitor's real address, which can no longer be faked with a header. Sites behind their own proxy can use the `bcsend_client_ip` filter

= 1.1.4 =
* Fixed: switching the plugin on for the first time stopped with a critical error (since 1.1.0). Sites where it was already active were not affected

= 1.1.3 =
* New: Claude Opus 5.5 (new recommended default), Fable 5.2 (premium), Sonnet 5.5 (economical) and Haiku 5.5 (lowest cost)
* New: OpenAI GPT-6.2 Sol (new recommended default), GPT-6.3 Astra (premium), GPT-6 Luna (economical) and GPT-6.1 Terra, all with background-mode generation
* Your saved model choice is never changed. Fresh installs start on the new defaults, which cost less than the old ones. Older models stay selectable under "Previous generation"
* The Fable refusal fallback now retries on Claude Opus 5.5
* Security: AI background-job requests never follow redirects, so the job token cannot be forwarded to another host, and they verify the site's TLS certificate wherever it can be verified. Sites with self-signed certificates keep the WordPress default, and the scheduled backstop still runs any job a failed request misses. Filter: `bcsend_loopback_sslverify`
* New: Settings > Sending has a mailing address field and an SPF / DKIM / DMARC check of your From domain with plain-English fixes. The address is required before campaigns can be sent and is printed in the footer, or wherever {{mailing_address}} appears. The footer is only skipped when the email already shows every line of the address, so mentioning your business name alone never drops it
* New: pre-send checks above the Approve button: a missing mailing address blocks sending, and dead links, duplicate unsubscribe lines or raw placeholders show a warning
* New: Brevo campaigns translate Beacon merge tags (e.g. {{first_name|there}}) to Brevo syntax; test emails show the real footer and personalized merge tags; the dashboard has a Sending Health card
* New: log retention can be set per data type, and Email Log privacy mode is two buttons
* Fix: sign-up records could stay "pending" and the retry job could push already-confirmed sign-ups to Brevo again
* Fix: Brevo message IDs were never stored in the Email Log
* Fix: a footer that already contained {{unsubscribe}} or {{ mailing_address }} (with or without spaces) got a second copy
* Fix: site mail dropped recipients written as <a@example.com> with no display name

= 1.1.2 =
* Fix: after the site's WordPress security keys (AUTH_KEY) changed or the site moved host, saved API keys could no longer be read - and the Settings page then silently discarded any new key you typed, because it hid the "Replace saved key" checkbox while still keeping the unreadable old value. A key that can no longer be read is now treated as missing, so entering it again just works
* New: Settings shows a clear notice naming exactly which saved keys (Brevo, Anthropic, OpenAI, Firebase, Zernio) can no longer be read and need entering again

= 1.1.1 =
* New: Claude Fable 5.1 (Anthropic's most capable model) with the same one-time Opus 5 fallback after a safety refusal; Fable 5 moves to Legacy
* New: GPT-6 Astra (OpenAI's most capable model) with background-mode generation; GPT-5.6 Terra stays the recommended default
* Fix: AI generation jobs died instantly on LiteSpeed hosts - the server kills a request the moment its caller disconnects, so background workers never reached the AI provider; the worker now finishes its HTTP response first (litespeed_finish_request / fastcgi_finish_request) and keeps running
* Fix: the campaign controls column no longer pins to the top when it is taller than the window, which trapped its lower fields under the Save/Approve bar; it pins only when it fits, and focused fields scroll clear of the bar
* Improved: the email preview now grows to show the entire email - no inner scrollbar - and re-fits when images load, the content changes, or the window resizes
* Improved: unchecking Include Email no longer hides the preview panel and shifts the whole composer; the preview stays in place, paused and dimmed, with a card that turns email back on in one click
* New: three template abilities for connected AI clients - get-template (full HTML), create-template, and update-template (rename, replace HTML, set as default); list-templates now reports which template is the default

= 1.1.0 =
**AI generation**
- Generation now runs as a tracked background job instead of one long browser request: a live status with elapsed time, survives page reloads and closed tabs (results finished while you were away are offered as Apply/Discard), never runs the same job twice, and protects newer edits from being overwritten by a late result.
- The campaign composer now pauses editing and delivery controls while an AI result is expected to apply automatically. If OpenAI recovery or a fallback decision takes over, editing unlocks and the eventual result requires Apply/Discard.
- New AI models: Claude Opus 5 (recommended), Sonnet 5 (fast and economical), and Fable 5 (premium, opt-in) with previous Claude models under Legacy; OpenAI GPT-5.6 Terra (recommended), Sol, and Luna running in OpenAI's server-side background mode. Existing installs keep their saved model.
- If Fable 5's stricter safety system declines an ordinary request, Beacon retries once on Opus 5 and labels the result honestly (on by default, refusals only - never errors or timeouts).
- Interrupted OpenAI generations are recovered from OpenAI's servers instead of abandoning an already-billed result; gateway timeouts (HTTP 408/504/524) are never retried automatically, so a slow generation can no longer be billed twice.
- A generation can no longer be started for a deleted or already-sent campaign, and a dead background job can no longer block a campaign for other users.

**Composer & social**
- Save/schedule results (including validation errors) appear right next to the buttons and stay until addressed, instead of a vanishing top-of-page notice.
- Flat one-click social account checkboxes replace the platform-toggle + dropdown flow; "Include Social Posts" only changes when you change it and round-trips faithfully.
- Settings > Social composer defaults: mark accounts as defaults (one per platform, enforced) and optionally start new campaigns with social on; syncing accounts preserves your defaults.
- Character counters actually work (280 X/Twitter, 3,000 LinkedIn, 2,200 Instagram).

**Templates**
- The Templates screen shows each whole email scaled to its card; click a design to start a campaign from it.
- A real default template (pinned first with a star) replaces the old Base Template setting, with automatic migration; deleting the default promotes another. Every new campaign opens with the default loaded.
- Template preview is a proper centered modal (Esc, x, or click-outside to close).

**Push notifications**
- Push works without any companion app: web push via Firebase (service worker, subscribe button or floating bell), Firebase Topics for existing apps, token import, and an open registration endpoint for custom apps with an app-key path.
- Custom-app device ownership now requires per-user WordPress REST authentication; the shared app key alone can register only an anonymous All Subscribers device. Anonymous browser token refreshes no longer erase a known owner, and browser logout explicitly releases the association on shared devices.
- Device registry with per-IP throttling and a capacity cap that counts only active devices; dead tokens are cleaned up automatically after 30 days, and a Remove Stale Devices button frees capacity immediately.
- Test Push is implemented for Firebase-only sites; pushes stuck mid-send recover automatically and can be deleted; Firebase topic names are no longer silently lowercased.

**Reliability & security**
- Settings saves are side-effect free while cleaning input: remote syncs (Zernio webhook, Brevo domain check) fire exactly once per save and only when their fields changed - a slow third party no longer freezes saving unrelated settings.
- Users granted the plugin's own manage capability can actually save Settings (previously blocked by a WordPress core capability check).
- Destructive template actions (delete, duplicate, change default) require the manager capability; delegated campaign editors keep their full visible workflow.
- Rejected webhook requests can no longer flood the database or bury legitimate diagnostics; schema checks run once per upgrade instead of ~25 queries on every page view; background workers no longer leak the campaign author's identity into later tasks.
- If stored API keys can no longer be decrypted (e.g. security keys rotated during a host migration), Beacon says so and asks for re-entry instead of sending unusable values to providers.
- Multisite: network activation sets up every site, new sites are provisioned automatically, and uninstall cleans the whole network.
- Removed a hardcoded fallback subscriber list; an empty Default Subscriber Lists setting now honestly means no default lists.

= 1.0.6 (unreleased) =
- Composer save and schedule results (including validation errors) now appear right next to the Save/Schedule buttons and stay visible until addressed, instead of a top-of-page notice that disappears after five seconds.
- Replaced the social platform toggle + account dropdown flow with flat one-click account checkboxes: every connected account is listed visibly and picking one is a single click.
- Generated content no longer switches on "Include Social Posts" by itself; the checkbox only changes when you change it, and its saved state is restored faithfully when reopening a campaign.
- New Settings > Social composer defaults: mark connected accounts as defaults and optionally start every new campaign with social posting on and those accounts pre-selected.

= 1.0.5 =
- Added a Settings > Access tab to grant campaign access (Dashboard, Composer, and Campaign Queue) to existing Author-or-higher users without making them administrators.
- Assigned non-admin users get a streamlined, mobile-friendly campaign workspace with the WordPress admin sidebar, toolbar, and footer hidden on those screens, plus quick links back to WP Admin, their profile, and log out.
- Made the Composer mobile-responsive so campaigns can be created and sent from a phone.
- Hardened API key handling: saved secrets (Brevo, Zernio, Anthropic, OpenAI, and the Firebase service account) are no longer printed back into the settings form and are only overwritten when you explicitly choose to replace them, ignoring browser autofill.
- Retired the separate Campaign Manager role in favor of the per-user Access settings.

= 1.0.4 =
- Added an "Enable signup forms" setting (on by default). When unchecked, the [bcsend_subscribe_form] shortcode renders nothing, the submit script and form CSS no longer load, and the subscribe endpoint rejects submissions.

= 1.0.3 =
- Documented the public subscribe form: added the [bcsend_subscribe_form] shortcode usage to the readme and the Settings screen.
- Added a "class" shortcode attribute for adding custom CSS classes to the form wrapper.
- Added a "Subscribe Form CSS" setting that is applied after the default styles for easy restyling.
- The subscribe submit handler now loads on all front-end pages, so custom HTML forms using the documented markup work without the shortcode. Added an "Embed in Custom HTML" reference snippet to Settings.
- Updated the selectable Anthropic models to the current lineup: added Claude Opus 4.8 and Opus 4.7, kept Sonnet 4.6 (recommended) and Haiku 4.5, and marked Opus 4.6 as legacy.
- Subscribe Form CSS now also loads on pages that use only custom HTML forms, not just shortcode pages.
- The subscribe form status message no longer clears custom classes on submit; only the is-success and is-error state classes are toggled.
- Added GPT-5.5 to the OpenAI model choices and removed GPT-4.1 mini.

= 1.0.2 =
- Reply-To moved from the campaign composer to plugin Settings, with optional per-campaign override available to automations.
- Added "Sync Brevo Lists" button to the Audiences screen and "Regenerate HTML" button to the campaign composer.
- Scheduled sends now create or update the Brevo campaign at send time; composer preview emails use the same direct Brevo path for accurate Reply-To handling.
- Shortened the readme short description to meet the WordPress.org 150-character limit.

= 1.0.1 =
- Keeps the Abilities Bridge integration card visible for discoverability and populates abilities only after the Bridge integration setting is enabled.
- Campaign composer Reply-To field now suggests addresses derived from the site's admin email and domain instead of hardcoded defaults.

= 1.0.0 =
- Initial public release on WordPress.org.
