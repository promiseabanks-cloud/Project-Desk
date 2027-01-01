# Project Desk: what it is and what has been built

Last updated 28 December 2026. Read this first, then `HANDOVER.md` (the original Cloudflare app) and `wordpress/README.md` (the WordPress version that runs on bankssolution.ng).

## 1. What Project Desk is

Project Desk is the back office and client portal for Banks Solutions. One app, two faces:

- **Team console:** clients, projects, phase pipelines, file review, invoices and payments, agreements, leads, tasks, money and insights, settings, and now **Websites** (managed website subscriptions).
- **Client portal:** onboarding, project progress, asset uploads, payments, documents to sign, milestone reviews and a project message thread.

It exists in two forms:

| Form | Where | Status |
|---|---|---|
| Cloudflare app (Hono, D1, R2) | `src/` | The reference for screens and rules. Preview only. |
| **WordPress plugin + phone-first React app** | `wordpress/project-desk` (plugin), `wordpress/app` (screens, built into `wordpress/project-desk/app`) | **Live on bankssolution.ng.** The portal address is https://clients.bankssolution.ng/ . Sign in with a normal WordPress login. |

The plugin holds the data and the rules and exposes a REST API under `/wp-json/project-desk/v1`. Money is stored in kobo. Roles: owner (everything), project manager (no money, settings or staff), client (own portal only). WordPress administrators count as owners.

## 2. Managed website subscriptions (the new system)

A done-for-you monthly website service. Banks Solutions builds and runs the customer's site. The customer pays the first two months up front to reserve the build, and **those months start when the site is verified live**.

| Plan | Price | Notes |
|---|---|---|
| One-page website | ₦16,500 / month | One page, enquiry form, WhatsApp, 30 min edits. Five business days. |
| Website with up to 5 pages | ₦24,900 / month | Analytics, 60 min edits. Ten business days. |
| Online store, up to 30 products | ₦25,000 / month | All stores: build, setup, the customer's own dashboard for products, prices and orders, 90 min edits. Fifteen business days. |
| Online store, 31 to 50 products | ₦30,000 / month | |
| Online store, 51 to 100 products | ₦40,000 / month | |

Terms (Promise, 2027-01-01): the customer pays the first two months together, then month by month. No setup fee and no six-month commitment. Hosting, SSL, maintenance and an eligible `.com.ng` domain in the customer's name are included; `.com`, `.org` and other domains are paid for separately. Refunds are still to confirm; see section 7.

### How it works

1. **Choose and pay.** The customer opens `/managed-websites/` on bankssolution.ng, picks a plan, enters business details and a brief, accepts the terms, and pays the first two months on Paystack.
2. **Verify.** Fulfilment starts only after the server verifies the payment with Paystack: reference, exact amount, currency and customer email must all match. A browser redirect alone never creates anything. Webhook replays and page refreshes keep one order and one invoice.
3. **Project Desk takes over.** Verified payment creates the client (or reuses them), one project, the agreement, the paid first invoice and the delivery checklist. The customer is invited to the portal and the team is alerted.
4. **Deliver.** The customer signs, uploads assets and approves the preview in the portal.
5. **Go live.** An owner opens the project and clicks **Verify and mark live**, entering the site address and choosing the site type (WordPress, or Astro/other). Launch is blocked until the agreement is signed, the customer has approved, and the site's control endpoint and public pages respond correctly. The launch time sets the renewal date once; a repeat launch cannot reset it.
6. **Renew.** Three days before the paid-through date an invoice and a Paystack payment link are created and emailed. Monthly dates keep the original day (a 31 January launch renews on 28 February, then 31 March), calculated in Africa/Lagos and stored in UTC.
7. **Pause.** If a renewal is unpaid for the grace period (default **5 days**, `PD_MANAGED_GRACE_DAYS`) the scheduler re-checks Paystack and then sends a signed "paused" command to that customer's site only. Project Desk confirms the public site really answers HTTP 503 with `X-Banks-Website: paused` before it records the pause. A payment Paystack still shows as in progress holds the pause for up to two hours. A gateway outage never pauses a site.
8. **Restore.** When a late payment is verified the site is restored automatically, confirmed publicly, and the customer is emailed. A payment made at or after the cutoff starts a fresh paid month from the payment time and moves the renewal day (a policy to confirm).

Only the public website is paused. Hosting, email, the domain, customer data and WordPress admin access are untouched. The paused page uses neutral wording with no billing language.

### Staff controls

