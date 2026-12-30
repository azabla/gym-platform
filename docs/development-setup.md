# Development Setup

Everything runs in Docker. You need only **Docker** (Docker Desktop on macOS/Windows, Docker Engine on Linux), **Git** and **make**. You do not need PHP, Composer or PostgreSQL on your machine.

Windows: install WSL2 with Ubuntu, and clone the project **inside** the WSL filesystem (`~/code/...`), not under `/mnt/c`. File access across that boundary is very slow.

## Services

| Service | What it does | From your browser/host |
|---|---|---|
| `app` | PHP-FPM running Laravel | (through nginx) |
| `nginx` | Web server | http://localhost:8080 |
| `queue` | Runs queued jobs | – |
| `scheduler` | Runs scheduled tasks every minute | – |
| `postgres` | Databases `gym` (dev) and `gym_testing` (tests) | `localhost:5432` |
| `redis` | Cache, queues, sessions, locks | `localhost:6379` |
| `mailpit` | Catches all outgoing email | http://localhost:8025 |
| `seaweedfs` | S3-compatible file storage | http://localhost:8333 |

Inside Docker, containers reach each other by **service name** (`postgres`, `redis`, ...), never `localhost`. Inside a container, `localhost` means that container itself.

All ports are bound to `127.0.0.1`, so nobody else on your Wi-Fi can reach your database.

## First-time setup (from an empty folder)

