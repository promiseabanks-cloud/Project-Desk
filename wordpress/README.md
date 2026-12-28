# Project Desk for WordPress

The WordPress version of Project Desk: a plugin that holds the data and business rules, with a
REST API, and the phone-first app that clients and the team use. It is built first for Banks
Solution (bankssolution.ng) and keeps every business-specific detail in settings so other
businesses can install it later.

The original Cloudflare app in `src/` stays as the reference for screens and rules.

## What stage 1 contains

| Area | What works |
| --- | --- |
| Onboarding | One call creates the client, their WordPress account and invite email, the first project with its phases, and the service agreement to sign. |
| Sign-in | Invite link to set a password, email and password, one-time email sign-in link, Google sign-in for invited emails. No self sign-up. |
| Roles | Owner (everything), Project manager (projects, uploads, messages, phases; no money, settings or staff), Client (own portal only). WordPress administrators get owner rights. |
| Phases | Three opening phases on every project, then the service's work phases from settings. Work cannot start until the agreement is signed and the deposit paid. Sign-off phases need the client's approval in the portal. Monthly services never auto-close. |
| Agreements | Text from a settings template with `{business}`, `{company}`, `{service}` and `{date}`. Signing records name, drawn signature, time, IP address, browser and a SHA-256 fingerprint of the text; signed documents cannot be edited. |
| Uploads | Resumable uploads in 8 MB pieces (default limit 2 GB per file), text notes, file versions, review with accept or changes requested. |
| Payments | Invoices in naira (stored in kobo), overdue detection, mark paid; a paid deposit plus a signed agreement starts the work. |
| Follow-ups | Project messages, milestone reviews, in-app notifications for every event, branded emails through `wp_mail` (FluentSMTP delivers them). WhatsApp is recorded as queued until a provider is connected through the `pd_send_whatsapp` filter. |

## The app (stage 2)

The plugin serves an installable app (PWA) at the portal address in settings. It can be its own
host pointed at the same WordPress folder (for example `clients.bankssolution.ng`) or a path on
the main site (for example `/client/`). WordPress' own paths (`/wp-json`, `/wp-admin`,
`/wp-content`) keep working on the portal host.

- Clients get Home (progress, what is waiting on them, latest news), Projects (plan with
  approvals, files, messages), Documents (read and sign), Payments and a "Send files" button.
