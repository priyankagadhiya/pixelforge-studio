# Pixelforge Studio

Pixelforge Studio lets signed-in users generate images through the Pixelforge API. Each generation is billed exactly: the provider's cost plus a 25% markup. Every amount is an integer number of nanodollars, never a float.

Live: https://pixelforge-studio-production-qvixky.laravel.cloud

## Try it

1. Register on the live URL. You start with $0.10 of credit.
2. Open Generate and submit a prompt. Low quality is the cheapest option and is the default.
3. A failed generation is free: you are only charged when a generation succeeds.
4. Credits > Buy credits adds fake demo credit. Nothing is paid, and it is capped at $0.50 per rolling 24 hours.
5. The admin report (`/admin/report`) answers 404 to everyone except an admin. An account becomes an admin only through `php artisan admin:grant <email>`, run on the server.

## Stack

| Layer    | Version                                                                                                                |
| -------- | ---------------------------------------------------------------------------------------------------------------------- |
| PHP      | `^8.3` required; 8.4 locally, 8.6 on CI and Laravel Cloud                                                              |
| Laravel  | 13.45                                                                                                                  |
| Frontend | Inertia 3 (`inertia-laravel` 3.8, `@inertiajs/vue3` 3.11), Vue 3.5, TypeScript 5.9, Tailwind CSS 4.3, built with Vite+ |
| Auth     | Laravel Fortify (login, registration, 2FA, passkeys; email verification is off)                                        |
| Database | MySQL: 8.4 on CI and Cloud, 8.x locally. Tests also run on MySQL                                                       |
| Node     | 22+ required; 26 on CI and Laravel Cloud                                                                               |
| Quality  | Pest 5, Larastan 3 (level 7), Pint                                                                                     |

## Local setup

Requirements: PHP 8.3+, Composer, Node 22+, MySQL.

```bash
git clone https://github.com/priyankagadhiya/pixelforge-studio.git
cd pixelforge-studio
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
```

Create two MySQL databases, `pixelforge_studio` and `pixelforge_studio_testing`, then fill in `.env`. Keys that start blank in `.env.example`:

| Key                          | Purpose                                 |
| ---------------------------- | --------------------------------------- |
| `DB_USERNAME`, `DB_PASSWORD` | MySQL credentials                       |
| `PIXELFORGE_API_KEY`         | Pixelforge API key                      |
| `PIXELFORGE_WEBHOOK_SECRET`  | Signing secret of your webhook endpoint |

Keys with defaults you can change: `PIXELFORGE_BASE_URL`, `PIXELFORGE_IMAGE_HOSTS` (hosts result images may be downloaded from; empty means the host of the base URL), `PIXELFORGE_RECONCILE_STALE_MINUTES` (5), `BILLING_STARTING_BALANCE` (0.10), `BILLING_DAILY_PURCHASE_CAP` (0.50), `GENERATION_IMAGE_DISK` (`local`). A key that is present but empty reads as an empty string, not as its default, so remove it or give it a value. Secrets live only in `.env`, which is never committed.

Migrate, then start the processes:

```bash
php artisan migrate
composer dev
```

`composer dev` (`php artisan dev`) starts the web server, a queue listener, the log viewer and Vite. It does not start the scheduler, so also run:

```bash
php artisan schedule:work
```

- **Queue worker:** required. Submitting, webhook processing and image copies all run on the `database` queue.
- **Scheduler:** required for `pixelforge:reconcile`, which runs every minute.
- **Webhook tunnel:** Pixelforge must reach `POST /webhooks/pixelforge`. Expose your local server with a tunnel, register `https://<tunnel host>/webhooks/pixelforge` as a webhook endpoint in the Pixelforge dashboard and put that endpoint's signing secret in `PIXELFORGE_WEBHOOK_SECRET`. The tunnel host usually changes on every restart, so register the new URL each time. Until the secret is set the endpoint answers 500, so Pixelforge retries.

## How money works