The current repository already contains the Laravel scaffold. Use [Cloning an existing checkout](#cloning-an-existing-checkout) below; this section records how the initial scaffold was created.

These steps create the Laravel project. They are done once. A teammate cloning the finished repository follows "Cloning an existing checkout" below instead.

**1. Add the Docker files.** Put `compose.yaml`, `Makefile`, `.dockerignore`, `phpstan.neon` and the `docker/` folder in the project root. Then initialise Git:

```bash
git init
```

**2. Build the PHP image.**

```bash
make build
```

**3. Create the Laravel project inside the container.** Composer refuses to create a project in a non-empty folder, so we create it in `/tmp` and copy it in:

```bash
docker compose run --rm --no-deps app sh -c \
  "composer create-project laravel/laravel:^13.0 /tmp/app && cp -a /tmp/app/. /var/www/html/"
rm -f database/database.sqlite
```

`--no-deps` stops Compose from starting Postgres/Redis for this one-off command. `--rm` deletes the temporary container afterwards.

**4. Configure `.env`.** Replace the matching lines in `.env` with the block below. Make the same changes in `.env.example` (without real secrets), because that file is what teammates copy.

```dotenv
APP_URL=http://localhost:8080

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=gym
DB_USERNAME=gym
DB_PASSWORD=secret

SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis

REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379

MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025

FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=gym-local-key
AWS_SECRET_ACCESS_KEY=gym-local-secret
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=gym-local
AWS_ENDPOINT=http://seaweedfs:8333
AWS_URL=http://localhost:8333/gym-local
AWS_USE_PATH_STYLE_ENDPOINT=true
```

`AWS_ENDPOINT` is how PHP (inside Docker) reaches storage. `AWS_URL` is how your browser reaches it. They differ because of the service-name rule above.

**5. Start everything.**

```bash
make up
make ps        # postgres and redis should show "healthy"
make bucket    # creates the S3 bucket, once
```

**6. Install packages.**

```bash
# S3 driver for Laravel's Storage
make composer c='require league/flysystem-aws-s3-v3 "^3.0"'

# Pest instead of PHPUnit
make composer c="remove phpunit/phpunit"
make composer c="require pestphp/pest pestphp/pest-plugin-laravel --dev --with-all-dependencies"
docker compose exec app ./vendor/bin/pest --init

# Static analysis
make composer c="require larastan/larastan --dev"
```

Pint (code style) already ships with Laravel.

**7. Point tests at PostgreSQL.** In `phpunit.xml`, set (or replace the sqlite lines with):

```xml
<env name="DB_CONNECTION" value="pgsql"/>
<env name="DB_DATABASE" value="gym_testing"/>
```

We test against PostgreSQL, not SQLite, because production is PostgreSQL. Constraints, row-level security and JSONB behave differently in SQLite, so SQLite tests can pass while production fails.

**8. Create the domain folders and add the Money code** from Lesson 1:

```bash
mkdir -p app/Domains/{Shared,Identity,Organizations,Members,Memberships,Billing,Attendance,Notifications,Audit}
mkdir -p tests/Unit/Domains tests/Feature/Domains
```

Copy `app/Domains/Shared/Money/*`, `tests/Unit/Domains/Shared/Money/MoneyTest.php` and `tests/Unit/ArchitectureTest.php` into place. Empty folders are not tracked by Git; they appear in commits as soon as they hold a file.

**9. Migrate and verify.** Follow "Verifying the environment" below.

**10. First commit.**

```bash
make check
git add -A
git commit -m "Scaffold Laravel app with Docker development environment"
```

## Cloning an existing checkout

```bash
git clone <repo> gym-platform && cd gym-platform
cp .env.example .env
make build
docker compose run --rm --no-deps app composer install --no-interaction
docker compose run --rm --no-deps app php artisan key:generate --no-interaction
make up
make bucket
make artisan c=migrate
make test
```

## Verifying the environment

Each check proves one service works end to end.

```bash
curl -i http://localhost:8080/up          # nginx + PHP-FPM + Laravel: expect HTTP 200
make artisan c=migrate                    # PostgreSQL
make test                                 # Pest + gym_testing database
make analyse                              # Larastan
make lint                                 # Pint
```

Then open a shell with `make shell`, start `php artisan tinker` and run:

```php
Cache::put('ping', 'pong'); Cache::get('ping');           // Redis → "pong"
Storage::put('hello.txt', 'Selam'); Storage::get('hello.txt');   // SeaweedFS → "Selam"
Mail::raw('Selam from the gym platform', fn ($m) => $m->to('owner@example.com'));
dispatch(fn () => logger('The queue works'));
```

The email should appear at http://localhost:8025. For the queue, run `docker compose logs queue` and check `storage/logs/laravel.log` for "The queue works".

## Daily workflow

```bash
make up          # start of day
make test        # often
make workers     # after changing code that jobs or scheduled tasks run
make down        # end of day (data is kept in volumes)
```

The queue worker loads your code once and keeps it in memory. That is why it needs `make workers` after code changes, while web requests pick changes up immediately.

The Redis queue reserves jobs for 120 seconds, longer than the worker's 90-second timeout. This gives a timed-out worker time to stop before another worker retries the job.

Use the Docker/Make commands above for this setup. The scaffold's `composer run dev` and `composer run setup` commands assume PHP and Node tooling on the host and are not needed to run the default welcome page through Docker.

When CI's **Package security** check fails, a package has a known security problem. See which with `docker compose exec app composer audit --locked` or `npm audit`, and update it in a pull request of its own (ADR 0088).

## Trying the API

Every endpoint, with its fields and answers, is in the API docs at http://localhost:8080/docs/api, generated from the code (ADR 0021). Sign in to the staff panel first (below); the docs then open. To try a call there, get a token from **Sign in** (`POST /api/v1/auth/tokens`), choose **Authorize** and paste it. `/docs/api.json` is the OpenAPI document, for Postman or an app's client. `make artisan c=scramble:analyze` lists what Scramble couldn't work out from the code.

After pulling changes that add packages or migrations, install and rebuild the database with the demo data:

```bash
make composer c=install
make fresh
```

`make fresh` seeds Demo Gym (`demo-gym`) with two branches, three members, five plans (one valid only at Bole Branch), two memberships, two payments and three staff, all with the password `password`. Staff sign in with their phone; the API also takes the email:

- `0911 00 00 01` (`owner@demo-gym.test`), the Owner, who works at both branches;
- `0911 00 00 02` (`frontdesk@demo-gym.test`), a Receptionist limited to Main Branch;
- `0911 00 00 03` (`accounts@demo-gym.test`), an Accountant, who works at both branches.

```bash
# Sign in and keep the token
TOKEN=$(curl -s http://localhost:8080/api/v1/auth/tokens \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"0911 00 00 01","password":"password","device_name":"curl"}' \
  | sed -E 's/.*"token":"([^"]+)".*/\1/')

# Who am I, and which gyms do I work at?
curl -s http://localhost:8080/api/v1/me \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# The branches I work at in Demo Gym
curl -s http://localhost:8080/api/v1/organizations/demo-gym/branches \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Demo Gym's members (add ?search=abebe or ?search=0911 to filter)
curl -s http://localhost:8080/api/v1/organizations/demo-gym/members \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Register a member at Main Branch (id 1 after make fresh)
curl -s http://localhost:8080/api/v1/organizations/demo-gym/members \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"full_name":"Selam Tesfaye","phone":"0944 56 78 90","home_branch_id":1}'

# The plans on sale: 3 Months, Bole Monthly, Day Pass, Monthly and Yearly
curl -s http://localhost:8080/api/v1/organizations/demo-gym/plans \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Sell Monthly (plan 2 after make fresh) to Hana Girma (member 3); it starts today
curl -s http://localhost:8080/api/v1/organizations/demo-gym/members/3/memberships \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"plan_id":2}'

# Cancel that membership (membership 3 after make fresh; owners and managers only)
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/3/cancellation \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"reason":"Sold the wrong plan."}'

# Sell Hana Monthly again, 10% off for a student (owners and managers only); "500" takes 500 ETB off instead
curl -s http://localhost:8080/api/v1/organizations/demo-gym/members/3/memberships \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"plan_id":2,"discount":"10%","discount_reason":"Student"}'

# Or with the demo promo code NEWYEAR, which any staff member who sells may use (send it instead of a discount)
#   -d '{"plan_id":2,"promo_code":"NEWYEAR"}'
# Owners and managers manage codes at /api/v1/organizations/demo-gym/promo-codes (ADR 0030)

# Freeze Abebe's membership (membership 1 after make fresh) from today for a week;
# its end date moves a week later. Monthly memberships can be frozen for 7 days.
END=$(date -d '+6 days' +%F 2>/dev/null || date -v+6d +%F)
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/1/freezes \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d "{\"ends_on\":\"$END\",\"reason\":\"Travelling\"}"

# Abebe is back early: end that freeze (freeze 1 after make fresh)
curl -s -X POST http://localhost:8080/api/v1/organizations/demo-gym/memberships/1/freezes/1/end \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# A plan valid only at Bole Branch (branch 2 after make fresh), 30 days, no freezing
curl -s http://localhost:8080/api/v1/organizations/demo-gym/plans \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"name":"Bole 30 Days","price":"1,800","duration_count":30,"duration_unit":"day","branch_ids":[2]}'

# Hana pays 1,000 of her 2,250 in cash at Main Branch (membership 4, the one sold at 10% off).
# The owner works at both branches, so says which one; staff at one branch can leave it out.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/4/payments \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"amount":"1,000","method":"cash","branch_id":1}'

# She pays the other 1,250 by Telebirr, with the transaction number from her SMS
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/4/payments \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"amount":"1,250","method":"telebirr","reference":"DK56XYZ78A","branch_id":1}'

# Today's payments at Main Branch, with the totals for each method in meta.totals
curl -s "http://localhost:8080/api/v1/organizations/demo-gym/payments?from=$(date +%F)&to=$(date +%F)&branch_id=1" \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# The receipt for Hana's cash payment (payment 3 after make fresh)
curl -s http://localhost:8080/api/v1/organizations/demo-gym/payments/3 \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# The Telebirr payment was meant for another member: void it (payment 4; owners, managers and
# accountants only). It stays on record but no longer counts, so Hana owes 1,250 again.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/payments/4/void \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"reason":"Recorded for the wrong member."}'

# Abebe moves away: cancel his membership (membership 1), then give 1,000 ETB back in cash
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/1/cancellation \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"reason":"Moved to another city."}'
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/1/refunds \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"amount":"1,000","method":"cash","branch_id":1}'

# The gym at a glance today: money (owners, managers and accountants only), check-ins,
# members and the memberships ending this week. Add ?from=2026-10-01&to=2026-10-31 for a month.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/dashboard \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# The dashboard's "trends" give the period day by day: takings, check-ins, and busy hours.
# Reports download as CSV files, for the same period and branch rules (ADR 0024):
# payments and memberships for owners, managers and accountants, check-ins for everyone,
# members for owners and managers. Payments take ?method= and ?member_id=, check-ins ?result=,
# members ?search=.
curl -s 'http://localhost:8080/api/v1/organizations/demo-gym/reports/payments?from=2026-10-01&to=2026-10-31' \
  -H "Authorization: Bearer $TOKEN" -o payments.csv

# Main Branch's opening hours (seeded Monday to Saturday, 06:00 to 21:00); outside them
# a check-in is turned away with OUTSIDE_HOURS. PUT {"hours":[]} makes it always open.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/branches/1/opening-hours \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Tell members the gym is closed on Sunday, now; add "send_at":"2026-11-01T07:00:00+03:00" to schedule it
# and "branch_id":1 for one branch. The answer says how many members it reached.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/announcements \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"title":"Closed on Sunday","body":"The gym is closed this Sunday for maintenance."}'

# The gym's staff (owners and managers). Add a trainer at Main Branch: they get an SMS with a link
# to set their password, in the log in development. Leave out branch_ids for all branches.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/staff \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"
curl -s http://localhost:8080/api/v1/organizations/demo-gym/staff \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"name":"Selam Tadesse","phone":"0944 55 66 77","role":"trainer","branch_ids":[1]}'

# Archive them (staff 4 after make fresh): they lose the gym at once. POST .../staff/4/restore brings them back.
curl -s -X DELETE http://localhost:8080/api/v1/organizations/demo-gym/staff/4 \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Sign out (revokes the token)
curl -s -X DELETE http://localhost:8080/api/v1/auth/tokens/current \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"
```

The members list shows each member's membership at a glance and what they still owe: Abebe is active and paid up, Tigist's membership has expired and she still owes 1,000 ETB, and Hana has none until you sell her one.

Sign in as `frontdesk@demo-gym.test` instead and the branch list shrinks to Main Branch, but the members list still shows every member of the gym. The receptionist:

- can sell memberships, and freeze them within their plan's freeze days;
- can take payments, dated today, at Main Branch;
- can create, check and cancel payment links;
- can't cancel memberships, give discounts or go past the freeze days;
- can't refund, void, date a payment in the past or connect Chapa.

Sign in as `accounts@demo-gym.test` to work as the accountant: they see payments, take them, refund and void, but can't sell memberships or edit members.

### Paying online with Chapa (test mode)

Payment links need the gym's Chapa account. Use a test key, which takes no real money:

1. Create an account on Chapa's dashboard and copy its test secret key. It starts with `CHASECK_TEST-`; the public key (`CHAPUBK…`) is refused.
2. Sign in as the owner again (the first command above), connect the key, and create a link for the 1,000 ETB Tigist still owes:

```bash
# Connect Demo Gym's Chapa account (owners only). Responses show only the key's last 4 characters.
curl -s -X PUT http://localhost:8080/api/v1/organizations/demo-gym/chapa-account \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"secret_key":"CHASECK_TEST-paste-your-test-key-here"}'

# A link for what Tigist still owes (membership 2 after make fresh), at Main Branch.
# The response has the checkout_url to send her.
curl -s http://localhost:8080/api/v1/organizations/demo-gym/memberships/2/payment-links \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $TOKEN" \
  -d '{"branch_id":1}'
```

3. Open the `checkout_url` in a browser and pay with one of the test payment methods in Chapa's docs.
4. Chapa can't reach `localhost`, so its callback never arrives on your machine. Ask Chapa yourself, or wait for the `scheduler` container, which checks open links every 10 minutes:

```bash
# Ask Chapa about link 1 now. Once it's paid, it shows "status":"paid" and its receipt number.
curl -s -X POST http://localhost:8080/api/v1/organizations/demo-gym/payment-links/1/check \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# The payment: method chapa, Chapa's reference as its transaction number, and no staff member
curl -s "http://localhost:8080/api/v1/organizations/demo-gym/payments?method=chapa" \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"
```

Tigist now owes nothing. `GET payment-links` lists the gym's links, and `?status=refund_needed` shows the ones paid when nothing was due, which the gym refunds from its Chapa dashboard. `POST payment-links/{id}/cancel` cancels an open link, and `make artisan c=billing:check-payment-links` runs the scheduled check by hand.

### The members app

Members sign in with a code sent to their phone. In development `SMS_DRIVER=log`, so the queue worker writes the SMS to the log instead of sending it. Run `make workers` first, so the worker has the latest code.

```bash
# Ask for a code for Tigist (0922 34 56 78). Every number gets the same answer.
curl -s http://localhost:8080/api/v1/auth/sms-codes \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"0922 34 56 78"}'

# Read the code from the log
grep 'SMS to +251922345678' storage/logs/laravel.log | tail -1

# Sign in with that code (in place of 123456) and keep the token
MEMBER_TOKEN=$(curl -s http://localhost:8080/api/v1/auth/sms-tokens \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"phone":"0922 34 56 78","code":"123456","device_name":"curl"}' \
  | sed -E 's/.*"token":"([^"]+)".*/\1/')

# Tigist's gyms: Demo Gym, with what she still owes there
curl -s http://localhost:8080/api/v1/me/gyms \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Her home screen in one call: membership, what she owes, recent visits, unread messages
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/dashboard \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Her memberships and her receipts at Demo Gym
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/memberships \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/payments \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Freeze membership 2 from today for three days, within its freeze days left (ADR 0026);
# the answer has its new end date. End the freeze early with
# POST .../memberships/2/freezes/{freeze id}/end. Tigist gets no message for her own freeze.
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/memberships/2/freezes \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $MEMBER_TOKEN" \
  -d "{\"ends_on\":\"$(date -d '+2 days' +%F)\",\"reason\":\"Travelling\"}"

# Pay what she owes on membership 2. This needs the gym's Chapa test key (above),
# and gives the open link if there is one. The response has the checkout_url.
curl -s -X POST http://localhost:8080/api/v1/me/gyms/demo-gym/memberships/2/payment-link \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"
```

After paying on Chapa's page, `POST me/gyms/demo-gym/payment-links/{id}/check` records the payment, as the app does when the member comes back from Chapa.

### Checking in with a QR code

The members app makes Tigist's QR code from a secret the server gives it once. Here PHP plays the phone. The contract for the app is `docs/api/members-app.md`.

```bash
# Tigist issues her phone's QR credential for Demo Gym. Keep the credential_id and secret.
curl -s -X POST http://localhost:8080/api/v1/me/gyms/demo-gym/access-credential \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Make the code her phone shows right now: in another terminal, run `make shell`, then
#   php artisan tinker --execute 'echo App\Domains\Attendance\Credentials\Gq1::payload(base64_decode("SECRET"), "CREDENTIAL_ID", App\Domains\Attendance\Credentials\Gq1::stepAt(time()));'
# and paste what it prints here. A code works for about a minute, so scan it soon.
PAYLOAD='GQ1:…'

# The receptionist signs in and scans it at Main Branch, their only branch, so no branch_id
DESK_TOKEN=$(curl -s http://localhost:8080/api/v1/auth/tokens \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"email":"frontdesk@demo-gym.test","password":"password","device_name":"door"}' \
  | sed -E 's/.*"token":"([^"]+)".*/\1/')
curl -s http://localhost:8080/api/v1/organizations/demo-gym/check-ins/scan \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $DESK_TOKEN" \
  -d "{\"payload\":\"$PAYLOAD\"}"

# Scan the same code again: now "reason_code":"CODE_ALREADY_USED"
curl -s http://localhost:8080/api/v1/organizations/demo-gym/check-ins/scan \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $DESK_TOKEN" \
  -d "{\"payload\":\"$PAYLOAD\"}"

# Today's check-ins at the gym, and Tigist's visits in the app
curl -s "http://localhost:8080/api/v1/organizations/demo-gym/check-ins?on=$(date +%F)" \
  -H 'Accept: application/json' -H "Authorization: Bearer $DESK_TOKEN"
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/check-ins \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"
```

Tigist's membership in the demo data has expired, so the first scan answers `"decision":"deny"` with `MEMBERSHIP_EXPIRED`, and her membership and what she owes. Sell her a new one (above), and a fresh code lets her in; another within 5 minutes is denied with `ALREADY_CHECKED_IN`. `POST organizations/demo-gym/members/{id}/check-ins` checks a member in at the desk instead.

### Buying a membership in the app

This needs the gym's Chapa test key (see "Paying online with Chapa").

```bash
# The plans Tigist can buy, with the dates each would run
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/plans \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Start buying Monthly (plan 2 after make fresh). The answer has the checkout_url to open.
curl -s -X POST http://localhost:8080/api/v1/me/gyms/demo-gym/plans/2/purchase \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# After paying on Chapa's test page, check it (link id from the answer above)
curl -s -X POST http://localhost:8080/api/v1/me/gyms/demo-gym/payment-links/LINK_ID/check \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"
```

Once it's paid, the answer has the new `membership_id`, and her memberships list shows it, starting today because her last one has expired, with `sold_in_app: true`.

To use the demo promo code NEWYEAR (20% off any plan, once per member; ADR 0030):

```bash
# Each plan's price with the code, in price_with_code
curl -s 'http://localhost:8080/api/v1/me/gyms/demo-gym/plans?promo_code=newyear' \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"

# Buy Monthly with it: the link asks 2,000 ETB, with list_amount 2,500 ETB
curl -s -X POST http://localhost:8080/api/v1/me/gyms/demo-gym/plans/2/purchase \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $MEMBER_TOKEN" \
  -d '{"promo_code":"NEWYEAR"}'
```

Once paid, the membership shows the list price, the price paid and the reason "Promo code NEWYEAR", and asking with NEWYEAR again says she has used it.

### Notifications

In development `PUSH_DRIVER=log` and `SMS_DRIVER=log`, so pushes and SMS land in `storage/logs/laravel.log`. Messages go through the queue, so run `make workers` first.

```bash
# Tigist's phone registers its push token (any text works with the log driver)
curl -s -X PUT http://localhost:8080/api/v1/me/push-token \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $MEMBER_TOKEN" \
  -d '{"token":"tigists-test-token","locale":"en"}'

# Take a payment from her at the desk (see "Trying the API"), then read her inbox
curl -s http://localhost:8080/api/v1/me/gyms/demo-gym/notifications \
  -H 'Accept: application/json' -H "Authorization: Bearer $MEMBER_TOKEN"
grep 'Push to device' storage/logs/laravel.log | tail -1

# Turn off pushes about visits
curl -s -X PATCH http://localhost:8080/api/v1/me/gyms/demo-gym/notification-preferences \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Authorization: Bearer $MEMBER_TOKEN" \
  -d '{"visits":false}'

# Expiry reminders run every hour from the scheduler; run them by hand
make artisan c=notifications:send-membership-reminders
```

A membership ending in 5, 3 or 1 days gets a reminder from 09:00 the gym's time, and an SMS at 3 days. Running the command again sends nothing more. To try it, set a membership's end date 3 days ahead in the database first.

Scheduled announcements go out from the scheduler every minute; `make artisan c=announcements:send-due` sends the due ones by hand.

Each part has an ADR:

- ADR 0004: how sign-in and gym selection work;
- ADR 0005: members and phone numbers;
- ADR 0006: plans and memberships;
- ADR 0007: freezing, branch-only plans and discounts;
- ADR 0008: billing and payments;
- ADR 0009: online payments with Chapa;
- ADR 0010: the members app, with SMS sign-in;
- ADR 0011: check-ins and rotating QR codes;
- ADR 0012: reminders and notifications;
- ADR 0013: buying a membership in the app;
- ADR 0014: dashboards;
- ADR 0015: announcements;
- ADR 0016: visit packs and opening hours;
- ADR 0017: the staff panel;
- ADR 0018: working the front desk in the staff panel.

## Trying the staff panel

`make composer c=install` also publishes the panel's assets. After `make fresh`, open http://localhost:8080/staff and sign in with one of the demo phones above (password `password`). You land on Demo Gym's dashboard: today's figures, with the last week as sparklines, and the members to call. Change the period or the branch at the top.

The menu is grouped into **Front desk** (members, memberships, check-ins, announcements), **Money** (payments, payment links, online payments), **Gym setup** (plans, promo codes, discount groups, branches, staff) and **Reports**, a page with every CSV report. Each list has its filters above it (open them with the funnel), columns you can show or hide, and badges for statuses. The panel follows the device's light or dark setting; switch it in the user menu. See ADR 0033.

Messages come in English or Amharic (ADR 0034). As the owner, open **Gym setup > Gym settings** and change the message language to Amharic, then send the reminders and read the texts in the log:

```bash
make artisan c=notifications:send-membership-reminders
grep 'SMS to' storage/logs/laravel.log | tail -3
```

A member's own language (on their form) wins over the gym's. **My notifications** in the user menu changes the language of your own Inbox, and turns push and SMS on or off for each kind of staff message at this gym (ADR 0035). Turn SMS on for Members to call, then run `make artisan c=notifications:send-staff-morning-list` (from 08:00 gym time) and read the text in the log; staff get no texts from 21:00 to 07:00. Ask for a sign-in code with `-H 'Accept-Language: am'` to get it in Amharic.

The panel in Amharic (ADR 0041): on **My notifications**, choose Amharic and save. The whole panel, including its menus, forms and refusals, is now in Amharic for you, with dates on the Ethiopian calendar and the Gregorian beside them (ኅዳር 18, 2019 (27/11/2026)); date pickers show the Ethiopian date of the day you choose. The API stays English. New Amharic follows `docs/amharic-glossary.md`; a panel text without its Amharic fails `tests/Feature/Lang/AmharicPanelTextTest.php`, and any English left on a page fails `tests/Feature/Lang/AmharicPagesTest.php`.

Member photos (ADR 0036): open a member, choose **Add photo** and pick any picture; it is kept as a small square. It shows on the member's page, in the members and check-ins lists, and when you check the member in. In development photos go to `storage/app/private/member-photos` (`PHOTOS_DISK=local`), and their links work for 10 minutes.

Closures and late hours (ADR 0037): give a branch late hours such as Friday 18:00–02:00 (closing earlier than opening means after midnight). Then open **Gym setup > Closures**, choose **Add closure**, and close Main Branch tomorrow for "Timket". A desk check-in there that day is turned away, its members get an inbox message (and a push once the queue worker runs), and `GET /api/v1/me/gyms/demo-gym/branches` lists the closure.

Offline scanning (ADR 0038): run `php artisan door-list:generate-key` and put the `DOOR_LIST_SIGNING_KEY=…` line in `.env`. Then, signed in as staff, `GET /api/v1/organizations/demo-gym/door-list` gives the signed list, and `POST /api/v1/organizations/demo-gym/check-ins/offline` takes scans made offline (the format is in `docs/api/members-app.md`). In the panel, check-ins made offline say "Offline", and those the server would have decided otherwise show **Needs review**, with a filter and a link on the dashboard.

Closure reminders and yearly holidays (ADR 0039): add a closure for tomorrow, then run `php artisan notifications:send-closure-reminders` after 09:00 gym time; members who weren't told in the last 2 days get the reminder. **Remove** a closure members were told about and they get "open as usual". Mark a closure **Every year** in **Add closure** and, once it ends, `php artisan branch-closures:repeat-yearly` adds next year's on the same Ethiopian date (both commands run hourly with the scheduler).

Money safety (ADR 0046): `make demo` fills Demo Gym's money log and closes the receptionist's cash at Main 50 ETB short. As the owner (`0911000001`), open **Activity** under Money: every payment, sale and price change with who made it; filter **Flagged** for voids, refunds and backdated or discounted sales, and open any line. **Cash counts** has the short count to **Mark checked**. Sign in as the receptionist (`0911000002`), take a cash payment, then **Close my cash**: it shows what they should have and the difference as you type, and asks for a note when it is off. **My devices** in the user menu lists the phones signed in as you; sign in with `POST /api/v1/auth/tokens` twice, sign one out there, and that token gets `401`. `php artisan sign-ins:end-unused` ends sign-ins unused for 30 days (staff app) or 90 (members app); it runs nightly.

Expenses and profit (ADR 0047): `make demo` records two months of Demo Gym's expenses, with rent for the whole gym and salaries at each branch repeating monthly (before 06:00 gym time the repeating ones wait for `php artisan expenses:record-repeating`, which runs hourly). As the owner (`0911000001`), open **Expenses** under Money: the totals line, filters for category, branch (or **Whole gym**) and voided, and one expense voided as recorded twice. **Record expense** with a receipt photo or PDF, then open it and **Open the receipt**. **Repeating expenses** shows the next day each records itself; start, change or stop one. The dashboard shows **Spent** and **Profit** beside **Taken**, and Insights has **Profit by month** with spending by category; **Reports** downloads the expenses CSV. Sign in as the Bole manager (`0911000004`): only Bole's expenses, and profit without the whole gym's. The receptionist (`0911000002`) sees none. **Gym setup > Expense categories** renames, adds or archives categories. In the staff API: `GET /api/v1/organizations/demo-gym/expenses`, `expense-categories`, `repeating-expenses` and `insights/profit`.

Admin safety and fair pauses (ADR 0048): `make demo` adds Platform Support, a platform admin (`0911000091`, `password`), with a support visit to Demo Gym two days ago, Adama Fitness paused for ten days and resumed (its member's membership is ten days longer) and Merkato Fitness closed five days ago. Sign in at `/admin` as Platform Support: you are asked to set up an authenticator app (scan the QR code with Google Authenticator or Authy, keep the recovery codes), and from then on every sign-in asks for its code; `php artisan platform:admins reset-2fa --phone=0911000091` forgets it. On Demo Gym's page, **Open support access** with a reason: you land in its staff panel as an owner would see it, with a blue banner until when; try saving anything and it is refused; **End support access** brings you back. The owner (`0911000001`) has the SMS in the log and the visit under **Gym setup > Support visits**. **Pause gym** a gym with members, move time on or wait a day, then **Resume gym**: the form says how many memberships will be extended, and each member is told. **Close gym** asks for the gym's address to confirm; its owner (`0911000040` for Merkato Fitness) signs in to a page with the four CSV downloads, and the APIs answer `403 GYM_CLOSED`. **Reopen gym** undoes it. `php artisan gyms:erase-closed` (daily at 02:30) reminds owners a week before the erase date and erases on the day; to try it, set Merkato's `erase_on` to today with tinker and run it.

Member data and cleanup (ADR 0049): `make demo` logs a copy of Dawit Tesfaye's data and asks for one member whose membership expired to be erased. As the owner (`0911000001`), open a member and choose **Download member's data**: a ZIP with their details, memberships, payments, visits, messages and photo; the download shows in the member's History. In the members list, turn on **Being erased** to find the member waiting, with the day; open them to see why, and **Undo erasure** brings them back. **Erase member** asks for the member's full name and is refused while they owe money; the member's SMS is in the log. `php artisan members:erase-due` (daily at 02:45) erases members on their day; to try it, set a member's `erase_on` to today with tinker and run it. A member signed in to the app gets the same ZIP from `GET /api/v1/me/gyms/demo-gym/my-data` (3 an hour). Inbox messages older than 90 days go with the nightly `php artisan model:prune`.

Desk, door and reports (ADR 0050): `make demo` marks the Day Pass as sold to walk-ins, lets two walk-ins in at Main today and turns Lidya Negash away twice. As the receptionist (`0911000002`), the dashboard starts with **Find a member**: type part of a name or phone and press Enter, or scan a member's QR code with a USB scanner. **Walk-in** sells a Day Pass with just a name and phone and lets them in. On a member's page, **Renew** sells their last plan again from the day after it ends, with the payment; **Take payment** has **Text the receipt**, and a payment's page has **Send receipt by SMS** (the SMS is in the log). **Front desk > Door screen** shows check-ins as they happen; open it on a tablet. As the Bole manager (`0911000004`), turned-away members at Bole reach your inbox and phone (choose under **My notifications**). The dashboard shows **In now, about**. As the owner (`0911000001`), **Reports** has **Takings by staff**, **Members who owe** and **Members to win back**, the members list has **Owes money** and **To win back** filters, and **Reports > Daily closing** shows a branch's day to print or download.

The Ethiopian calendar and holidays (ADR 0051): on **My notifications**, choose Amharic. Every date field now opens an Ethiopian month calendar, with the gym's today marked and the Gregorian date under it; English keeps the Gregorian picker. `make demo` closes Demo Gym's branches for the next Timket. On **Gym setup > Closures**, the page names the coming holidays, and **Add holidays** lists the next 12 months' holidays to tick, with branches and closed all day or other hours. As a platform admin, **Holidays** lists the Eid and Mawlid dates to correct once announced. In the staff API: `GET /api/v1/organizations/demo-gym/holidays`.

Group classes (ADR 0055): `make demo` puts Boxing (every plan; Monday, Wednesday and Friday 18:00) and Yoga (the dearest plan only; Tuesday and Thursday 07:00) on Main's timetable, books members into the next Boxing classes, and records yesterday's Boxing with who came.
- **As the owner** (`0911000001`): **Classes > Class types** sets which plans include each class (also from a plan's form); **Timetable** adds weekly slots and takes them off; **Classes** lists the classes to come, with **Add a one-off class**. A class's page has **Change**, **Cancel class**, its members and waiting list, **Book a member**, and, once it starts, **Came**, **No-show** and **Mark the rest no-show**.
- **Bookings** lists every place with who came; a member's page links to it as **Classes**, and the members list filters **Missed classes**.
- **Trainers** see **My classes**.

Class passes (ADR 0057): `make demo` adds "10 classes" (every class, 1,500 ETB) and a Yoga drop-in, and sells 10 classes to a member whose plan doesn't include Yoga, half paid, booked into the next Yoga class with it. As the owner (`0911000001`), **Classes > Class passes** sets them up; a member's page has **Sell class pass**; **Members' passes** lists passes with classes left and money, and a pass's page takes payment, makes a Chapa link and cancels. **Bookings** shows what each place was booked with. The dashboard shows **Class passes sold** and **Taken for class passes**. In the members app: `GET /api/v1/me/gyms/demo-gym/class-pass-types` and `class-passes`.

Classes on visit packs (ADR 0063): `make demo` books a member on "10 Visits" into the next class their plan includes. As the owner (`0911000001`), their membership shows the visits used and held for booked classes. Book them into more classes than visits left and the last is refused (or uses a class pass); check them in on another day once the free visits are held and the door says `VISITS_USED_UP`, while the class's day lets them in. Marking a class that leaves one visit sends "one visit left".

One offer to many members (ADR 0062): `make demo` gives every member to win back their own code as the "Win back" offer (25% off). As the owner (`0911000001`), filter **Members** by **To win back**, select all and choose **Give a promo code**: the modal counts who gets one and who hears by SMS. **Promo codes** filters by **Offer**, and **Insights > Discounts by month** counts the offer as one row.

Offers scheduled for later (ADR 0064): `make demo` schedules a "New Year" offer (20% off) for next week's Monday at 09:00 for a few active members. As the owner (`0911000001`), **Gym setup > Scheduled offers** lists it; open it to see the members chosen, **Edit** its discount or time, or **Cancel** it. To schedule one, filter **Members**, select some, choose **Give a promo code** and turn off **Give now**. To give it now, change its time to a minute ahead and wait, or run `php artisan offers:give-due` (every minute) with the queue worker running: the members get codes starting that day, and your inbox has "Offer given". In the staff API: `GET /api/v1/organizations/demo-gym/scheduled-offers`.

Saved audiences (ADR 0065): `make demo` saves "To win back at Main" and schedules a "Come back" offer for it next Monday at 10:00. As the owner (`0911000001`), **Gym setup > Audiences** shows how many members it holds now; **Open in Members** opens the list with its filters. To save one, set filters on **Members** and choose **Save as audience**. **Scheduled offers > Schedule for an audience** schedules an offer worked out when it goes; the announcement form has **To a saved audience**. An audience over 500 members is refused, and an offer whose audience grew past 500 by then is marked **Not given: too many**, with a message to whoever scheduled it. In the staff API: `GET /api/v1/organizations/demo-gym/audiences`.

Repeating offers and announcements (ADR 0066): `make demo` makes "Come back" repeat monthly on the 1st at 09:00 to To win back at Main. As the owner (`0911000001`), **Gym setup > Repeating offers** shows its pattern and next run; **Front desk > Repeating announcements** works the same way for announcements. `php artisan repeats:make-due` (every 15 minutes) makes each run a day ahead: it appears under Scheduled offers or Announcements, where it can be changed or cancelled alone. Members still holding an unused code from an earlier run are skipped. Stopping a repeat cancels its run already made. In the staff API: `GET /api/v1/organizations/demo-gym/repeating-offers` and `repeating-announcements`.

Cash paid out and the opening float (ADR 0067): `make demo` gives Main a 500 ETB float and pays 200 ETB of cleaning supplies from the owner's drawer there. As the owner (`0911000001`), **Gym setup > Branches** has **Opening float**. **Record expense** in cash at a branch has **Paid from the drawer**, saying what your drawer should hold and warning when the expense is more. **Close my cash** explains the float, the cash taken and the cash paid out; the counts list shows them. Expenses filter **From the drawer**. In the staff API: `GET /api/v1/organizations/demo-gym/cash-counts/expected` shows `float`, `taken` and `paid_out`, and `POST expenses` takes `from_drawer`.

Receptionists pay from their own drawer (ADR 0068): `make demo` has the receptionist pay 150 ETB for water from their drawer at Main today. Sign in as the receptionist (`0911000002`): **Expenses** lists only theirs, and **Record expense** asks only what, how much, where and to whom (cash, today and the drawer are fixed). **Close my cash** shows it paid out. A receptionist voids one of theirs until it is counted; after, only owners and managers can.

The money log outside the panel (ADR 0069): sign in as the accountant (`0911000003`) and open **Activity**: the whole log. Filter it (for example **Flagged**) and choose **Download CSV** for what the list shows, or **Reports > Money log** for a period and branch. In the staff API: `GET /api/v1/organizations/demo-gym/money-log?flagged=1` and `GET /api/v1/organizations/demo-gym/reports/money-log?from=2026-12-01&to=2026-12-16`.

Cash handed over or banked (ADR 0070): `make demo` has the receptionist hand 1,000 ETB at Main to the owner, waiting to be confirmed, and the owner bank 2,000 ETB. As the receptionist (`0911000002`), **Cash counts > Hand over cash** takes cash out of your drawer for a person or the bank; **Close my cash** then shows it handed over. As the owner (`0911000001`), the inbox has the handover, and **Money > Handovers** has **Confirm I got it**. `php artisan cash-handovers:flag-unconfirmed` (hourly) flags in the money log one not confirmed within a day. In the staff API: `GET /api/v1/organizations/demo-gym/cash-handovers`.

Member invoices (ADR 0071): `make demo` adds a price list (Locker for a month, Towel, Lost key), an invoice for a locker and a towel the receptionist took 200 ETB of in cash, and one for a lost key, due in a week, left open. As the owner (`0911000001`), **Gym setup > Charges** keeps the price list. As the receptionist (`0911000002`), a member's page has **Raise invoice** (lines from the list or typed, with a running total); **Money > Invoices** lists them with what is owed, and an invoice's page takes payment, makes and texts a Chapa link, and (owners and managers) cancels one nothing is paid on. **Members who owe** and the dashboard's **Taken on invoices** include them. In the staff API: `GET /api/v1/organizations/demo-gym/invoices?status=open`; in the members app: `GET /api/v1/me/gyms/demo-gym/invoices`.

Invoice follow-ups (ADR 0072): `make demo` also invoices the first member for a locker every month from next month, and gives the second a towel invoice 3 days overdue. As the receptionist, **Raise invoice** has **Repeat** (this one now, the next ones by themselves at 08:00 on their day); **Money > Repeating invoices** lists them with **Change** and **Stop**. To raise due runs by hand, move one's `next_run_at` into the past and run `php artisan invoices:raise-due` (hourly from the scheduler). As the owner or accountant, the dashboard shows **Overdue invoices**, and **Reports** has the **Overdue invoices** CSV (`GET /api/v1/organizations/demo-gym/reports/overdue-invoices`). Members are reminded by `php artisan notifications:send-pack-reminders` (hourly, from 09:00): the overdue towel's reminder goes 3 days after its due date, so to see one, set an open invoice's `due_on` to 3 days ahead, today or 3 days ago and run it; the SMS is in the log for a member without the app.

Desk shop and stock (ADR 0073): `make demo` adds four products with cost prices (Water 500 ml, Protein bar, Sports drink, Gym towel), a delivery of them at Main (one towel, so it is running low), two waters sold to a walk-in for cash, a protein bar a member took to pay later on an invoice, and the owner's count of the water one short. As the owner (`0911000001`), **Gym setup > Products** keeps the list with cost prices; **Money > Stock** shows each product at each branch, **Count** records a count (a shortfall is flagged in the money log), and the dashboard shows **Taken at the shop** and **Running low**. As the receptionist (`0911000002`), **Money > Stock** has **Receive delivery**, and **Money > Shop sales** (or a member's page) has **Sell products**: pick the branch, the products (with what is left there), a member or nobody for a walk-in, and cash, Telebirr, CBE Birr, a transfer or, for a member, an invoice to pay later. Cash sales count in the cash count and Daily closing. As the owner or a manager, a sale's page has **Void sale**, which puts the stock back. **Reports** has the **Shop sales** CSV (with cost and margin) and **Stock** CSV. In the staff API: `GET /api/v1/organizations/demo-gym/stock` and `POST /api/v1/organizations/demo-gym/shop-sales`.

Promo codes for one member (ADR 0061): `make demo` gives Tigist a code of her own, 15% off for 30 days, in her inbox (`GET /api/v1/me/gyms/demo-gym/notifications`) and in `GET /api/v1/me/gyms/demo-gym/promo-codes`. As the owner (`0911000001`), a member's page has **Give a promo code**; **Promo codes** shows who each is for and filters **Who can use it**. Typing Tigist's code for another member, at the desk or in the app, is refused.

Discount totals (ADR 0060): with the demo loaded, sign in as the owner (`0911000001`). The dashboard's money shows **Discounts given** for the period once anything was sold below list price (widen the dates to see the demo's). **Reports > Insights** has **Discounts by month**: a chart by source, the months with each source and, as extra columns, each kind, and the codes and groups that gave the most, with a CSV. In the staff API, `GET /api/v1/organizations/demo-gym/insights/discounts?months=3`.

Running-low reminders (ADR 0059): `make demo` gives Tigist "10 classes" ending in 3 days, and her training already has one session left to book. After 09:00 gym time run `php artisan notifications:send-pack-reminders` (hourly with the scheduler): Tigist gets `training_running_low` and `class_pass_ending` in her inbox (`GET /api/v1/me/gyms/demo-gym/notifications`). Each goes once, and a drop-in is never "nearly used up". As the owner (`0911000001`), **Members' training** and **Members' passes** have a **Running low or ending soon** filter.

Discounts on training and class passes (ADR 0058): `make demo` lets `NEWYEAR` cover every training package and the Student group class passes. As the owner (`0911000001`), a promo code's form has **What it covers** (memberships, personal training, class passes) and a discount group's **What it applies to**. **Sell training** and **Sell class pass** take a promo code (try `NEWYEAR` on training) or, for owners and managers, a typed discount, and show the price; a Student member gets 10% off a class pass. The money log shows the list price beside a discounted sale, and **Download discounts** lists training and passes too. In the members app, `GET /api/v1/me/gyms/demo-gym/training-packages?promo_code=NEWYEAR`.

Trainer clash checks (ADR 0056): as the owner, open **Classes > Classes** and **Add a one-off class** at the time of a Boxing class: the demo trainer shows as "(taken then)" and choosing them is refused. Booking that trainer's personal training at 18:00 on a Boxing day is refused too, and the free times skip it. Add time off for the trainer over a Boxing day under **Trainer hours**: those classes lose their trainer, the **No trainer** filter finds them, and the owner gets **Classes need a trainer** in the inbox (as would Main's managers).
- **Jobs.** `php artisan classes:make-ahead` (daily) puts the next two weeks' classes on the timetable, and `php artisan classes:remind` (every 15 minutes) reminds members 2 hours before, or when the gym chose (ADR 0082).
- **The members app:** `GET /api/v1/me/gyms/demo-gym/classes`, `POST …/classes/{id}/book`, `POST …/class-bookings/{id}/cancel` and `GET …/class-bookings`. The staff API is under `/api/v1/organizations/demo-gym/class-types`, `class-schedules`, `group-classes` and `class-bookings`.

