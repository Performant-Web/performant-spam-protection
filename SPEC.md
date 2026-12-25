# SPEC: Performant Spam Protection

| Field | Value |
| --- | --- |
| Slug | `performant-spam-protection` (free on WordPress.org when checked 2026-12-06; recheck before the repo is created) |
| Status | approved (Mike, 2026-12-16 17:58 Toronto, planning chat: "all approved"); the parity rows marked **decide** are still his |
| Category | site-health-performance |
| Last updated | 2026-12-16 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-spam-protection.md` |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfspam_` (options, hooks, tables); REST `performant-spam/v1`; namespace `Performant\SpamProtection` |

## 1. One-liner
Stops form and comment spam without captchas or outside services. Every blocked message is kept and can be recovered.

## 2. Who has the problem
Anyone with a contact form or comments: the inbox fills with junk, and the usual cures are a captcha that annoys real people, or a service that sends every visitor's message and IP address to another company. Owners also fear the opposite failure: a real enquiry silently thrown away.

## 3. The pains we fix (146 low-star reviews across the top plugins; shares overlap)
- **P1 It does not stop the spam (50%):** "Never used it but got spammed".
- **P2 Clutter (30%):** "Useless Entry in WordPress Menu"; settings pages that exist to sell something.
- **P3 Billing (23%):** "they won't send you a verification code if you do not pay".

## 4. Competitors and our angle
The largest category in our catalogue: 8,906,000+ installs across 98 plugins. Akismet (5,000,000+, 4.7★) works by sending each submission to its service and needs an account; Antispam Bee (700,000+, 4.8★) is local and covers comments only; WP Armour Honeypot (400,000+, 5.0★) is the closest to us and is liked for being invisible. **Our angle:** local like the honeypot plugins, across the form plugins people use, and honest about mistakes: nothing is ever dropped silently. Every block is logged with its reason, and "Not spam" delivers the original message. No account, no key, no captcha, no cookie.

### Parity with the closest competitor's free version

Read from its wordpress.org page on 2026-12-16 (the description only; the plugin was not installed). **v0.1** rows must each be covered by an issue; **later** rows are not built before the first release; **decide** rows are Mike's (design-guidance 1 and 2: parity where people expect it, and a free version more generous than theirs).

Against **WP Armour Honeypot Anti Spam** (400,000+, 5.0★), free:

| Their free version | Ours | Where |
| --- | --- | --- |
| Comments, WordPress registration | v0.1 | F1 |
| Contact Form 7, WPForms, Fluent Forms | v0.1 | F1 |
| Formidable Forms, bbPress | **v0.1 (added 12-16)** | F1: both are free and installable in CI, so there is no reason to trail them |
| Gravity Forms (simple forms), Elementor Forms, Divi form | later | paid products we cannot install in CI; Decision 3 |
| Caldera Forms, Toolset Forms, Theme My Login | later | from support requests |
| WooCommerce registration | v0.1 (theirs is paid) | F1 |
| Honeypot added by JavaScript, no captcha | v0.1, plus timing and a signed token | F2 |
| Spam statistics | v0.1 | F7 |
| No cookies, no outside calls | v0.1 | Must never 2, Decision 5 |
| Records the blocked messages | v0.1 (theirs is paid) | F3, Decision 2 |
| Recover a blocked message | v0.1 (they have none) | F4 |
| "Protection is active" note under a form, for admins only | later | useful for support; not a pain in the research |

## 5. Must never
1. **Drop a submission silently.** Every blocked submission is stored with the reason, and "Not spam" delivers it as if it had passed.
2. **Call an outside service**, for any check, in free or Pro.
3. **Break behind a page cache.** Nothing in the cached HTML expires: the token is made when the visitor starts using the form, never when the page is built. A form on a page cached for a week still works.
4. **Show a visitor a challenge**: no captcha, no puzzle, no extra visible field, no cookie.
5. **Hurt accessibility.** The honeypot field is out of the tab order and hidden from assistive technology, and has a label ("Leave this field empty") for the rare tool that shows it.
6. **Add weight where there is no protected form**: no script, style or query on other pages.
7. **Keep messages forever.** The log has a retention period and a row cap, always on (Decision 2).