- The team gets Overview (numbers, what needs attention, pipeline), Clients (onboard, preview a
  client's portal, resend invites), Projects (phases, files, invoices, messages), a Review inbox
  for uploads, and Settings for owners (brand, services and phases, agreement, team).
- Bottom tabs on phones, a side rail on desktop, bottom sheets that become side panels, light and
  dark themes, view transitions and reduced-motion support.
- The page carries the sign-in state and REST nonce inline, so it is never cached. The service
  worker only caches the built files and shows an offline page when there is no connection.
- Files are served with byte-range support, so videos play and seek on phones.
- The app uses the theme's self-hosted fonts from `assets/fonts.css` when the theme has it; other
  sites can add stylesheets with the `pd_font_styles` filter.

The source is in `wordpress/app` (React and Vite). `bun install && bun run build` there writes
the built files into `project-desk/app`, which is committed so the plugin zip works as is.

## Security choices

- Files live in a private folder (`uploads/project-desk-private`, deny rules written on
  install; set `PD_STORAGE_DIR` to a folder outside the web root on hosts that ignore
  `.htaccess`). They are only served through the API after an access check.
- The file type is detected from the bytes on the server. HTML, SVG and anything else a
  browser could run is always a download, with `nosniff` and a sandbox policy. Program files
  (`.php` and similar) are refused.
- The API uses the WordPress cookie plus the `X-WP-Nonce` header. Sign-in endpoints return
  the nonce; the app page will print it inline at start-up.
- Sign-in attempts are rate limited; email sign-in links are hashed, single use and expire in
  15 minutes; the magic-link endpoint never reveals whether an email exists.
- No demo data, and nobody becomes an admin by signing in first.

## API

All routes are under `/wp-json/project-desk/v1`.

- Public: `GET /session`, `POST /auth/login`, `/auth/magic-link`, `/auth/magic`,
  `/auth/google`, `/auth/accept-invite`, `/auth/logout`.
- Staff: `GET /console`, `POST /clients`, `PATCH /clients/:id`, `POST /clients/:id/invite`,
  `POST /projects`, `PATCH /projects/:id`, `POST /projects/:id/phases`, `PATCH /phases/:id`
  (owners may pass `override`), `PATCH /assets/:id`, `POST /documents`,
  `PATCH /documents/:id`.
- Money (owners): `POST /projects/:id/payments`, `PATCH /payments/:id`.
- Owners: `GET|PUT /settings`, `GET|POST /staff`.
- Client and staff: `GET /portal` (`?clientId=` for staff preview),
  `POST /projects/:id/uploads`, `PUT /uploads/:id?offset=`, `GET /uploads/:id`,
  `POST /uploads/:id/finish`, `POST /projects/:id/notes`, `GET /files/:id`,
  `POST /projects/:id/messages`, `POST /notifications/read`.
- Client: `POST /documents/:id/sign`, `POST /phases/:id/approve`,
  `POST /projects/:id/reviews`.

## Running the tests

The tests run against a real WordPress and MySQL install. Use a throwaway site: they delete
the plugin's data and its test users.

```sh
ln -s "$PWD/wordpress/project-desk" /path/to/wordpress/wp-content/plugins/project-desk
php wordpress/tests/run.php /path/to/wordpress
```

## Next stages

3. Brief-to-client conversion from Banks Core, InvoiceNaija invoices and Paystack, WhatsApp.
4. PDF copies of signed agreements and automatic reminders.
5. Pilot on staging, then launch.
6. Settings screen and packaging for other businesses.

## Managed website subscriptions

Project Desk serves `/managed-websites/` on the main WordPress site when
`PD_MANAGED_PAYSTACK_SECRET` is configured. Use the Banks Solutions website branch
with it to surface the plan page from Websites & e-commerce. Bypass any WordPress
or CDN page cache for the managed signup path and its query variants.

1. On staging, set `PD_MANAGED_PAYSTACK_SECRET` to the Paystack test secret. Register
   `/wp-json/project-desk/v1/managed-websites/paystack` on the same WordPress
   install as the webhook URL. The webhook acknowledges other Paystack products'
   references without handling them. If the account already uses a different
   webhook receiver, preserve that receiver and forward managed events with their
   original signed body and signature, or use a dedicated Paystack integration.
2. Set `PD_MANAGED_GATE_MASTER` to a random secret of at least 32 characters.
   For each approved client site, provision a separate WordPress install and
   put `wordpress/managed-site/banks-managed-site.php` in its
   `wp-content/mu-plugins/`. Derive its separate key with
   `pd_managed_gate_key( 'client-domain.com' )` from trusted server-side tooling
   on Project Desk and set that value as `BANKS_MANAGED_SITE_KEY` in the client
   install's configuration. Use the exact canonical hostname. Keep keys out
   of project briefs, receipts and source control.
3. Disable full-page caching on pilot client sites at the host, WordPress and CDN
   so every page request reaches the website gate. The gate controls public web
   requests. Domains, hosting accounts, administrator access and email continue
   independently. Check the public homepage and an interior URL when testing a
   pause and restore. A public signal of a pause is HTTP 503 and
   `X-Banks-Website: paused`.
4. Invoke WordPress cron every minute from the host scheduler. For example,
   `wp --path=/path/to/wordpress cron event run --due-now`. Monitor
   `pd_managed_tick` and verify notification delivery on staging. The cutoff may
   run later than the five-day deadline if the scheduler or gateway is offline.
5. After a verified first payment, the client signs their existing Project Desk
   agreement and uploads their assets. The team coordinates preview and approval
   in the project. An owner chooses **Verify and mark live** on the project after
   the client approves. The public site must answer over HTTPS. The first paid month starts at
   verification.
6. Staging acceptance is a test checkout, one Project Desk project and invoice,
   signed agreement, preview approval, launch, overdue renewal, public pause,
   and verified recovery. Use `php wordpress/tests/managed-websites.php /path/to/wordpress`
   for the repeatable WordPress/MySQL integration test with mocked external
   services. Test real Paystack test-mode webhooks and the actual LyteHosting
   cache and cron on staging before switching the key to live mode.

See `MANAGED-WEBSITES-RUNBOOK.md` for staging steps, rollback, open decisions and the scenario report. `php wordpress/tests/managed-site.php https://disposable-site KEY` tests the client plugin over real HTTP. `PD_MANAGED_GRACE_DAYS` (default 5) sets the grace period.

Renewals are emailed through Project Desk, paid through hosted Paystack checkout
and confirmed automatically. Saved-card auto-debits, automated hosting or
domain purchases, refunds, cancellations and InvoiceNaija synchronization for
managed invoices are outside this version. The optional store plan stays disabled
unless `PD_MANAGED_STORE_ENABLED` is enabled. Before enabling it in production,
verify in-flight payment callbacks during a pause with the store's actual gateway.