Member progress (ADR 0074): `make demo` measures Abebe's first trainee weekly since their training started (weight, waist, body fat and more), with a weight goal open and a waist goal already reached, and one weigh-in they recorded in the app. As Abebe (`0911000006`) or the owner (`0911000001`), that member's page has the **Progress** section (latest values with the change since the first, BMI, goals and entries), the **Progress over time** chart below, and the **Progress** actions: **Record measurements**, **Set goal**, **Stop goal** and **Delete a measurement**; a training's page has **Progress**. As the receptionist (`0911000002`) none of it shows. A measurement reaching an open goal marks it reached and pushes `progress_goal_reached`. The member's app: `GET /api/v1/me/gyms/demo-gym/progress`, `GET …/measurements?measure=weight` and `POST …/measurements`; the staff app: `GET /api/v1/organizations/demo-gym/members/{id}/progress`.

Leads and trials (ADR 0075): `make demo` adds a free **Trial day** plan and five leads: one from the sign-up page to call today, one to call tomorrow, one on trial, one joined and one lost. As the receptionist (`0911000002`), **Front desk > Leads** lists them (**Add lead**); a lead's page has **Log a call or note**, **Text**, **Start trial**, **Register as member**, **Follow-up**, **Mark lost** and **Reopen**, and the dashboard has **Leads to follow up**. Sell the one on trial a plan once their trial ends and their lead is joined. As the owner (`0911000001`), **Plans** marks a free plan **For free trials**, **Reports** has the Leads CSV, and **Gym setup > Gym settings** has the sign-up page's link: `/join/demo-gym` (`?lang=am` for Amharic), five sign-ups an hour from one address. `php artisan leads:erase-stale` erases leads that never joined after 12 months. The staff app: `GET /api/v1/organizations/demo-gym/leads?due=1`.