## 6. Scope
**Free (v0.1):**
- **F1 Forms covered.** WordPress comments and registration; Contact Form 7; WPForms Lite; Fluent Forms; Formidable Forms; bbPress topics and replies; WooCommerce registration (Decisions 3 and 8). Each is one integration class, loaded only when that plugin is active, and each can be switched off ("Protect these forms" on the Settings tab, option `perfspam_forms_off`, autoloaded). A switched-off form is not checked and nothing from it is logged; rows it held before still deliver on Not spam.
- **F2 Three checks, all local.** A honeypot field (named per site); time to submit (a submission faster than 3 seconds after the form was first used is a robot; Decision 1); and a signed token the page's script fetches when the visitor first focuses the form. A submission passes only with a valid token, an empty honeypot and enough time.
- **F3 The log.** Settings → Spam Protection, one screen: blocked submissions, newest first, each with the form, the time, the reason in plain words ("Filled the hidden field", "Sent in under 3 seconds", "No token: sent without the page's script"), and the message. Actions: Not spam (deliver it), Delete; search; filter by form and reason. Empty state: "Nothing blocked yet." Held and Released views, 20 a page; the capability is `manage_options` (filter `perfspam_capability`). Each integration names its form with the `perfspam_form_name` filter (the slug when nobody does). Delete empties the row (its fields and IP) and marks it deleted, so it leaves the list but still counts (provisional, issue #12). A missing table shows a Repair button.
- **F4 Not spam.** Delivers the original through the form's normal path: the comment is inserted (held for moderation as usual); the contact form's mail is sent and its own entry stored where the form plugin stores entries. Each integration registers its delivery with `Release::register( $form, $deliver )`; a row is marked released only when its delivery succeeds, otherwise it stays held and the screen shows why. A comment is inserted with `wp_new_comment()` as the anonymous visitor who sent it (kses and the site's own discussion settings decide whether it's held; the flood check is skipped); a trashed or deleted post is an error. Also `POST performant-spam/v1/log/<id>/release` (capability `perfspam_capability`, REST nonce): `200`, `404 perfspam_not_found`, `409 perfspam_not_held`, `422 perfspam_no_delivery` (the form's integration isn't active), `500` with the delivery's message (issue #10).
- **F5 Who is never checked.** Logged-in users who can edit posts (filterable); an allow-list of email addresses and IP addresses. The allow-lists are set on the Settings tab of Settings → Spam Protection (exact addresses, one per line; filter `perfspam_trusted_capability`, default `edit_posts`).
- **F6 Without JavaScript.** A submission with no token is held in the log, not delivered and not lost (Decision 4), with its own reason so the owner can see how often it happens. The Settings tab's switch `deliver_without_js` (off by default) delivers one when the honeypot is empty; a filled honeypot or a bad token is still blocked.
- **F7 Status and support.** Blocked in the last 7 and 30 days by reason and by form; rows against the cap; the Copy diagnostics block (CORE C8). No dashboard widget, no admin-bar item.
- **F8 WP-CLI.** `wp performant-spam list --form= --reason= --format=table|json|csv`, `wp performant-spam release <id>`.

**Pro (later, candidates):** keyword and country rules, longer retention and export, a network view on multisite, digests of what was blocked.

**Not in v0.1, and why:** Gravity Forms (a paid plugin we cannot install in CI without a licence; first Pro-era integration), WooCommerce checkout (blocking an order is a different risk from holding a message; needs its own decision), login forms (brute force is another product).

## 7. Design
- **Token.** `POST performant-spam/v1/token` (public, never cached: POST and `Cache-Control: no-store`) returns a value signed with the site's salt: form, issue time, signature. Nothing is written to the database to issue or check one. Valid for 12 hours. The script requests it on the first focus or input in a protected form and adds it, and the first-use time, as hidden fields.
- **Table.** `{prefix}perfspam_log`: id, ts, form, form_ref, reason, fields (JSON, size-capped), ip, ua_short, status (held, released, deleted). Indexes on (ts), (form, ts), (status, ts).
- **Components** (one class each): `Token`, `Honeypot`, `Timing`, `Verdict` (the three results to pass or block, with the reason), `Log`, `IpStorage` (the IP address as the log keeps it: full, shortened or none), `Release` (deliver a held submission), `AllowList`, `Integrations\Comments`, `Integrations\Registration`, `Integrations\ContactForm7`, `Integrations\WPForms`, `Integrations\FluentForms`, `Integrations\Formidable`, `Integrations\BbPress`, `Integrations\WooRegistration`, `Rest\TokenRoute`, `Assets`, `Admin\LogScreen`, `Admin\LogPreview` (the log row's sender and one-line preview for every form), `Admin\StatusTab` (the Status tab, F7), `Diagnostics` (the facts and the Copy diagnostics block, CORE C8), `SiteHealth` (the same facts in Site Health → Info, CORE C8), `Settings`, `Prune`, `Cli`, `Lifecycle`, `Privacy` (export and erase a person's blocked submissions by email address, and the suggested privacy-policy text, CORE C13); CORE C5, C8, C13.
- **Script.** One file, plain JavaScript, printed only where an integration rendered a protected form.

## 8. Performance budget
- Pages without a protected form, and admin screens other than ours: +0 queries, 0 bytes of our code (PR gate).
- A page with a protected form: +0 queries; one script of at most 2 KB gzipped; no request until the visitor uses the form, then one token request.
- The token request and a passing submission: no database write of ours. A blocked submission: one INSERT.
- The log screen at the cap: 5 queries or fewer and under 300 ms server time. Pruning daily, 500 rows per batch.

## 9. Compatibility and tests
- WordPress oldest-supported, most-common and newest; multisite; alongside Contact Form 7, WPForms Lite, Fluent Forms, Formidable Forms, bbPress, WooCommerce, LiteSpeed Cache, Elementor and Akismet (both active must not double-block or fatally error).
- PHPUnit: token signing, expiry and tampering; each check and each reason; allow-list; log, retention and cap; release for comments and for each form plugin; exporter and eraser.
- Playwright: a real visitor (focus, type, wait, send) passes on every covered form; a robot (no script, instant, honeypot filled) is blocked on every covered form and appears in the log with the right reason; Not spam delivers (the comment exists; the form's mail is sent, read from the dev stack's mail catcher); **the cache test**: the same stored HTML of a form page, submitted by a real visitor a simulated week later, passes; keyboard: the honeypot is never focused; axe finds nothing on the form; the org pain suite.
- Large fixture: the log at its cap.

## 10. Privacy, security, install
- **Outside connections: none.**
- The log holds what people typed, which is personal data: kept 30 days or 1,000 rows by default (Decision 2), exported and erased by email address through WordPress's privacy tools (CORE C13), and IP storage can be switched off or shortened.
- Capability `manage_options` for the screen and actions (filterable); nonces on every action; the token route is rate-limited per address: 60 requests per address in 10 minutes, then `429` with `Retry-After`. The count is kept in the object cache (group `perfspam`, the address hashed) only when `wp_using_ext_object_cache()` is true. Without a persistent object cache there is no limit, and no database write to count one (SPEC §8 forbids it on a token request). Decided in issue #13.
- Deactivate: forms work unprotected; data kept. Uninstall drops the table and options unless "Keep data" is ticked.
- Uninstall removes, from each site (every site of a network), the log table and every `perfspam_` option, transient and cron event, and on a network every `perfspam_` network option. "Keep data" is a checkbox on the Settings tab, unticked by default (provisional, DECISIONS row 111); on a network each site decides for itself.

## 11. Decisions for Mike (the lead's recommendations; approving the PR accepts them)
1. **Minimum time to submit: 3 seconds**, changeable by filter.
2. **The log is free and complete:** 30 days or 1,000 rows, with reasons and search. The research sketched "free shows the last 50" with the full log in Pro; that would break Must never 1 for a busy site, and our rule is that the free version does the whole job. Pro is rules, export, longer retention and multisite.
3. **Covered in v0.1:** comments, WordPress registration, Contact Form 7, WPForms Lite, Fluent Forms, WooCommerce registration. Gravity Forms waits (paid, not installable in CI); WooCommerce checkout waits for its own decision.
4. **A submission without JavaScript is held, not delivered**, and shown with its own reason. A switch, off by default, lets an owner deliver such submissions when the honeypot passes (the time to submit needs the page's script; a bad or expired token is still blocked).
5. **No cookies**, so no consent banner entry is needed.
6. **Menu:** Settings → Spam Protection.
7. **Name and slug:** "Performant Spam Protection", `performant-spam-protection` (the research's longer option, "… for Contact Forms", would leave out comments).
8. **Parity (new, 12-16): Formidable Forms and bbPress join v0.1** (F1), because the closest competitor covers both for free and both can be installed in CI. Everything else it covers for free and we do not is a paid product or a small plugin, and waits. No change to free against Pro.

## 12. v0.2 (added 2026-12-25 from the **later** list; Mike, 12-25: "whatever work needs to get done")
Everything above is v0.1 and is unchanged. v0.2 is built on the same components, rules and budgets, and does not wait for a v0.1 release. Sections 7, 8, 9 and 10 name their v0.1 contents; the v0.2 additions to each are listed here, so v0.1 text stays as approved. **v0.2** marks every row and feature below.

### 12.1 Parity rows (continuing §4's table)
| Their free version | Ours | Where |
| --- | --- | --- |
| Caldera Forms, Toolset Forms, Theme My Login | **v0.2** | F9 |
| "Protection is active" note under a form, for admins only | **v0.2** | F10 |
| Gravity Forms (simple forms), Elementor Forms, Divi form | later (stays) | paid products; not written into v0.2, see the PR's "Decisions for Mike" |

### 12.2 Scope (continuing §6)
- **F9 More forms (v0.2).** Caldera Forms, Toolset Forms and Theme My Login (its registration form), each one integration class loaded only when that plugin is active, with the same switch (`perfspam_forms_off`), form name (`perfspam_form_name`), log row and Not spam delivery (`Release::register()`) as F1 to F4. Covered by the same three checks (F2), the same allow-lists (F5) and the same no-JavaScript rule (F6).
- **F10 "Protection is active" note (v0.2).** Under a protected form, only a logged-in user who has the `perfspam_capability` capability sees one line: "Spam Protection is active on this form." (a link to Settings → Spam Protection). A visitor, or a logged-in user without the capability, sees nothing, and the page's HTML for them is identical to today's. Setting `Show the note to admins` on the Settings tab, on by default (option `perfspam_admin_note`, autoloaded); filter `perfspam_show_admin_note`.

### 12.3 Components (adds to §7's list; one class each)
`Integrations\CalderaForms`, `Integrations\ToolsetForms`, `Integrations\ThemeMyLogin` (F9); `AdminNote` (F10: decides whether the line is printed and prints it). `Assets` and `Settings` gain the switch; no other component changes.

### 12.4 States
| | Empty | Error | Permission |
| --- | --- | --- | --- |
| F9 | Plugin not active: its class is not loaded and the Protect these forms list does not show it. Active but no form on the page: no script. | A delivery that fails (form plugin changed, entry gone) leaves the row held and the log screen shows why, as F4. A missing form plugin on Not spam: `422 perfspam_no_delivery`. | Same as F3 and F4 (`perfspam_capability`). |
| F10 | Switch off, or no protected form on the page: nothing printed. | If the capability check cannot run (no user), nothing is printed; never an error shown to a visitor. | Printed only when `current_user_can( perfspam_capability )`; never in a feed, REST response or email. |

### 12.5 Given, when, then
- **F9.** *Given* Caldera Forms (or Toolset Forms, or Theme My Login) is active and its form is protected, *when* a visitor focuses, types, waits and sends, *then* the form's own success path runs and nothing is logged. *Given* a robot sends it instantly or with the honeypot filled, *when* it submits, *then* it is blocked, a row is stored with the plain reason, and nothing is delivered. *Given* a held row from such a form, *when* an admin clicks Not spam, *then* the form's normal path delivers it and the row is marked released. *Given* the form is switched off in `perfspam_forms_off`, *when* anything is sent, *then* it is not checked and not logged. *Given* the plugin is deactivated, *when* Not spam is clicked, *then* `422 perfspam_no_delivery` and the row stays held.
- **F10.** *Given* an admin views a page with a protected form, *when* the note switch is on, *then* the line shows under the form. *Given* a visitor views the same page, *then* the HTML has no note. *Given* the switch is off, *then* nobody sees it. *Given* the admin's response is stored by a page cache and served to a visitor, *then* the visitor must still see no note (see the cache test in §12.7).

### 12.6 Budget (adds to §8)
- F9: a page with one of these forms follows §8's protected-form line unchanged (+0 queries, one script of at most 2 KB gzipped; the three new integrations add no second script).
- F10: for visitors, +0 bytes and +0 queries. For a user with the capability, one line of HTML (under 300 bytes) and no extra query: the capability check uses the user already loaded.

### 12.7 Tests (adds to §9)
- PHPUnit: each new integration (check, each reason, allow-list, release success and failure, form switched off); `AdminNote` (capability yes and no, switch off, filter, no output without a protected form).
- Playwright: a real visitor passes and a robot is blocked on each new form plugin that CI can install (see Open questions); Not spam delivers; keyboard and axe on the form with the note; the note shows for an admin and not for a visitor; **the cache test for F10:** a page fetched as an admin, its HTML stored, then served to a visitor, carries no note, on the dev stack's LiteSpeed Cache and the page-cache plugin the org pain suite uses.

### 12.8 Privacy and Must never
No new outside call, dependency, cookie, visible field for visitors or stored personal data: v0.2 stores what v0.1 stores. F10 adds nothing to a visitor's page (Must never 3, 4 and 6 hold). Uninstall is unchanged except for the one new option (`perfspam_admin_note`), which the existing `perfspam_` sweep already removes.

### 12.9 Open questions
- Which of Caldera Forms, Toolset Forms and Theme My Login can be installed in CI without a licence? SPEC.md says only "from support requests". Any that cannot are covered by PHPUnit with a fake of the form's entry point, and their Playwright spec is left out until the developer has checked and said so on the issue.
- Does the admin's note ever reach a visitor through a page cache that does not skip logged-in users? §12.7's cache test decides; if it fails, F10 moves to a script-rendered note and comes back to Mike.