- **Websites** page in the team console (owners only): every managed site with plan, address, type, state (Building, Live, Paused, Paused by staff), renewal date, overdue flag, last event and any error. Filters: All, Live, Paused, Needs attention.
- **Pause website / Resume website** buttons on that page and on the project, with a required reason. A staff pause **holds until staff resume**, whatever billing says. Resume hands control back to billing; if the renewal is overdue the site will pause again at the next check, and the app says so.
- **Audit trail** (`managed_log`): payment confirmed, payment mismatch (with the reason, never secrets), site paused or restored, staff pause and resume with who and why. A payment that does not match is refused and emailed to staff.
- **Emergency restore** without Project Desk: on a WordPress client site run `wp option update banks_managed_state "0000000000000001:live"` or delete its must-use plugin file. Hosting, email and the domain are never affected by a pause.

### Where the pieces live

| Piece | Location |
|---|---|
| Billing, verification, scheduler, pause logic | `wordpress/project-desk/includes/managed-websites.php` |
| Public signup and payment-return pages | `wordpress/project-desk/includes/managed-signup.php` |
| REST routes | `wordpress/project-desk/includes/api.php` (`/managed-websites`, `/managed-websites/paystack`, `/projects/{id}/managed-website/launch` and `/state`) |
| Team console screens | `wordpress/app/src/staff.tsx` (WebsitesView, WebsiteStateSheet), built output committed in `wordpress/project-desk/app` |
| Client-site plugin (WordPress) | `wordpress/managed-site/banks-managed-site.php` (must-use plugin) |
| Tests | `wordpress/tests/managed-websites.php` (billing and controller, 50 checks), `wordpress/tests/managed-site.php` (client plugin over real HTTP, 20 checks), `wordpress/tests/run.php` (the existing suite, 174 checks) |
| Staging, rollback and scenario report | `wordpress/MANAGED-WEBSITES-RUNBOOK.md` |

### Settings (in `wp-config.php`, never in git)

| Constant | Purpose |
|---|---|
| `PD_MANAGED_PAYSTACK_SECRET` | Paystack secret. Its presence switches the feature on. **Test key (`sk_test_`) until the pilot is signed off.** |
| `PD_MANAGED_GATE_MASTER` | Random 32+ character master. Each client site gets its own key derived from its hostname. Never copied to a client site. |
| `PD_MANAGED_GRACE_DAYS` | Optional, default 5. |
| Client site: `BANKS_MANAGED_SITE_KEY` | Derived with `pd_managed_gate_key( 'exact-host.com' )`. |

The Paystack webhook is `https://bankssolution.ng/wp-json/project-desk/v1/managed-websites/paystack` (set it in the Paystack **test** dashboard).

## 3. What has been done so far