Refer a friend (ADR 0076): `make demo` gives 300 ETB for bringing a friend and 10% to the friend, and three friends Tigist (`0922345678`) sent: one who signed up with her link, one registered with a welcome code, and one who joined and earned her a code. As the owner (`0911000001`), **Gym setup > Gym settings > Refer a friend > Change** sets what each side gets, and **Reports > Friends sent by members** is the CSV. As the receptionist (`0911000002`), Tigist's page has the **Refer a friend** section with her code and link; open the link and sign up with a new number, then register that lead: the new member has a code under **Promo codes**. Sell them Monthly and take half (nothing yet), then the rest: Tigist gets hers. **Sent by** is on **Add lead** and on registering a member, and **Set who sent them** on a member's page until their first plan. The members app: `GET /api/v1/me/gyms/demo-gym/referrals`. The staff app: `referral_code` on `POST …/leads` and `POST …/members`.

Paying in parts (ADR 0077): `make demo` has Tigist (`0922345678`) paying what they still owe in two parts, the first 3 days late, and adds Meron Assefa (`0922000009`), who paid the first of three for Monthly.
- **As the receptionist** (`0911000002`): sell a plan with **Pay the rest in parts** on, and the membership's page opens **Agree parts** with equal ones filled in. Three parts within 30 days are allowed; a fourth, or a later date, is refused. **Take payment** suggests what is due now, and the **Paid in parts** section shows what each payment filled. Check Tigist in: they are let in, and you are told what is late. Agreeing new dates for them is refused, as a part is late.
- **As the owner** (`0911000001`): the dashboard has **Late parts**, **Money > Agreed parts** the list, **Members** the **Late with a part** filter, and **Reports** the **Late parts** CSV. **Gym setup > Gym settings > Paying in parts > Change** sets what the desk may agree. On Tigist's membership, **Agree parts** sets new dates and **End agreement** ends it with a reason.
- **Reminders** go out from `php artisan notifications:send-pack-reminders` (hourly, from 09:00), 3 days before a part is due, on the day and 3 days after, so Tigist's late one goes on the day the demo is made; the SMS is in the log for a member without the app.
- **The members app:** `GET /api/v1/me/gyms/demo-gym/dashboard` has `next_part`, and `POST …/memberships/{id}/payment-link` takes `{"pay": "due_now"}` or `{"pay": "all"}`. The staff app: `POST /api/v1/organizations/demo-gym/memberships/{id}/agreement` and `GET …/reports/late-parts`.