- **Integer nanodollars.** 1 USD = 1,000,000,000 nanodollars. `App\Support\Money` parses and prints decimals by string handling only. Columns hold integers and no float touches an amount.
- **Provider cost is exact.** For a succeeded generation: the sum of tokens × rate (rates are nanodollars per 1M tokens, the generation's own rates) divided once by 1,000,000. Nothing is rounded.
- **Charge = cost + markup.** The markup is 25% of the cost, rounded up to the next whole nanodollar. It is the only rounded value, so the customer never pays less than cost + 25% and never more than 1 nanodollar above it. Example: cost 305,510,000 gives markup 76,377,500 and charge 381,887,500 ($0.3818875).
- **Failed means free.** A generation that fails is never charged. If Pixelforge later reports a generation we had already failed as succeeded (for example after submission timeouts), the status stays failed, the user is not charged, and the provider cost is stored as an unbilled loss.
- **Estimate vs actual.** At submit the app prices a worst case for the chosen size, quality and reference images (`App\Billing\EstimateCharge`, numbers in `config/billing.php`) and holds that amount. It refuses the submission when the estimate is more than the available credit (balance minus held). When the generation succeeds, the exact charge is written and the hold is released. The charge is nearly always below the estimate, but it is always the exact amount, so a rate rise can take a balance below zero.
- **Holds and ledger.** Every change to a user's balance is a `ledger_entries` row: `grant`, `purchase`, `hold`, `hold_release`, `charge`. `App\Billing\Ledger` is the only writer of those rows and of `users.balance_nanodollars` / `held_nanodollars`. It locks the user row and writes the entry and both figures in one transaction. Lock order is generation first, then user. Moving a generation to failed releases its hold. A reference (signup, purchase) is used once.

## Webhooks

`POST /webhooks/pixelforge` is outside the web middleware group: no session, cookies or CSRF.

- **Signature.** `Pixelforge-Signature` is `t=<unix time>,v1=<hex>`, an HMAC-SHA256 over `<t>.<raw body>` with `PIXELFORGE_WEBHOOK_SECRET`. It is checked before the body is decoded, with a 300-second tolerance either way. Several `v1` values are accepted so a secret rotation works. A bad signature answers 400, and a missing secret answers 500 so Pixelforge retries.
- **Dedupe by event id.** The event is stored once with a unique index on its id (`insertOrIgnore`), and a redelivery inserts nothing. The endpoint answers 204 and a queued job does the work, so it stays inside Pixelforge's 10-second window.
- **Out of order.** The job goes by `data.object.status`, not by event type or arrival order, and never moves a generation back. Every status change goes through `Generation::transitionTo`, which only allows forward moves. A late event is recorded as stale. A webhook that arrives before the create call returns is matched by the `generation_id` we send in metadata.
- **Never double-charge.** The job locks the event row and then the generation row. The charge happens only when `transitionTo` really moved the row to succeeded. The charge itself is a conditional update (still succeeded, `charged_at` null) and the ledger refuses a second charge entry for the same generation.

## Reconciliation and rate limits

`php artisan pixelforge:reconcile` runs every minute (`withoutOverlapping`, `onOneServer`) and catches up with what webhooks missed. It goes through the same applier as the webhook job, so the transition and charge rules exist once.

- Queued or processing generations with no update for 5 minutes are fetched, at most 20 API calls per run.
- Webhook events that matched no generation are fetched again for 6 hours.
- A generation still queued without a Pixelforge id 20 minutes after creation fails (free). One unfinished 24 hours after submission fails as a timeout (free). A 404 from Pixelforge fails a generation only after a 30-minute grace period.
- Succeeded generations without a stored image get a copy job.
- A rate limit or any `Retry-After` answer ends the run and pauses the poller until it has passed (60 seconds if none is given).

Limits in the app:

- Generations: 10 per minute per user. This keeps us under Pixelforge's 60 requests per minute for the whole account.
- Demo credit purchases: 5 per minute per user.
- Webhooks: 600 per minute per IP, only to stop floods.
- The submit job retries for 15 minutes with the `Retry-After`, exponential backoff and jitter. It sends the same idempotency key every time, so a retry can never create or bill a second generation.

## Balances and demo credits

A new account gets a starting grant of $0.10 (`BILLING_STARTING_BALANCE`) as a `grant` ledger entry. Credits > Buy credits offers packs of $0.05, $0.10 and $0.25. A purchase writes a ledger entry and takes no payment. It is capped at $0.50 per rolling 24 hours (`BILLING_DAILY_PURCHASE_CAP`), checked under the user lock, and repeating the same form does nothing. The cap exists because demo credit is spent on a real Pixelforge account.

## Admin

An admin is a user with `is_admin = true`, set only from the command line. `/admin/report` answers 404 to guests and non-admins.

```bash
php artisan admin:grant <email>
php artisan admin:revoke <email>
php artisan generations:reprice               # dry run
php artisan generations:reprice --force       # apply
php artisan generations:reprice --generation=12 --generation=13
```

- **Report.** UTC days, up to 92. Per day: generations by status, provider cost, markup, revenue and margin, demo credit and open holds. It also has a per-user section, lists of unbilled losses, pricing failures, stuck generations and unmatched events, and a comparison with Pixelforge's `GET /usage`.
- **`generations:reprice`.** Prices generations whose cost could not be worked out (succeeded ones get charged, failed ones get their unbilled loss recorded). It is a dry run unless `--force` is given, writes only while the row is still unpriced, and is safe to run twice.

## Deployment on Laravel Cloud

- A Laravel MySQL 8.4 database, a private Laravel Object Storage bucket (`GENERATION_IMAGE_DISK=s3`), and an app cluster with the **scheduler on** and **scale to zero off**.
- A background process `php artisan queue:work database --sleep=3`, with `QUEUE_CONNECTION=database` and `SESSION_DRIVER=database`.
- Build: `composer install --no-dev --optimize-autoloader`, `npm ci --audit false`, `npm run build`, `php artisan optimize`. Deploy: `php artisan migrate --force`.
- Set `PIXELFORGE_API_KEY` and `PIXELFORGE_WEBHOOK_SECRET` in the dashboard. Register `https://<cloud domain>/webhooks/pixelforge` as a second endpoint in Pixelforge and use that endpoint's own secret. Every custom key from `.env.example` is set explicitly on Cloud with a real value (`PIXELFORGE_BASE_URL`, `PIXELFORGE_IMAGE_HOSTS`, `PIXELFORGE_RECONCILE_STALE_MINUTES`, `BILLING_STARTING_BALANCE`, `BILLING_DAILY_PURCHASE_CAP`, `GENERATION_IMAGE_DISK=s3`), never left blank.
- `SESSION_SECURE_COOKIE=true` is set on Cloud only; it is not in `.env.example`.
- `trustProxies(at: '*')` is set, so HTTPS URLs and the real client IP (for the per-IP webhook limit) come through Cloud's load balancer.
- After the first deploy nobody is an admin: run `php artisan admin:grant <email>` once.

## Tests and checks

```bash
composer lint        # Pint, fixes in place
composer analyse     # Larastan
composer test        # Pest, on MySQL (pixelforge_studio_testing)
npm run build        # generates the route files that the type check needs
composer ci:check    # npm run check, npm run types:check, Pint --test, Larastan, Pest
```

`composer ci:check` needs the generated route files from `npm run build`; without them the type check fails with "Cannot find module '@/routes/...'".

CI (`.github/workflows/tests.yml`) starts a MySQL 8.4 service and runs `composer setup` and `composer ci:check`.

## Known trade-offs and what I would do next

- Demo credit is fake and capped. There is no real payment provider.
- The estimate rates in `config/billing.php` are hard-coded from the Pixelforge docs. A Pixelforge rate rise needs a config change, until then a charge can exceed its estimate and take a balance below zero.
- Unbilled losses (Pixelforge succeeds a generation we had already failed) are absorbed, not billed.
- Email verification is off because production has no mail provider.
- Queue and cache use the database and one worker process. That is simple and enough for a demo.
- Admin report days are UTC days.

Next: a real payment provider and mail provider (then email verification), a managed queue with failed-job alerting, alerts on pricing failures and unbilled losses, per-user spend limits beyond the demo cap, and estimate rates read from Pixelforge instead of config.