**Code (PR #27, branch `codex/managed-website-subscriptions`)**
- Reviewed the earlier draft and extended it: configurable grace period, hold on in-progress payments, audit trail and staff alerts on mismatches, WooCommerce Ajax blocked while paused, staff pause/resume, the Websites page, site type support, and the runbook.
- 50 billing and controller checks, 20 client-plugin checks over real HTTP and the 174-check existing suite pass.

**Real-world runs (28 December 2026)**
- **Client plugin on a real LyteHosting WordPress site behind Cloudflare** (`managed.bankssolution.ng`): 18 checks passed. Forged and stale commands refused, pause gave 503 on the home page, interior pages, search and feed, restore worked, admin sign-in stayed reachable.
- **Live bankssolution.ng upgraded** from Project Desk 0.3.0 to the new version after a verified backup of its tables and plugin files. The 3 clients, 3 projects, 2 payments and 5 leads are intact. Paystack **test** key and a fresh master key installed; `/managed-websites/` is live in test mode. The old version is kept for rollback.
- **Not yet done:** a full run from a real Paystack test checkout, through launch, to an automatic pause and restore driven by billing. The `/managed-websites/` page is not linked from the main site yet (the website button is PR #14 on the Banks Solutions site repo).

## 4. Client sites other than WordPress (Astro and others): work for Codex

Project Desk already sends the same signed command to any site type. The controller picks the endpoint by the site type chosen at launch: WordPress sites at `/?rest_route=/banks-managed/v1/state`, **Astro or other sites at `https://<site>/_banks/state`**. Install the [managed website gate](astro/managed-site/README.md) on the client site before selecting Astro or other at launch. It follows this contract.

**Command** (from Project Desk to the site)
- `POST /_banks/state`, `Content-Type: application/json`, body at most 180 bytes: `{"state":"live"|"paused","version":<integer microseconds since epoch>}`
- Header `X-Banks-Signature`: lowercase hex HMAC-SHA256 of the **raw body** with the site's key (`BANKS_MANAGED_SITE_KEY`, 64 hex characters), compared in constant time.
- Reject with 403 for a bad or missing signature; 400 when the state is not `live`/`paused`, the version is not an integer, or it differs from the site's clock by more than 120 seconds.
- Persist `<version zero-padded to 16 digits>:<state>` **atomically**, replacing the stored value only when the new version is strictly greater. Respond `200 {"state":"<state>"}` when applied or already applied, `409` when a newer state is stored. A delayed or replayed command must never undo a newer one. Survive restarts.
- Never log or echo the key. The site gets only its own derived key, never the master.

**Public behaviour**
- Every public response carries `X-Banks-Website: live` or `paused`.
- While paused, **every** public route (pages, assets that are pages, API routes, forms, RSS) answers `503` with `X-Banks-Website: paused`, `Retry-After: 3600`, `Cache-Control: no-store` and a neutral page ("Please check back later"), no billing words, `noindex`. The command route itself stays available. Project Desk probes the home page to confirm.
- Full-page caching or a CDN in front must not serve a stale live page after a pause, and must not cache the paused page after a restore. Document how to bypass or purge it.

**Hosting variants to support**
1. **Astro with a server adapter** (Node, Cloudflare, Vercel): Astro middleware plus an API route, state in a file or KV store.
2. **Static Astro or any static site:** a small edge Worker (for example Cloudflare Workers with KV) placed in front on the client's hostname, using the same contract. Note that KV is eventually consistent; prefer a Durable Object or similar where an atomic compare is needed.
3. Keep the same code usable for other JavaScript hosts.

**Deliverables**
- A reusable package or folder with the middleware/worker, README, and install steps per hosting type.
- Tests in the style of `wordpress/tests/managed-site.php` that run over real HTTP: forged signature, skewed version, pause, 503 on several routes, stale restore refused, restore, stale pause refused, repeat is harmless, state survives a restart, no billing words.
- A short note in `wordpress/MANAGED-WEBSITES-RUNBOOK.md` for the emergency restore on that platform.

The controller side of this is already in place and covered by tests (`pd_managed_gate_endpoint`, the `platform` field on each subscription).

## 5. Environments and access

| What | Where |
|---|---|
| Live Project Desk and `/managed-websites/` | https://bankssolution.ng (VPS, CloudPanel). Portal https://clients.bankssolution.ng/ . |
| Staging | https://staging.bankssolution.ng (LyteHosting, login required, no outbound mail except an allowlist). Has the same plugin version; billing is not configured there. |
| Disposable client test site | https://managed.bankssolution.ng (LyteHosting, WordPress, behind Cloudflare). Has the client plugin, keyed from live's master. |
| Repo | https://github.com/promiseabanks-cloud/Project-Desk |

Backups made before the live upgrade are on the VPS in `/home/bankssol/backups/` (outside the web root).

## 6. Rollback

- **Plugin:** swap the previous plugin folder back (kept in `/home/bankssol/backups/pd-deploy-*/project-desk-0.3.0-previous`). Schema changes are additive and the old version keeps working.
- **Switch the feature off:** delete `PD_MANAGED_PAYSTACK_SECRET` from `wp-config.php`. Signup, the webhook and the scheduler stop; no site is paused or restored while it is absent.
- **A wrongly paused customer site:** use Resume in Project Desk, or the emergency restore above.

## 7. Open decisions (Promise)

1. Grace period (5 days now) and what the published terms say.
2. Refunds and cancellation of the first payment, chargebacks, domain handover, and how long a paused site is kept before export or deletion.
3. Whether a late payment after cutoff re-anchors the renewal date (current rule) or collects the missed month.
4. How staff mark "brief complete" (today: brief at checkout plus the signed agreement).
5. How a store moves to the next product range (today: staff change the order by hand).
6. Business-day and holiday handling.
7. Paystack checkout link expiry: confirm in the real test run whether a replacement attempt reference is needed.

## 8. Next steps

1. Run one real Paystack test checkout end to end on live in test mode, then walk the customer to launch on `managed.bankssolution.ng`, then force an overdue renewal and watch the automatic pause and restore.
2. Add a server cron (every minute) for `pd_managed_tick` so renewals do not depend on site traffic.
3. Link the plans page from the Websites page on the main site (PR #14) once the redesign is merged.
4. Pilot the Astro gate against a disposable client site (section 4).
5. Move to the live Paystack key only after the pilot is signed off.