Changing plans (ADR 0078): `make demo` adds Helen Mulugeta (`0922000010`), who paid for Monthly 12 days ago and changed to 3 Months today, with the rest still to pay.
- **As the receptionist** (`0911000002`): Helen's page has both memberships. The new one's **Change of plan** section says what it was changed from, and its payments have one **Moved between plans**. On any running membership, or a member's page, **Change plan** shows what the new plan comes to (days unused and their worth, what is left to pay, and booked classes it doesn't include) and can take the payment or open **Agree parts**. A change to the cheaper **Day Pass** leaves money to give back, so it is refused.
- **As the owner** (`0911000001`): make that same change, and **Refund** opens next on the old membership with what is left to give back. **Memberships** has the **Change of plan** filter, with the ones still to be refunded, and **Money log** a line for each change. The dashboard's takings don't move.
- **The apps:** `GET /api/v1/organizations/demo-gym/memberships/{id}/plan-change?plan_id=` says what it comes to, and `POST` with `{"plan_id"}` makes it, with an optional `payment`. The members app shows `changed_to` and `changed_from` on `GET /api/v1/me/gyms/demo-gym/memberships`.

Staff shifts (ADR 0079): `make demo` gives the receptionist (`0911000002`) mornings and Marta Haile (`0911000008`, password `password`) afternoons at Main, Monday to Saturday, with their last five days: the receptionist late once and a clock-out forgotten, Marta a shift missed and a morning extra. The trainers' shifts are their Trainer hours.
- **As the owner** (`0911000001`): **Shifts > Rota** has the week and how each shift went; a person's row has **Change a day**, **Set week**, **Add time off** and **Take a shift off the rota**. **Clock-ins** has the one to check (**Correct** it) and **Record a time**; **Hours worked** the month and its CSV. **Gym setup > Gym settings > Shifts > Change** sets the minutes.
- **Clocking in.** No screen shows the code until you set one up: as the owner, open **Door screen** and press **Show the clock-in code here**. In another browser, as the receptionist, press **Clock in** at the top of any page and type the code; one from two minutes ago is refused, and so is a sixth try after five wrong ones. The dashboard then has **Staff in now**, and says who hasn't come. Remove the screen under **Clock-in screens**.
- **Jobs,** all in the scheduler: `php artisan shifts:make-ahead` (daily) keeps the rota four weeks ahead, `shifts:tell-who-is-late` (every 5 minutes) tells the branch's owners and managers once a shift, and `shifts:close-forgotten` (every 15 minutes) closes clock-outs forgotten two hours after the shift.
- **The staff app:** `GET /api/v1/organizations/demo-gym/clock-in`, `POST …/clock-in` and `…/clock-out`, `GET …/my-shifts`, `…/rota`, `…/clock-ins`, `…/staff-hours` and `…/staff-in-now`.

