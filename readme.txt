=== Form Sync Core ===
Contributors: amrnetguy
Tags: formidable, divi, google sheets, mailchimp, hubspot, kit, activecampaign, zapier
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send form submissions (Formidable Forms and Divi's contact form) to Google Sheets, with retries, status tracking and a safe manual purge. Form Sync Pro adds Mailchimp, HubSpot, Kit, ActiveCampaign and Zapier / webhooks.

== Description ==

**Free:** Google Sheets. **Form Sync Pro** (licence key from the store): Mailchimp, HubSpot, Kit (ConvertKit), ActiveCampaign, Zapier / webhooks (also Make, n8n or any https address), "Request a connection" to ask for another service, and AI assistant support (WordPress abilities, for example through WPVibe). Enter the key in Form Sync > Get Pro. Without an active licence, Pro destinations are paused: their settings stay saved, new submissions are recorded as "needs Pro" and can be retried once the licence is active.


* Pick the destinations for each form and the order they run in.
* Every destination runs on its own. If one fails, the others still run.
* Sending happens in the background (Action Scheduler), so the form never slows down.
* Automatic retries for rate limits and server errors (1 min, 5 min, 30 min, 2 hours by default).
* Errors that a retry can't fix (wrong key, missing permission) are marked Failed right away.
* Status screen: Success / Pending / Failed per form, last error, "Retry now".
* Manual purge: deletes only submissions delivered to every destination, after you confirm. Pending and Failed are always kept. Nothing is ever deleted automatically.
* Your form's notification emails are not changed.
* People who unsubscribed in Mailchimp, HubSpot, Kit or ActiveCampaign are never re-subscribed.

== Installation ==

1. Use Formidable Forms, or Divi's own Contact Form module.
2. Upload and activate Form Sync Core.
3. Form Sync > Settings: turn on the destinations you want, paste their keys, click Test connection.
4. Form Sync > Forms: pick a form, tick destinations, set the order, map the fields, save.
5. Submit the form and watch Form Sync > Status.

Keys can also go in wp-config.php instead of the database:

    define( 'FSC_GOOGLE_SERVICE_ACCOUNT_JSON', '{...json key...}' );
    define( 'FSC_MAILCHIMP_API_KEY', 'xxxx-us21' );
    define( 'FSC_HUBSPOT_TOKEN', 'pat-...' );
    define( 'FSC_KIT_API_KEY', 'kit_...' );
    define( 'FSC_ACTIVECAMPAIGN_API', 'https://youraccount.api-us1.com|key' );

Keys saved in the database are encrypted with your site's WordPress salts. If you change the salts, paste the keys again.

== Email check ==

The email check uses your server's own DNS lookups and a bundled list of throwaway domains (data/disposable-domains.txt, from the CC0 disposable-email-domains project). No address is sent to any outside checking service. It cannot prove a mailbox exists at a real provider such as Gmail.

== External services ==

This plugin sends form data only to the services you turn on and connect to a form.

* Google Sheets API and Google OAuth (sheets.googleapis.com, oauth2.googleapis.com): appends a row with the mapped fields to your sheet. Google Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy
* Mailchimp Marketing API (<dc>.api.mailchimp.com): adds or updates the contact in your audience. Terms: https://mailchimp.com/legal/terms/ Privacy: https://www.intuit.com/privacy/statement/
* HubSpot CRM and Communication Preferences APIs (api.hubapi.com): creates or updates the contact and, if you pick a newsletter for the form, subscribes them to it. Terms: https://legal.hubspot.com/terms-of-service Privacy: https://legal.hubspot.com/privacy-policy
* Kit API (api.kit.com): adds or updates the subscriber and, if you pick them, adds a Kit form and tag. Terms: https://kit.com/terms Privacy: https://kit.com/privacy
* ActiveCampaign API (the address of your own account): adds or updates the contact and, if you pick them, adds a list and tag. Terms: https://www.activecampaign.com/legal/terms-of-service Privacy: https://www.activecampaign.com/legal/privacy-policy
* Zapier / webhooks (Pro): posts the submission as JSON to the address you paste for a form (for example hooks.zapier.com). Zapier Terms: https://zapier.com/legal Privacy: https://zapier.com/privacy
* The plugin's store (tech.amrnetguy.com): once a day asks for updates and, with a licence key, checks the licence. Sends only the plugin version, this site's address and the key. "Request a connection" (Pro) sends what you type into it, through the store, to the plugin's author.

Form data is not sent anywhere until you add credentials and connect a form.

== Webhook format (Pro) ==

POST, JSON: {"event":"form.submitted","id":"<uuid, same on retries>","created_at":"2026-12-25T18:04:05Z","test":false,"plugin":"form-sync-core","version":"0.5.0","site":"https://example.com/","data":{...}}. "data" is flat: every form field (named after its label, or the name you type in the mapping), plus form_name, form_type, site_name, site_url, submission_id and form_id. Headers: X-Webhook-Event, X-Webhook-Id, X-Webhook-Timestamp and X-Webhook-Signature (sha256= HMAC-SHA256 of "timestamp.body" with the secret shown in Settings). A 2xx answer counts as delivered, 410 stops, anything else is retried. "Send test" sends the form's fields with sample values and "test": true.

== Frequently Asked Questions ==

= Sending is slow or only happens when I visit the site =
WordPress background tasks run when someone visits. For reliable timing, ask your host to call wp-cron.php from a real cron job every 1 to 5 minutes.

= What happens to entries from before I installed the plugin? =
They are never sent or deleted automatically. Use Form Sync > Send older entries to send them on purpose, or the Purge screen to delete them by date.

= Where is the data kept? =
An encrypted copy of each tracked submission's mapped fields is kept so retries work even for forms that don't store entries. It is deleted when you purge that submission.

= Which Divi forms work? =
Divi's Contact Form module, on pages, in Theme Builder headers, bodies and footers, and in global library items. Open Form Sync > Forms after adding a form so it is found. Divi emails submissions but does not save them, so only submissions sent after you connect the form are synced. If you copy a page, the copy's form is a new form: connect it too. Divi's Email Optin module is not supported.

= Uninstall =
Uninstalling removes keys and settings. Sync tables are removed only if FSC_REMOVE_DATA_ON_UNINSTALL is true in wp-config.php. Form entries are never touched.

== Changelog ==

= 1.1.0 =
* New (Pro): Kit, formerly ConvertKit. Adds people to a Kit form with its confirmation email (double opt-in), or subscribes them right away; optional tag and custom fields.
* New (Pro): ActiveCampaign. Creates or updates the contact, with custom fields, and optionally adds a list and a tag.
* Both can sign people up only when a checkbox on the form is ticked, and never re-subscribe anyone who unsubscribed.
* The HubSpot and Mailchimp key instructions match their current rules: HubSpot service keys replace private apps, and new Mailchimp keys last one year.

= 1.0.1 =
* Fix: saved connections and the licence key keep working when the site's WordPress security keys (salts) change, for example through a security plugin. Form Sync keeps its own key in a small file in wp-content (form-sync-key-1.php); keep that file when you move the site.
* New: links to the guides, FAQs and support in the Form Sync menu, at the bottom of its screens and on the Plugins screen.

= 1.0.0 =
* New: "Try Pro free for 30 days, no card needed" under Form Sync > Get Pro, when the store offers a trial. When it ends, the site goes back to the free version and Pro settings stay saved.
* New: "Check the licence again" button, for right after buying or renewing.
* New (Pro): AI assistants such as Claude and ChatGPT can check the sync status, list failed or blocked submissions and send them again, after you say yes. Works through WordPress abilities, for example with the WPVibe plugin. What visitors typed is never shown to the assistant.

= 0.6.0 =
* New: works with Divi's own Contact Form module, on pages, in the Theme Builder and in global library items. Submissions that fail Divi's captcha, spam or required-field checks are never sent.

= 0.5.1 =
* Updates from the store: the "Enable auto-updates" switch is always shown, and an update gets a fresh download link just before it installs (links last one hour).
* First release published on the store.

= 0.5.0 =
* Free and Pro. Free: Google Sheets. Form Sync Pro (licence key): Mailchimp, HubSpot and the new Zapier / webhook destination. Sites that already use Mailchimp or HubSpot keep every setting; they pause until the key is entered, and nothing is lost (new submissions wait as "needs Pro" for Retry).
* New: Zapier / webhook destination (Pro), one address per form, signed requests, "Send test".
* New: Request a connection (Pro): ask for another service from inside the plugin.
* New: updates from the plugin's store through the WordPress Updates screen, signature-checked.

= 0.4.1 =
* HubSpot: dates are now sent the way each property expects. Date-only properties get the site's local day (HubSpot needs midnight UTC); date-and-time properties get the exact time. Fixes "INVALID_DATE ... not midnight" errors.

= 0.4.0 =
* Email check (spam protection), on by default: before anything is sent, the email must have a valid format, a domain that can receive email (MX or A record), and not be a throwaway service (about 12,000 domains, plus your own list). Failing submissions are kept as Blocked with the reason, with a "Send anyway" button. DNS outages are retried, never treated as fake. Also applies to Send older entries. Purge can optionally delete Blocked submissions.

= 0.3.0 =
* HubSpot: pick a newsletter (subscription type) per form, so each website can have its own. Optional "only subscribe when this field is filled in" for contact forms with a sign-up checkbox. People who unsubscribed (from that newsletter or from all email) are never re-subscribed.

= 0.2.0 =
* New: Form Sync > Send older entries. Sends entries saved before Form Sync was set up for a form, in the background, with the usual retries. Never sends an entry twice.

= 0.1.1 =
* Google Sheets: header row is re-read on Retry now, after saving form settings, and whenever a mapped column is missing. Empty header rows are never cached.
* New submissions start sending within seconds, even from the front end.
* Status screen: Background queue box with "Send due items now" and a link to only Form Sync jobs.

= 0.1.0 =
* First version: Formidable Forms source; Google Sheets, Mailchimp and HubSpot destinations.
