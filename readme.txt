=== Performant Spam Protection ===
Tags: spam, anti-spam, honeypot, contact form, comments
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stops form and comment spam without captchas or outside services. Every blocked message is kept and can be recovered.

== Description ==

Performant Spam Protection is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* The blocked-submissions log table: created on activation (on every site of a network), kept on deactivation.
* The log is pruned daily: rows older than 30 days are deleted, then the oldest rows above 1,000, 500 at a time. Both limits can be changed with the perfspam_retention_days and perfspam_max_rows filters.
* The token: POST performant-spam/v1/token hands a visitor a signed token for a protected form, valid for 12 hours (filter perfspam_token_ttl). Nothing is stored to issue or check one, and the response is never cached. Integrations register their forms with the perfspam_forms filter.
* The checks: a hidden field named differently on each site, a minimum of 3 seconds from first using the form to sending it (filter perfspam_min_seconds), and the signed token. A submission passes only with all three; otherwise it is blocked with one reason in plain words. The perfspam_skip_check filter lets a submission through unchecked.
* Comments: the comment form is protected. A comment sent through it that fails a check is kept in the log with its reason and the visitor sees "Your comment could not be sent" (HTTP 403); a comment that passes goes on unchanged, to Akismet too. Trackbacks, pingbacks, REST and replies from the admin screens are not checked.
* Registration: the WordPress registration form (and the multisite signup form) is protected while registration is open. A registration that fails a check is kept in the log with its reason (user name and email only, never a password), no account is created, and the form shows "Your registration could not be sent. Please try again." Users added by an administrator are not checked.
* WooCommerce registration: when WooCommerce is active and "Allow customers to create an account on the My account page" is on, the My Account registration form is protected. A registration that fails a check is kept in the log with its reason (user name, if the form has one, and email; never a password), no customer is created, and WooCommerce shows "Your registration could not be sent. Please try again." Checkout's create-account fields are not checked.
* Contact Form 7: when Contact Form 7 is active, every one of its forms is protected. A message that fails a check is kept in the log with its reason and the form's own field values (an uploaded file's name only; files are not kept), Contact Form 7 sends no mail and shows the form's own spam message (editable in its Messages tab). A message that passes goes on unchanged. Not spam sends it through Contact Form 7's own mail, as if it had passed, without any attachment; if the form has been deleted, the row stays held.
* WPForms Lite: when WPForms is active, every one of its forms is protected, through its normal and its AJAX submit. A message that fails a check is kept in the log with its reason and the form's fields (label, type and value; never a password; an uploaded file's name only), WPForms sends no notification and the form shows "Your message could not be sent. Please try again." A message that passes goes on unchanged. Not spam sends the form's notifications through WPForms with the stored values, as if it had passed, without any attachment (WPForms Lite keeps no entries, so none is added); if the form has been deleted or sends no notification, the row stays held and the screen says why.
* Fluent Forms: when Fluent Forms is active, every one of its forms is protected, through its AJAX submit. A message that fails a check is kept in the log with its reason and the form's field values (never a password or Fluent Forms' internal fields; an uploaded file's name only), Fluent Forms stores no entry and sends no notification, and the form shows "Your message could not be sent. Please try again." A message that passes goes on unchanged. Not spam runs the stored values through Fluent Forms' own submission handling, as if it had passed: the entry is stored with its other entries and its notifications are sent, without any attachment; if the form has been deleted or no longer accepts the entry, the row stays held and the screen says why.
* bbPress: when bbPress is active, its new-topic and new-reply forms are protected (not the edit forms). A topic or reply that fails a check is kept in the log with its reason, its title, content, tags, forum or topic, and who sent it (the user, or an anonymous poster's name, email and website); bbPress saves nothing and shows "Error: Your post could not be sent. Please try again." A post that passes goes on unchanged. The log names them "bbPress topics" and "bbPress replies". Not spam inserts the topic or reply through bbPress, and bbPress's own moderation settings decide whether it waits as pending; if the forum or topic has been deleted or closed, the row stays held and the screen says why.
* The log screen, Settings → Spam Protection: held submissions newest first, with the form, the time, the reason in plain words and the message; search, Form and Reason filters, and Delete (single and bulk), which empties the message and IP. Each integration names its form with the perfspam_form_name filter. Who can see it: manage_options, filter perfspam_capability. If the log table is missing, a Repair button recreates it.
* Not spam: on the log screen (row and bulk action on Held), or POST performant-spam/v1/log/<id>/release. A blocked comment is posted as the visitor sent it, and the site's discussion settings decide whether it waits for moderation; the row moves to Released. If it can't be delivered (the post is gone, or the form's plugin is inactive) the row stays held and the screen says why.
* Who is never checked: logged-in users who can edit posts (filter perfspam_trusted_capability), and, set on the new Settings tab of Settings → Spam Protection, an allow-list of email addresses (a submission with one of them in any field) and of IP addresses (IPv4 or IPv6, exact addresses). Saving drops blank lines and duplicates and names any line that is not a valid address; it is not saved. The lists are stored in one option that is never autoloaded.