Staff pay (ADR 0080): `make demo` sets the pay of the receptionist (8,000 ETB a month), Marta (7,000) and Abebe (5,000, his sessions on top) from the 1st of last month, with that month's shifts: Marta missed one and is paid, Abebe waits for the owner, and the receptionist, late three times and given an advance of 2,000, is still to prepare. Selam and the others have no pay set.
- **As the accountant** (`0911000003`): **Money > Staff pay**, and last month. Open the receptionist: accept or change what is suggested for being late and the advance, **Add an amount** (a bonus), then **Send for approval**. The list warns of the repeating Salaries expenses the demo also has.
- **As the owner** (`0911000001`): **Approve** Abebe and the receptionist, one or several at once, then **Mark paid**; each is a Salaries expense of the whole gym that names nobody. Their pages have **Payslip**, **Give an advance** and **Not paid after all**. **Gym setup > Gym settings > Staff pay > Change** turns income tax and pension on; have an accountant confirm the pension first.
- **As Marta** (`0911000008`): **Shifts > My pay**, with the payslip to print. The receptionist's is there once they are paid.
- **As the manager** (`0911000004`): no salary shows, neither in **Expenses** nor the **Money log**.
- **Trainer pay** refuses **Record pay** for Abebe from last month on, as his sessions are in his staff pay; Selam's works as before.
- **The staff app:** `GET /api/v1/organizations/demo-gym/staff-pay?month=`, `…/staff-pay/{staff id}`, `POST …/approve` and `…/mark-paid`, and `GET …/my-pay`.

Pay extras (ADR 0086): `make demo` gives the receptionist an untaxed transport allowance of 600 ETB and a uniform of 200 taken off for three months, both from last month. The receptionist, Abebe and Marta have bank accounts, and a new one of Marta's waits.
- **As the owner** (`0911000001`): **Money > Staff pay > Bank accounts** has Marta's new number beside the old one, to **Confirm** or **Refuse**. The receptionist's page for last month has **Repeating amounts**, to change, stop or leave out of one month.
- **To pay through a bank:** approve Abebe and the receptionist for last month, then **Make bank files**, which shows what goes in each and who is left out. **Bank files** has **Download Excel**, **Mark file paid** (untick anyone whose transfer failed) and **Cancel file**. While a file is open, nobody in it can be marked paid alone or sent back.
- **As Marta** (`0911000008`): **Shifts > My pay** has **Bank account**, with the one in use and the one waiting. In the staff app it is `GET`, `PUT` and `DELETE …/my-pay/account`.

Personal training (ADR 0052): `make demo` adds two trainers, Abebe Kebede (`0911000006`, Main only, paid 40%) and Selam Tesfaye (`0911000007`, paid 250 ETB a session), the packages **10 sessions** and **5 sessions**, and three members' training sold three weeks ago with sessions done, missed, booked and one asked for in the app; staff passwords are `password`.
- **As the owner** (`0911000001`): **Personal training > Training packages** manages what is sold. On a member's page, **Sell training** picks a package, branch, trainer and first day; the training's page then has **Take payment**, **Book session** and its sessions with what is used, booked and left.
- **Sessions** lists today's, those to mark done or no-show, and those asked for in the app (counted on the menu), to **Confirm** or **Decline**.
- **Trainer pay** shows each trainer's month, **Set pay** and **Record pay** (a Salaries expense), and downloads as CSV, also from **Reports**.
- **As Abebe**: **My clients**, **My sessions** and **My earnings**, with no prices.
- **Buying in the app** (ADR 0053): `make demo` adds a member who bought **5 sessions** with Abebe in the app, paid with Chapa. With Chapa connected (**Gym setup > Chapa**), a member's app lists packages with `GET /api/v1/me/gyms/demo-gym/training-packages` and buys one with `POST …/training-packages/{id}/purchase` `{"branch_id", "trainer_staff_id"}`; once Chapa confirms, the training appears and the trainer gets **New client**. A training's page has **Create payment link** and **Send by SMS**, and **Payment links** names training links.
- **Trainer hours** (ADR 0054): `make demo` gives Abebe Monday to Saturday mornings at Main, and Selam weekday evenings at Main and Saturday mornings at Bole, with a day off ten days ahead. **Personal training > Trainer hours** shows them; as the owner, **Set hours** and **Add time off** (it cancels the sessions on those days and says how many first). **Book session** offers only the free times. As Abebe, the page is **My hours**. The apps: `GET …/training/{id}/free-times?date=&minutes=` (members) and `GET …/training-packs/{id}/free-times`, `PUT …/trainers/{id}/hours` and `POST …/trainer-time-off` (staff).
- **Reminders.** `php artisan training:remind-sessions` (every 15 minutes) reminds members of a booked session two hours before, or when the gym chose (ADR 0082).
- **The members app:** `GET /api/v1/me/gyms/demo-gym/training`, `POST …/training/{id}/sessions` and `POST …/training-sessions/{id}/cancel`. The staff API is under `/api/v1/organizations/demo-gym/training-…` and `trainer-pay`.

Billing gyms (ADR 0045): fill the `PLATFORM_*` lines in `.env` (the name, TIN and accounts printed on invoices), or save them under **Platform details** in the admin panel (ADR 0083). `make fresh` seeds the platform plans, and `make demo` bills a gym in each state: Demo Gym on Premium with an invoice due today (its owner sees the banner), Bole Fitness on its trial, Piassa Fitness paused for an unpaid invoice (its owner, `0911000020`, signs in to see what to pay) and Hawassa Fitness not billed; their owners' password is `password`. To try it by hand instead: As a platform admin, add a plan under **Plans** (for example 2,000 ETB a month, 500 for each extra branch, 10% off 12 months), then open Demo Gym and choose **Set up billing** with a first billing day a few days away. Run `php artisan platform-billing:run`: the invoice appears under **Invoices**, the owner sees it on **Platform bill** with a banner across the panel, and their SMS is in the log. To see a pause, move the gym's invoice past its pause day (`php artisan tinker --execute 'App\Domains\PlatformBilling\Models\GymInvoice::query()->acrossOrganizations()->latest("id")->first()->forceFill(["pauses_on" => now()->toDateString()])->save();'`) and run the command again; then **Record payment** on the invoice and the gym reopens. The command runs hourly from the scheduler.

What each platform plan includes (ADR 0081): `make fresh` seeds Starter (online payments and leads; 150 members, 1 branch, 5 staff), Standard (classes, training, the shop, invoices and offers too; 500 members, 3 branches, 20 staff) and Premium (everything). Plans seeded before this keep every feature, so run `make fresh` once. `make demo` adds Jimma Fitness, moved from Standard to Starter, with a class pass still in use; password `password`.
- **As its receptionist** (`0911000061`): no shop, invoices or offers. **Classes** is there to finish: Liya Mekonnen's pass still books, and there is no button to sell another.
- **As its owner** (`0911000060`): **Gym setup > Platform plan** shows what the gym has, how much of each limit it uses and what the other plans add. **Ask for this plan** on Standard.
- **As a platform admin:** **Plan requests** has the number waiting. **Accept** opens the gym's plan and terms; the shop and the rest are back in the gym's menu at once, and its owner's SMS is in the log. **Decline** says why. A gym's page has **What it has**, and the gyms list a filter for those at a limit. **Plans** edits what a plan includes: one with gyms on it can't be given less.
- **Bole Fitness** is on its trial, so it has everything; three days before the end `php artisan platform-billing:run` tells its owner what Starter lacks.

Late fees and each branch's numbers (ADR 0087): `make demo` sets fees at Demo Gym (100 ETB for cancelling a class late and 150 for not coming, 150 and 250 for training), with its second branch free to cancel until 1 hour before and 50 ETB after that. For yesterday's Boxing one member was charged for cancelling late and one for not coming: **Money > Invoices** shows both, raised by itself.
- **To see a late cancel,** sign in as the owner (`0911000001`), set **Members cancel a class in the app until** to 72 hours in **Gym setup > Gym settings**, and give up a place in the next Boxing class: the box asks whether to charge the fee. In the app, `POST /api/v1/me/gyms/demo-gym/class-bookings/{id}/cancel` answers `422` on `fee` until it is sent `{"fee": "100.00"}`.
- **Not coming** is charged by `php artisan fees:charge-no-shows` (every 15 minutes), an hour after the mark. Marking that the member came cancels the invoice while nothing is paid on it.
- **A branch's numbers** are on its page, in **Numbers of its own**.

