# Managed websites: staging, deployment, rollback and scenario report

Owner of every step below: Banks Solutions (Promise). Staging first; nothing here touches production or live Paystack.

## 1. Settings (all server-side, none in git)

| Setting | Where | Notes |
|---|---|---|
| `PD_MANAGED_PAYSTACK_SECRET` | `wp-config.php` on Project Desk staging | Paystack **test** secret (`sk_test_...`). Live key only after sign-off. Its presence turns the feature on. |
| `PD_MANAGED_GATE_MASTER` | `wp-config.php` on Project Desk | Random, 32+ characters. Never copied to a client site. |
| `PD_MANAGED_GRACE_DAYS` | `wp-config.php`, optional | Default 5. Drives the terms text, the form wording, the notices and the cutoff. Change before launch if the policy changes. |
| `PD_MANAGED_STORE_ENABLED` | `wp-config.php`, optional | Leave off for the pilot. |
| `BANKS_MANAGED_SITE_KEY` | each client site `wp-config.php` | Derive on Project Desk: `pd_managed_gate_key( 'exact-host.com' )`. One key per hostname. |
| Paystack webhook URL | Paystack test dashboard | `https://<staging-host>/wp-json/project-desk/v1/managed-websites/paystack` |
| Scheduler | host cron, every minute | `* * * * * wp --path=/path cron event run --due-now`. `pd_managed_tick` must run with no site traffic. |

## 2. Staging flow

1. Deploy the Project Desk plugin from branch `codex/managed-website-subscriptions` to staging. Open any admin page once so the schema upgrade (DB version 10, adds `managed_log` and gateway-status columns) runs.
2. Set the constants above. Register the webhook. Bypass page cache for `/managed-websites/*`.
3. Provision one disposable LyteHosting WordPress site on an HTTPS domain. Put `wordpress/managed-site/banks-managed-site.php` in `wp-content/mu-plugins/`, set its key, and disable full-page caching (LiteSpeed Cache off for the pilot) on that site.
4. Run `php wordpress/tests/managed-site.php https://disposable-site KEY` from any machine. It pauses and restores the site over real HTTP and ends live.
5. Walk the customer journey once with a Paystack test card: plan, brief, pay, invite, sign, preview approval, **Verify and mark live** with the disposable URL, then (using the clock-forward fixture or a short-dated test site) overdue, pause, pay late, restore.
6. Keep the browser/curl output as evidence. Record anything that differs from the fixtures in section 5.

## 3. Deployment and rollback

- Deploy: copy the plugin directory over the previous one. Schema changes are additive (new table, two nullable/defaulted columns), so the previous plugin version keeps working against the new schema.
- Roll back the plugin: restore the previous plugin directory. Data stays; nothing is dropped.
- Stop billing without a deploy: remove `PD_MANAGED_PAYSTACK_SECRET`. Signup, webhook and the scheduler stop; no site is paused or restored while it is absent.
- Stop all pausing but keep billing: unlikely to be needed; instead pause is only applied by the tick, so remove the secret as above and restore any paused site by hand (next item).
- **Restore a client site without Project Desk** (controller down or wrong pause): on the client site run `wp option update banks_managed_state "0000000000000001:live"` (any value ending `:live` works; the next controller command with a newer version still wins), or delete `wp-content/mu-plugins/banks-managed-site.php` in cPanel File Manager. Admin, email, DNS and domain are never affected by a pause.
- **Emergency restore for Astro or a static client site:** use Resume in Project Desk, or run the [gate’s signed restore command](../astro/managed-site/README.md#emergency-restore-and-verification) with that site’s key. Confirm the public home page reports `X-Banks-Website: live`. Keep the durable state and its version in place.
- Tenant isolation: the controller only calls the host stored on that subscription, with that host's own key. It refuses the Banks Solutions site and the portal host.

## 4. Behaviour to confirm before launch (business decisions)

1. Grace period: five calendar days after the due time is the pilot default. The agreement, form text and scheduler all read the same number.
2. Late payment after cutoff starts a fresh paid month from the verified payment time and moves the anniversary. State this in the public terms, or change the rule.
3. Refund and cancellation policy for the first payment, chargebacks, domain handover, and how long a paused site is kept before export or deletion.
4. How staff record "brief complete" (today the checkout brief plus agreement signature starts the target clock).
5. Whether the store plan is offered in the pilot (kept off).
6. Public wording of the six-month commitment, the setup fee alternative, and business-day/holiday handling.
7. Paystack checkout expiry: the saved checkout link is reused for the same invoice. If Paystack expires it in test mode, a replacement attempt reference tied to the same invoice must be added. Confirm in the real test run.

## 5. Scenario report

Legend: **Fixture** = passes in automated tests with Paystack and the client site simulated. **Real HTTP** = passes against a real running WordPress over HTTP, not a LyteHosting host. **Blocked** = needs credentials or infrastructure that Promise has to provide.

| Acceptance case | Status |
|---|---|
| Unpaid, abandoned or failed first checkout creates nothing | Fixture. Real Paystack test mode: blocked (needs test secret). |
| Successful first payment, duplicate webhook and return create one client, project, agreement and invoice | Fixture. |
| Wrong amount, currency, reference, customer or signature gives no credit; staff see the reason in the audit trail and by email | Fixture. |
| Delivery flow (sign, approve, launch blocked until approved and site reachable) | Fixture. Portal screens not re-verified in a browser. |
| Verified launch starts month one; duplicate launch cannot reset it | Fixture. |
| Renewal paid early, on time or in grace extends once; replays cannot extend twice | Fixture. |
| Unpaid through cutoff pauses only the target site and checks for a public 503 | Fixture for billing. Client plugin: **real LyteHosting site behind Cloudflare** (managed.bankssolution.ng, 2026-12-28), pause gave 503 on home, interior, search and feed. Cron on LyteHosting: not yet tested. |
| Late payment restores once and emails the customer | Fixture. |
| Gateway outage keeps the site live; a payment still in progress holds the pause for up to two hours and alerts staff; a late success on the earlier link restores once | Fixture. Real Paystack pending states: blocked. |
| Delayed or conflicting commands cannot undo a newer state | Real HTTP (client plugin) and fixture. |
| Cached routes (home, interior, search, feed, REST, admin-ajax, wc-ajax) | Real LyteHosting site, Cloudflare reported DYNAMIC (not cached), no cache plugin. With a page-cache plugin on: not tested. |
| Tenant isolation | Fixture (second order never touched the first site's host). |
| Store pilot with a real gateway callback during a pause | Blocked, store stays off. `?wc-api=` callbacks are not intercepted by the gate; unverified against a real gateway. |

Real-host run on 2026-12-28 (managed.bankssolution.ng, 18 checks, site ended live): forged and skewed commands refused, pause, restore, stale commands rejected, admin sign-in reachable. The pause commands were sent from the VPS-side test, not yet by Project Desk billing.

Automated results on 2026-12-28: `tests/managed-websites.php` 39 passed, `tests/run.php` 174 passed, `tests/managed-site.php` 20 passed.

## 6. Needed from Promise

- Paystack **test** secret key and a test webhook pointed at staging.
- A `PD_MANAGED_GATE_MASTER` value generated on the staging server (not shared in chat).
- A disposable LyteHosting WordPress site on an HTTPS domain (reseller order and domain are Promise's to buy) and cPanel or SSH access for the mu-plugin and cron.
- Decisions in section 4.