Gym settings (ADR 0082): `make demo` gives Bole Fitness its own numbers (a class is cancelled until 6 hours before, memberships reminded of 10 and 2 days before with the SMS at 2, members counted inside for 2 hours), and switches off its shop and its member invoices, with one invoice still to be paid; password `password`.
- **As its owner** (`0911000010`): **Gym setup > Gym settings** has a section for each kind of setting, every one with **Change**. **What the gym uses** shows the shop off and member invoices **Off, once this is finished**. **Change** there lists what is open in what you untick. **Platform plan** says which are switched off by you, and the Activity page has each change.
- **As its receptionist** (`0911000011`): no shop in the menu, and **Invoices** without a button to raise one. Take the 300 ETB for Dawit Alemu's locker, and Invoices is gone too. The settings are there to read, with no **Change**.
- **Switch the shop back on** as the owner, and it is in the menu at once.

Admin control (ADR 0083): `make demo` adds Platform Helper, a support admin (`0911000092`), and gives Jimma Fitness two extras on top of Starter: Insights, free for two months, and room for 50 more members for 300 ETB a month; password `password`.
- **As a full admin** (`0911000091`): the dashboard has what gyms paid by month, what a month is expected to bring, and gyms joining and leaving. Jimma Fitness's page has **Extras**, with **Give an extra**, **Extend** and **End**, and **History**. **Admins** adds someone, asking for your own authenticator code; their invite is in the log. **Admin log** has all of it, and **Platform details** the name, TIN and accounts on invoices, which replace the `PLATFORM_*` lines once saved.
- **As the support admin:** gyms, **Use** and **Health**, with no prices and nothing to change except opening support access and resending an invite.
- **As Jimma Fitness's owner** (`0911000060`): **Platform plan** has **Added on top of your plan**, and **Platform bill** the next invoice with the 300 ETB in it.
- **Health** shows a scheduled job once the scheduler has run it: `make workers` starts it. `db:backup` runs only in production, so it says it is not on this server.
- **The APIs:** `GET /api/v1/organizations/bole-fitness/settings` has `rules` and `hidden_features`, and owners `PATCH` them.

Alerts, failed jobs and SMS limits (ADR 0084): `make demo` lets gyms on Starter send 200 SMS a month and gives Jimma Fitness 172 of them this month.
- **As a full admin** (`0911000091`): **Use** shows each gym's SMS, with Jimma Fitness near its limit. **Plans** sets **SMS a month**; fewer for a plan with gyms on it wait for the 1st. **Give an extra** on a gym's page can add more.
- **As Jimma Fitness's owner** (`0911000060`): **Platform plan** shows SMS sent of those allowed.
- **To see an alert:** run `docker compose stop queue`, do something that sends a message, such as taking a payment, and wait about ten minutes. The admin panel shows a red bar and, by day, the SMS is in the log. `make up` starts the queue again and the bar goes at the next check. `php artisan health:check` looks at once.
- **Failed jobs** are on **Health**, with **Try again** and **Remove** for full admins.
- **`http://localhost:8080/health`** says `ok` or `not ok`, for the service that watches the server from outside (see Going live).

Time off and swaps (ADR 0085): `make demo` gives the receptionist (`0911000002`) annual leave in about two weeks with an unpaid day after it, a request of Marta's (`0911000008`) to answer, and three swaps between them.
- **As the owner** (`0911000001`): **Shifts > Requests** has a count in the menu. **Approve** shows what the time off takes, the days left and who else is off. The exchange waiting there changes both people's day on **Rota** once approved. **Leave** has everyone's days, and **Set days** gives one person more. **Gym setup > Gym settings** has the days a year and when the leave year starts.
- **As the receptionist:** **My shifts** has **Ask for time off** and the annual days left, and each shift to come has **Swap**. **Requests** has the shift Marta asks them to take.
- **As Marta:** **Requests** has the shift offered to everyone, with **Take it**.
- **As a trainer** (Abebe): **My hours** has **Ask for time off**; their sessions stay until it is approved.
- **Unpaid leave** shows in **Staff pay** as a suggestion for that month, for someone with a monthly salary.

Importing members (ADR 0044): as the owner, open **Members** and choose **Import members**. **Download template**, add a few rows (try a duplicate phone, an unknown plan and a membership with an amount paid) and save it as CSV UTF-8, then **Upload file**. Each row shows its result and why; **Import N members** brings in the ready ones through the queue (run `make workers` first), and **Download rows not imported** gives the others back to fix. The amount paid shows on the member's membership as brought in, and the dashboard's money taken doesn't change.

Insights (ADR 0040): with the demo data loaded (`make demo`, which adds two months of activity), sign in as the owner and open **Reports > Insights**. Choose the last 3, 6 or 12 months and a branch; each chart has its figures beneath and a **Download CSV** button. The same figures are at `GET /api/v1/organizations/demo-gym/insights/revenue` (also `renewals`, `busy-hours`, `members`) with `?months=` and `?branch_id=`.

### Demo activity

The base seed is small on purpose, so the examples in this guide keep their ids. To see the gym busy, run `make demo` after `make fresh` (it adds nothing a second time). It adds:
- about 40 members at Main and Bole, in every membership state: active, ending this week, expired, frozen (one in the app), cancelled, upcoming and visit packs, a few sold with NEWYEAR or a typed discount;
- payments over the last two months by every method, some only part paid, and a refund;
- a month of check-ins at morning and evening peaks, a few turned away;
- payment links waiting (one texted), paid, needing a refund and refunded;
- an announcement sent and one scheduled for tomorrow;
- messages in the owner's and receptionist's Inbox.

It also adds two staff members: a manager at Bole Branch (`0911 00 00 04`) and a trainer (`0911 00 00 05`), password `password`. No member is texted or pushed while it runs.

- As the owner (`0911 00 00 01`), you see the money too, and every list: members, memberships, payments, check-ins and staff.
- As the receptionist (`0911 00 00 02`), everything covers Main Branch only, and the money is hidden on the dashboard. Members lists Abebe and Tigist, of Main; search for Hana, of Bole, and her page and membership still open, so the desk can check her in. Payments and check-ins show only those made at Main, and a payment taken at Bole is a 404. The API answers the same (ADR 0025).
- As the accountant (`0911 00 00 03`), you see the money and the payments.

To work the front desk, as the receptionist:

1. On Members, choose **Register member**.
2. On the new member's page, choose **Sell membership**: Monthly, from today.
3. On the membership's page, choose **Take payment**: cash, the amount it suggests.
4. Back on the member's page, choose **Check in**. The member is let in.

Then sign in as the owner. On that membership's page, **Cancel membership**, then **Refund** the cash. On the refund's page, **Void** it if it was a mistake. Each action asks only for what the API would, and refuses what the API would refuse, in the same words.

To take money online, as the owner, open **Online payments** and choose **Connect Chapa** with your Chapa test secret key (`CHASECK_TEST-…`). Managers and accountants see the page without the buttons. Then, as the receptionist, open Tigist's membership and choose **Create payment link**: it suggests what she still owes and opens the new link, with its address to copy and send. Pay it on Chapa's test page, then choose **Check now**: the link is paid, and the payment shows in Payments. **Payment links** lists them all, at your branches; filter by **Refund needed** for money Chapa took when nothing was due. See ADR 0029.

A waiting link also shows on its membership's page, and **Send by SMS** (there or on the link's page) texts it to the member; the SMS lands in `storage/logs/laravel.log` (run `make workers` first), and a second try within 10 minutes is refused. When the dashboard shows **Refunds to make**, give the money back from Chapa's dashboard, then, as the owner or accountant, open the link and choose **Mark refunded** with Chapa's reference as the note. The API does the same with `POST /api/v1/organizations/demo-gym/payment-links/{id}/sms` and `.../refunded`. See ADR 0031.

Staff messages arrive in the **Inbox** at the top of the menu, with the unread count (ADR 0027). Pay a link with Chapa's test card, or have Tigist freeze a membership in the app (above), and the owner's Inbox shows it; the accountant hears about money, the receptionist at Main about Main's members. Run `make artisan c=notifications:send-staff-morning-list` after 08:00 to send the morning list of members to call. The API answers the same at `GET /api/v1/organizations/demo-gym/notifications`.

To download a report, choose **Download CSV** on the Payments, Memberships, Check-ins or Members list, then a period and a branch. The dashboard also charts the period: takings each day (owners, managers and accountants only), check-ins each day and the busy hours. See ADR 0024.

To set up the gym, as the owner:

1. On **Branches**, choose **Add branch**: Piassa Branch, code `PIASSA`. Give it opening hours on its page, for example Monday 06:00 to 21:00; leave the week empty for always open. The API does the same with `POST /api/v1/organizations/demo-gym/branches` and `PATCH .../branches/{id}`.
2. On **Plans**, choose **Add plan**: a name, a price, how long it lasts, freeze days, visits for a pack, and the branches it is sold at (empty for every branch).
3. On **Announcements**, choose **New announcement**: send it now, or turn off **Send now** and choose a time in the gym's time zone. One that hasn't gone out can be changed or cancelled from the list.

Sign in as the receptionist (Main Branch only): selling to a Main Branch member offers the plans on sale there, not Bole Monthly. A manager limited to one branch manages only the plans sold at their branches. See ADR 0023.

**Promo codes** lists the gym's codes, with NEWYEAR already there, where each stands and how many times it was used. Add one with a discount (`20%` or `500`), optional first and last days, a total, once per member and some plans; archive it to stop it. As the receptionist, type NEWYEAR in **Sell membership**: it shows the price with the code and sells at it. See ADR 0030.

**Discount groups** holds groups such as Student 10% (`make demo` adds Student and Staff family). As the owner, open a member and choose **Discount group** to put them in one, optionally until a day. Selling to them then charges the group's price without typing anything, or a promo code's when it is lower; their plans in the app show `your_price`. **Download discounts** on the memberships list gives every discount in a period, typed, by code or by group, with what it cost. The API: `/api/v1/organizations/demo-gym/discount-groups`, `PUT .../members/{id}/discount-group` and `.../reports/discounts`. See ADR 0032.

To add staff, as the owner, open **Staff** and choose **Add staff member**: name, phone, role and branches. The SMS goes through the queue (run `make workers` first) to `storage/logs/laravel.log`: `grep 'SMS to +251944556677' storage/logs/laravel.log | tail -1`. Open the link, choose a password, and sign in with their phone. On their page you can change the role or branches, **Archive** them (they lose the gym on their next click), **Restore** them, or **Send invite again** while it's pending. **Forgot your password?** on the sign-in page sends a reset link the same way. See ADR 0017 to ADR 0019.

### Starting a real gym

We create each gym, with its first branch and its owner; the owner adds the rest of the staff in the panel. The easiest way is the admin panel (ADR 0042). Make yourself a platform admin once:

```bash
make shell
php artisan platform:admins add --phone="0911 00 00 00" --name="Selam Tadesse"
```

Open the printed link to set your password, then sign in at http://localhost:8080/admin. **Gyms** lists every gym with its figures; **New gym** opens one (name, address, time zone, members' message language, first branch and owner). The owner gets an SMS with a link, valid for 7 days, to set their password. On a gym's page you can change it, resend the owner's invite, and **Pause gym** with a reason: try signing in as its staff, or `GET /api/v1/me/gyms/demo-gym/branches` as a member, to see the refusal (`403 GYM_PAUSED`), then **Resume gym** (ADR 0043). `platform:admins list` and `remove` manage the admins.

The command line still works, for scripts:

```bash
php artisan gyms:create --name="Bole Fitness" --slug=bole-fitness --owner-name="Meron Assefa" --owner-phone="0911 22 33 44"
```

It asks for anything left out. `--timezone` (default `Africa/Addis_Ababa`), `--language` (`en` or `am`, default `en`) and `--branch` (default `Main Branch`) are optional. See ADR 0019.

## Deploying staging to Render

Staging runs on Render's free plan from the `deployment` branch: one web service that also runs the queue worker and the scheduler. Its database is on Neon's free plan, and holds the sessions, cache and queue too (no Redis on staging). Everything is declared in `render.yaml`, and the image is `docker/render/Dockerfile`. See ADR 0020.

### Once: the database on Neon

1. At [neon.tech](https://neon.tech), create a project in **AWS Europe Central 1 (Frankfurt)**, the region of the Render service, with Postgres 17 and a database named `gym`.
2. Under **Connect**, turn **Connection pooling** off and copy the connection string. It ends in `?sslmode=require`. The pooled one goes through PgBouncer, which doesn't keep Laravel's prepared statements between queries.

### Once: file storage on Cloudflare R2

1. In Cloudflare, open **R2**, create a bucket (for example `gym-staging`), and under its **Settings** allow public access through the `r2.dev` address. Keep that address.
2. Create a second bucket for the nightly database dumps (for example `gym-staging-backups`), and leave its public access **off**. A dump holds every member's phone number (ADR 0028).
3. Create a third bucket for member photos (for example `gym-staging-photos`), and leave its public access **off** too. The app shows photos through links that work for 10 minutes (ADR 0036).
4. In **R2 > Manage API tokens**, create a token with **Object Read & Write** on all three buckets. Keep the access key ID, the secret access key, and the S3 endpoint `https://<account id>.r2.cloudflarestorage.com`.

### Once: the Blueprint

1. In Render, choose **New > Blueprint**, connect the GitHub repository, and choose the `deployment` branch. Render reads `render.yaml` and lists `gym-platform`.
2. It asks for the values that are never committed:

   | Variable | Value |
   |---|---|
   | `APP_KEY` | The output of `make artisan c="key:generate --show"` |
   | `APP_URL` | Leave empty: the service's `onrender.com` address is used |
   | `DB_URL` | Neon's direct connection string |
   | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | The R2 token's keys |
   | `AWS_BUCKET` | The bucket's name |
   | `AWS_ENDPOINT` | `https://<account id>.r2.cloudflarestorage.com` |
   | `AWS_URL` | The bucket's public `r2.dev` address |
   | `BACKUP_AWS_BUCKET` | The private backups bucket's name |
   | `PHOTOS_DISK`, `PHOTOS_AWS_BUCKET` | `photos`, and the private photos bucket's name |
   | `DOOR_LIST_SIGNING_KEY` | The secret key from `php artisan door-list:generate-key`; give its public key to the staff app |
   | AfroMessage, Firebase and Sentry settings | Leave empty until going live (below) |

3. Choose **Apply**. The first build takes several minutes. Each start runs the migrations, then the app answers at `https://gym-platform.onrender.com/up` (or the address Render shows). The panel is at `/staff`.

After that, every push to `deployment` deploys again. If a build or a migration fails, Render keeps the previous version running; the reason is under the service's **Logs**.

### The first gym on staging

Render's free plan has no shell, so create gyms from your machine against the staging database, with the same Neon connection string:

```bash
docker compose exec \
  -e DB_URL="postgresql://...@ep-....eu-central-1.aws.neon.tech/gym?sslmode=require" \
  -e APP_KEY="<the APP_KEY set on Render>" \
  -e APP_URL="https://gym-platform.onrender.com" \
  -e QUEUE_CONNECTION=sync -e SMS_DRIVER=log \
  app php artisan gyms:create --name="Bole Fitness" --slug=bole-fitness --owner-name="Meron Assefa" --owner-phone="0911 22 33 44"
```

`APP_KEY` must be staging's own key: password links are stored as a hash keyed with it, so a link made with your local key never works on staging ("This link no longer works"). If that happened, choose **Forgot your password?** on staging's sign-in page; that link is made on Render and arrives in Render's **Logs**.

`QUEUE_CONNECTION=sync` sends the owner's SMS right away instead of queueing it in your local Redis, and `SMS_DRIVER=log` writes it to your own `storage/logs/laravel.log`: `grep 'SMS to +251911223344' storage/logs/laravel.log | tail -1`. Open the link to set the password, then sign in at `/staff`. Staff the owner adds later get their SMS in Render's **Logs**, because staging uses the `log` drivers.

### What to expect from the free plan

- The service sleeps after 15 minutes without visits, and the first visit after that takes about a minute. While it sleeps, scheduled work waits until it wakes.
- Neon's free plan doesn't expire, but holds 0.5 GB and suspends the database when idle; the first query after that waits a moment while it wakes.
- The nightly backup runs at 02:00 in Addis Ababa only if the service is awake then; a sleeping scheduler skips it rather than catching up. An always-on instance backs up every night.

## Going live

Everything below is built and switched off; each part is turned on from the service's **Environment** in Render, without a code change, and Render deploys again on save. See ADR 0028.

### Real text messages (AfroMessage)

1. At [afromessage.com](https://afromessage.com), create the platform's account, an identifier, and an approved sender name.
2. Set `AFROMESSAGE_TOKEN`, `AFROMESSAGE_IDENTIFIER_ID` and `AFROMESSAGE_SENDER_NAME`, then `SMS_DRIVER=afromessage`.
3. Ask for a sign-in code in the members app with your own number: it should arrive by SMS, and no longer appear in the **Logs**.

### Real pushes (Firebase)

1. In the [Firebase console](https://console.firebase.google.com), create the platform's project with the members app's Android and iOS apps, and under **Project settings > Service accounts** generate a new private key.
2. Base64-encode the downloaded key on one line: `base64 -w0 service-account.json` (on macOS, `base64 -i service-account.json`).
3. Set `FCM_PROJECT_ID` to the project's ID, `FCM_CREDENTIALS_JSON` to that line, then `PUSH_DRIVER=fcm`.
4. A key that isn't right fails each push with a message naming the variable, in the **Logs** and in Sentry.

### Online payments (Chapa)

Nothing changes on the platform: each gym connects its own Chapa account (ADR 0009). The owner replaces the test key with the live one under the panel's **Online payments**, **Replace key**, or with `PUT /api/v1/organizations/{gym}/chapa-account` (ADR 0029).

### Watching from outside

Nothing in the app can tell that all of it is down, so a free uptime service should open `https://<the app>/health` every five minutes and tell you when it doesn't answer `200`. The page says only `ok` or `not ok`: not ok while there is a problem the admin panel shows, or when nothing has checked for 15 minutes (ADR 0084). Leave the host's own health check on `/up`, or a failed job would restart the app.

### Error tracking (Sentry)

1. At [sentry.io](https://sentry.io), create a Laravel project and copy its DSN.
2. Set `SENTRY_LARAVEL_DSN`. Unhandled errors from the API, the panel, the queue and the scheduler then appear in Sentry, with only the user's id and the gym's slug; refusals, validation errors and 404s don't.

### Backups and restoring

`php artisan db:backup` dumps the database to the private bucket as `YYYY-MM-DD.dump`, every night on the deployed app, and keeps 30 days. A failed backup shows in the **Logs** and in Sentry. The development image's `pg_dump` is Debian's version 15, which refuses to dump Neon's Postgres 17, so backups run from the Render image, which has version 17.

To restore, download the dump from the backups bucket in Cloudflare, then restore it into an empty database (for example a new database `gym_restored` in the Neon project), with `pg_restore` 17 on your machine:

```bash
pg_restore --no-owner --no-privileges --dbname="postgresql://...neon.tech/gym_restored?sslmode=require" 2026-11-15.dump
```

Add `--clean --if-exists` to restore over an existing database, or `--table=members` for one table. Point `DB_URL` at the restored database once you have checked it.

## Troubleshooting

**"port is already allocated".** Something on your machine already uses that port (often a local PostgreSQL). Set a different one in `.env`, for example `FORWARD_DB_PORT=5433`, then `make up`.

**"Permission denied" on `storage/` or `vendor/`.** The image was built with a different UID than yours. Run `make build` (the Makefile passes your UID), then `make up`.

**The `gym_testing` database does not exist.** Scripts in `docker/postgres/init/` run only when the data volume is created. If the volume already existed, create the database by hand:
`docker compose exec postgres createdb -U gym gym_testing`.
Alternatively, `docker compose down -v` deletes **all** volumes (every local database and file) and starts clean. Never run `down -v` casually.

**The queue or scheduler keeps restarting.** They crash until `vendor/` exists and `.env` is configured. Check with `docker compose logs queue`.
