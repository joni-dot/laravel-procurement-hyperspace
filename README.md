# Procurement Hyperspace

Open-source software for procurement teams, built from modules:

- **Supplier relationship management (SRM):** suppliers, contacts, certificates, contracts, ratings, risk and spend. Available now.
- **Project procurement register (PPR):** everything a project must buy (its _packages_), with numbering, milestones, lead times, risk levels and notifications. Available now.

It works as a single-page app: pages change without full reloads.

This repository continues the [laravel-srm](https://github.com/joni-dot/laravel-srm) and [laravel-ppr](https://github.com/joni-dot/laravel-ppr) apps, and both apps' git history is kept here. The goal is a cloud service that many companies can use, which people can also host themselves. Steps towards it:

1. One repository, with the supplier features as a module _(done)_
2. Companies: one account per person, invitations to several companies and a company switcher, each company's data kept apart _(done)_
3. The project procurement register joins as a module _(done)_
4. The modules work together: packages linked to suppliers, one dashboard and one set of notifications _(done)_
5. Getting started: a setup checklist, supplier import and a demo company _(done)_
6. Production: Docker image, hosting guide, backups, monitoring and an internal security test _(done; an outside security test follows once it is hosted)_

## Tech stack

| Part                    | Tool                               |
| ----------------------- | ---------------------------------- |
| Backend                 | Laravel 13 (PHP 8.5)               |
| Frontend                | Vue 3 + TypeScript, via Inertia.js |
| Styling                 | Tailwind CSS                       |
| Database                | PostgreSQL 19                      |
| Cache, sessions, queues | Redis                              |
| Local setup             | Docker (Laravel Sail)              |

## Getting started

You only need **Docker** and **git**. Everything else runs inside containers.

```bash
cp .env.example .env                 # then set DB_PASSWORD and DB_OWNER_PASSWORD to long random values (Docker will not start without them)
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:latest composer install
./vendor/bin/sail build              # build the app image (first time only)
./vendor/bin/sail up -d              # start the app, database, Redis, Mailpit and the queue worker
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan passport:keys   # keys that sign API tokens; kept out of git
./vendor/bin/sail artisan migrate --database=owner   # migrations run as the database owner, see "Companies"
./vendor/bin/sail pnpm install
./vendor/bin/sail artisan app:create-user --platform-admin   # there is no public sign-up
./vendor/bin/sail pnpm run dev       # live-reloading frontend
```

**After a PostgreSQL version change** (for example from 18 to 19) the development database refuses to start on the old version's data. It holds only test data, so start it afresh (the volume is named after the project folder; `docker volume ls` shows it):

```bash
./vendor/bin/sail down
docker volume rm procurement-hyperspace_sail-pgsql
./vendor/bin/sail up -d
./vendor/bin/sail artisan migrate --database=owner
./vendor/bin/sail artisan app:create-user --platform-admin
```

Open http://localhost:8090. A platform admin turns on two-factor sign-in in their security settings, then creates companies on the **Companies** page; each company's first admin gets an invitation and invites the rest from the **Users** page.

Want something to click around in? `./vendor/bin/sail artisan db:seed` creates a **Demo Company** (`/demo`) with an admin, test@example.com with the password `password`. Fill it with about 2,000 made-up suppliers (these refuse to run in production):

```bash
./vendor/bin/sail artisan db:seed --class=DemoSupplierSeeder
./vendor/bin/sail artisan db:seed --class=DemoCertificateSeeder
./vendor/bin/sail artisan db:seed --class=DemoContractSeeder
./vendor/bin/sail artisan db:seed --class=DemoRatingSeeder
```

For projects, `./vendor/bin/sail artisan db:seed --class=DemoProjectSeeder` adds a made-up project with about 3,000 packages to the Demo Company, most with milestone dates so some are late and some have time to spare. It takes a few minutes and refuses to run in production. Its people join the company as viewers, so their project roles decide what they may do; the demo admin is its project manager.

Emails (invitations, password resets, certificate reminders) are sent in the background by the `queue` container and show up in Mailpit at http://localhost:8027.

The ports differ from the old SRM and PPR apps', so all three can run at the same time. Change them in `.env` if needed.

The `scheduler` container runs timed jobs. Every morning at 06:00 (UTC) it emails certificate reminders: each person gets one email listing all their certificates that need renewing. To send due reminders right away while testing:

```bash
./vendor/bin/sail artisan app:send-certificate-reminders
```

At 04:00 (UTC) it also checks every project's risk levels and sends date reminders as in-app notifications (`sail artisan packages:check-risks`, see "Notifications").

After changing PHP code that runs in the background, restart the workers with `./vendor/bin/sail restart queue scheduler`.

## Running it for real

One Docker image (`Dockerfile`) runs every part: the web server, background jobs, the scheduler and the database migrations. `compose.production.yaml` is a ready setup for one Linux server, with automatic HTTPS. It works with any hosting provider, and each part can be swapped for a managed service (PostgreSQL, Redis, S3-compatible storage). Copy `.env.production.example` to `.env` and follow the guides:

- [docs/hosting.md](docs/hosting.md): the first install, updates, running behind a load balancer, managed services and a security checklist.
- [docs/backups.md](docs/backups.md): the database sends every change to a separate, encrypted backup bucket within about a minute, and makes a backup every night, kept for 30 days. Any moment of those 30 days can be restored, and a monthly restore drill (`docker/postgres/restore-drill.sh`) proves the backups work. The backup bucket can be set up so that even someone who takes over the server can't delete old backups. Uploaded files are kept in S3-compatible storage (`UPLOADS_DISK=s3`) with versioning switched on. With a managed database, use the provider's point-in-time restore instead.
- [docs/monitoring.md](docs/monitoring.md): `/health` tells an uptime monitor whether the database, its backups, Redis, background jobs and the scheduler work (200 or 503, with check names only); `/up` only says that the app answers, for Docker and load balancers. Error reports to Sentry or GlitchTip are off unless `SENTRY_LARAVEL_DSN` is set; they name people and companies by id only and never include form data, cookies or query values. Logs are JSON lines on the containers' output.

The HTTPS proxy waits for each request's whole body before passing it on, with time limits for slow connections, so slow uploads can't tie up the app's PHP workers; a load balancer used instead should do the same, and the server should limit open connections per visitor ([docs/hosting.md](docs/hosting.md)). Security events (sign-ins, failed sign-ins, lockouts, account, membership and platform changes, refused requests) are logged as JSON lines with ids only, and every answer carries an `X-Request-Id` that matches its log lines. Security events are kept for one year and other logs for 30 days ([docs/monitoring.md](docs/monitoring.md)).

Behind a proxy or load balancer, list its addresses in `TRUSTED_PROXIES`. Only then does the app see visitors' real addresses (for rate limits) and know that the connection was HTTPS; anyone else could fake those headers, so nobody is trusted by default.

GitHub checks every pull request three ways: the tests (workflow `tests`, which also runs `composer audit` and `pnpm audit --prod`, so a newly published security advisory for a package fails the next pull request), the production image, started and checked from outside and inside by `bin/image-smoke-test` (workflow `image`), and the backups, with a real backup, restore drill and point-in-time restore (workflow `backups`).

## Companies

The service holds many companies, and each company's data is kept apart. A person has one account (their email address) and can belong to several companies, with a role in each.

- **Addresses:** a company opens at `/{its address}`, for example `/acme/suppliers`. People who aren't members get "not found", the same answer as for an address no company has, so outsiders can't tell which companies exist.
- **Switching companies:** the menu at the top of the sidebar shows the open company and every company the person belongs to (suspended ones are shown but can't be opened), plus their invitations and account settings. No new sign-in is needed. Signing in, or opening `/`, goes to the company used last.
- **Home page:** `/{company}` opens the company's **Home** page. Each module adds its own sections, and each section is shown only to the people it is useful for:
    - Projects: **My next actions** (the 10 most urgent, for project members) and **My projects** (one row of numbers per project, for project members and admins; an admin in no project gets a link to Projects).
    - Suppliers: the attention tiles and the soonest dates, for everyone. Contract tiles and dates appear only for buyers and admins.
    - **Getting started** (company admins, at the top): a short checklist: add suppliers, choose the certificates you track, choose where reminders go, create the first project, invite colleagues. Each step ticks itself from the company's data, and the list disappears for good once an admin's Home finds every step done (`companies.onboarding_completed_at`), even if a step later looks open again. Any admin can hide it for the whole company; while steps are still open, "Show the getting-started checklist" at the bottom of Home brings it back. Demo companies don't show it. Modules add steps through `App\Onboarding\OnboardingSteps`; a step belongs there only if one cheap query can tell whether it is done.
    - Each section links to its module's full dashboard, which stays where it was. The sections arrive just after the page, with grey placeholders meanwhile.
- **Account and company:** name, email, password and two-factor sign-in belong to the account and work everywhere. Roles, settings (such as the reminder email) and API clients belong to one company.

### Roles in a company

| Role   | Can do                                                                          |
| ------ | ------------------------------------------------------------------------------- |
| Admin  | Everything, plus users, categories, certificate types, API clients and settings |
| Buyer  | Add, edit and archive suppliers and their contacts                              |
| Viewer | Look only                                                                       |

These roles decide what people may do with suppliers. In projects, an admin can do everything in every project of the company; everyone else gets their rights from their role in each project (see "Projects"), so a company viewer can run a project.

### Users and invitations

Each company's admins manage its people on **Users** (`/{company}/admin/users`). They invite someone by name, email and role, change roles, deactivate or reactivate members, and resend invitations. They can't edit a person's name or email, because those belong to the person's account, and nobody can change their own role or deactivate themselves, so a company always keeps an admin (even when two admins change each other at the same moment: `App\Companies\AdminLock`).

- **Inviting looks the same whether or not the address already has an account.** Until an invited person joins, the list shows only the name and address the inviter typed. An address must be a full one, with a dot after the @ (name@company.com); `anna@acme` is refused as a likely typo.
- **A new address** gets an email with a link to set a password, which joins the company and signs them in.
- **Someone with an account** signs in and chooses Accept or Decline, from the email link or from their **Invitations** page (`/invitations`). Nobody joins a company without accepting. An invitation sent from the platform says it came from the service's support team; the platform admin who sent it is never named.
- Invitation links work for 3 days (`auth.invitations.expire`, in minutes) and only once; a new link replaces the old one. Unknown, used and expired links all get the same answer.
- **Daily limits:** a company sends at most 200 invitations and uploads at most 1,000 files a day (`App\Companies\DailyLimits`), on top of the per-minute limits. Only invitations actually sent and files actually stored count; refused or invalid requests don't, so nobody without the right to invite or upload in a company can use up its limits.
- **Platform admins who joined** are marked "Platform admin" in the list. The people who run the service never need to be in a company, so a company admin who didn't invite one can deactivate them.
- **Deactivating** takes a person out of that one company; their account, their history there and their other companies stay. For an invitation not yet accepted this is **Withdraw invitation**: its link stops working and it leaves the list, like a declined one (the audit log keeps it); to bring it back, invite the address again. Reactivating is only for people who were members, and inviting a deactivated member points to Reactivate instead. Inviting an address that already has a pending invitation (expired or not) is refused and points to **Resend invitation** in its row; nothing changes and no email is sent. People who belong to no company land on their Invitations page. Declining asks first ("Decline this invitation?").
- **Known limit:** the "deactivated, reactivate instead" answer is given for the address the member's account has now. If a deactivated member has since changed their account's address, an admin who types the new one learns that it belongs to that former member. Fixing it needs an invitation separate from the membership row (one row per person per company), so it is left for later; it tells only a company's own admin something about its own former member, and only for an address they already guessed. The same holds for a pending invitation: if the invited person changes their account's address and an admin then invites the new one, the existing invitation is sent again under the new address and name instead of a second row appearing, so the admin learns that the new address belongs to the person already invited.

Users are deactivated, never deleted, so their history stays intact.

**Former members keep the name they had.** Everywhere in the company (project members, package owners and buyers, risk flags, supplier comments, ratings, responsible people, risk overrides and contract owners), someone who has been deactivated is shown with the name and email they had when they left, never their account's later ones; active members are shown as they are now (`Membership::nameOnRecordsSql()`).

### Platform admins

Platform admins run the service at `/platform/companies`. They never see a company's data, only its name, address, status and number of members. They must turn on two-factor sign-in, have used it (or a passkey) in the same browser session, and enter their password again if they haven't recently, before the platform pages open; everyone else gets "not found" there. Create the first one with `sail artisan app:create-user --platform-admin`.

- **Creating a company:** a name, an address (lowercase letters, digits and dashes, at most 40 characters) and the first admin's name and email. That person gets an invitation to be the company's admin. Self-hosters can do the same with `sail artisan app:create-company "Acme Oy" acme anna@example.com --admin-name="Anna"`; the command also prints the invitation link, to pass on if email isn't set up yet (treat it like a password). Addresses the app uses itself (`platform`, `settings`, `login`, `api` and so on) are reserved.
- **A company without an admin:** if the first admin's invitation expires or went to a mistyped address, nobody in the company can invite people. While nobody has joined the company, a platform admin can send the invitation again or to a corrected address (the person button on the company's row); a link sent earlier to another address stops working, and that withdrawn invitation never shows up in the company's Users list. A company that has members but no admin left (an admin whose account is deactivated doesn't count) gets one of its own active members as admin instead. The platform admin searches its members by name or email (at most 20 shown at a time) and picks one, who gets an email about it; the platform admin is never offered and never joins the company. If the platform admin is the company's only active member, a first admin is invited instead. Once the company has an admin, its own admins invite people.
- **Changing an address:** old links keep working; they forward the company's members to the new address. An address that a company has ever had is never given to another company.
- **Demo companies:** "Create demo company" makes a company filled with made-up data for demos and trials: about 150 suppliers with contacts, certificates, ratings, spend and a few contracts, and one project of about 50 packages with dates around today, some with suppliers chosen. It is named and gets its first admin like any company, and the platform admin still sees none of its data. Self-hosters can run `app:create-company … --demo`. A demo company is marked "Demo" in the company switcher and on the platform list, and every page in it says "Demo company: the data is made up." The data names nobody but the first admin, so a declined invitation to a demo company is withdrawn rather than deleted, and the platform can invite only that same address again (for someone else, create a new demo company); the platform's "Invite the first admin" dialog fills in that first admin and doesn't let the address be changed. Overdue dates in the made-up project are recorded as already reminded, so joining brings no flood of old reminders. Each module adds its part through `App\Companies\DemoData`; because this runs in production, the data comes from fixed word lists, never Faker.
- **Suspending** a company stops its members (and its API clients) from opening it but keeps all its data; reopening gives everything back. A member who opens it gets a page saying so, with their account menu and the company switcher (where it is marked Suspended); the company itself stays closed. Someone whose only company is suspended is told that on their Invitations page, rather than that they belong to no company.

### Behind the scenes

- **The database keeps companies apart too.** Every company table has PostgreSQL row-level security: the database only shows and accepts rows of the company the request works for, and with no company it shows nothing. Links between rows, and to people, can't point into another company. The app connects as a database user that can only read and write rows, so it can't switch this off; a separate owner user runs the migrations (`DB_OWNER_USERNAME`, `artisan migrate --database=owner`). When hosting, create both users the way `docker/pgsql/app-role.sql` describes; the tests fail if the app's user is a superuser, can bypass row-level security or owns tables.
- **Background work:** queued jobs run in the company they were queued from. Timed jobs (contract renewal, contract and certificate reminders) go through every company that isn't suspended, one at a time; each email covers one company, names it in the subject, goes to that company's people (or its own reminder email) and links into its address, built from `APP_URL`. A failure in one company is logged and the others still run.
- **Notifications** belong to the company of their project. Someone in several companies sees each company's notifications only inside it; the bell counts the company the menu points into (on account pages, their home company), and platform pages never count them. The daily risk check queues one job per project of every active company, and each job runs inside its project's company.
- **"Deactivated" means "no longer in this company".** In projects, an owner or buyer whose membership in the company is deactivated (or whose account is) counts as deactivated there and turns their packages amber, even if they are active in another company.
- **Files** are stored under `companies/{company id}/...` on the private disk.
- **Known limit: supplier search in very large companies.** Row-level security stops PostgreSQL from using the fast text index for the supplier search (its `ILIKE` operator isn't "leakproof"), so the search reads all of the company's suppliers. That takes a few milliseconds at about 2,000 suppliers and about 70 ms at 30,000. Accepted for now; if a company grows far past about 10,000 suppliers, a separate search table is the planned fix.
- **A test tries every company page** that takes a record with another company's records and expects "not found" (`CrossCompanyAccessTest`); a new page of that kind fails the test until it is added there.

Suppliers are archived, never deleted, and can be restored. Contacts are people, so they are truly deleted when removed.

## Importing suppliers

Buyers and admins add many suppliers at once under **Suppliers → Import**:

- **The file:** CSV (comma, semicolon or tab; UTF-8, or the Windows encoding Excel uses) or an Excel workbook (.xlsx, first sheet only), up to 5 MB and 5,000 suppliers. The page offers templates with the header row and explains each column.
- **Check first:** the page shows what the file would do before anything is saved: how many suppliers would be added, skipped or have errors, each problem with its row and column, and the first suppliers to be added. The file is never stored: **Import** sends it again and it is checked again.
- **Same rules as the forms:** rows are tidied and checked exactly like the New supplier and contact forms. Formulas are never worked out. In a CSV file each cell is read as the text that was typed, so a cell starting with "=" is kept as it is (`=Equal Oy` imports as `=Equal Oy`). In an Excel workbook a cell starting with "=" is read as a formula: it imports as the result Excel saved with it, or as empty when there is none or the result is an error such as #N/A. This includes text typed with a leading apostrophe, so a name that really starts with "=" is imported from a CSV file or typed in the form. Rows with errors are left out; the rest are saved together, all or nothing.
- **Never overwrites:** a row is skipped when the company already has its supplier number, or its country and business ID (archived suppliers count too), and when it repeats an earlier row of the file.
- **Categories and people:** unknown category names are created when an admin imports; a buyer gets a warning and the category is left off. The responsible buyer is given by email and must be an active buyer or admin, otherwise it is left empty with a warning. A contact name creates the primary contact.
- **Speed:** a file of 5,000 suppliers takes about 5 to 10 seconds to check, and as long again to import (the import checks it again). Each person may check or import 20 files a minute.
- **Limits that protect the server:** besides 5 MB and 5,000 suppliers, a file may have at most 20,000 rows counting empty ones, and 200 columns; a workbook may unpack to at most 50 MB, counted as it is really unpacked, not as the file claims. An admin's file may create at most 100 new categories.

## Ratings, risk and spend

- **Ratings:** buyers and admins score a supplier from 1 to 5 on each criterion. The overall score is the weighted average, and the latest rating (by date) counts. Admins manage the criteria and their weights, which cannot total more than 100%; changing a weight recalculates all saved overall scores and risk levels. A criterion old ratings use is retired, not deleted.
- **Risk level** is calculated live, and buyers and admins can override it with a reason:
    - **High:** the supplier is blocked, the latest rating is below 2.5, or a valid required certificate is missing.
    - **Medium:** the latest rating is below 3.5, or a certificate has expired or expires within 30 days with no replacement.
    - **Low:** everything else, including suppliers with no rating yet.
- **Contracts are left out of risk on purpose:** viewers can see risk, but not contract details.
- **Spend** is one amount per supplier per year, visible only to buyers and admins. Amounts in different currencies are not added together.

The thresholds are in `app/Modules/Srm/Enums/RiskLevel.php`. The rules exist twice and must change together: `app/Modules/Srm/Compliance/SupplierRisk.php` (the page) and `Supplier::withRiskLevel()` (the list filter). `SupplierRiskTest` fails if they disagree.

## Contracts and documents

- **Who sees what:** everyone can see how many contracts a supplier has. Only buyers and admins can see contract details, values and files.
- **Key date:** reminders count back from the last day to cancel for auto-renewing contracts, and from the end date for the rest.
- **Auto-renewal:** every morning at 05:30 (UTC), active auto-renewing contracts past their end date move forward by their renewal term. Set a contract to Terminated to stop this. Each contract is read again just before it is renewed, so one ended or changed while the job runs keeps that change. A contract that can't be saved is reported and skipped; the company's other contracts are still renewed, and the job tries it again the next morning.
- **Reminders:** up to five per contract, each its own number of days; the same number twice is refused. The first one added starts at 7 days, later ones empty. They go to the bell (and daily summary email) of the contract owner, else the responsible buyer, or by email to the reminder email under **Settings** when there is neither; with no reminder email set either, nobody gets them (Home's getting-started checklist asks admins to choose one). They never include prices.
- **Documents** (PDF, JPG, PNG, .docx, .xlsx, up to 20 MB) are stored privately. Macro-enabled Office files are rejected. This is checked from the file's content, not just its name, so a .docm or .xlsm renamed to .docx or .xlsx is refused too. A file whose name is an allowed type but whose content isn't one (a text file renamed .pdf, a .docx that can't be opened) is refused as damaged, and an Office file with too many parts to check is refused too. PDFs and pictures are recognised by how they start and are not opened further, so a damaged one with the right start is accepted. A file of another type is refused with a message listing the allowed types (for certificates: PDF, JPG or PNG).

To run these jobs right away while testing:

```bash
./vendor/bin/sail artisan app:renew-contracts
./vendor/bin/sail artisan app:send-contract-reminders
```

## Certificates

- Each certificate has its own reminders (for example 60 and 14 days before it expires). They go to the bell (and daily summary email) of the supplier's responsible buyer, or by email to the reminder email set by an admin under **Settings** when there is none. With no reminder email set either, nobody gets them. The Add certificate dialog says which applies to the supplier.
- The same certificate can't be added to a supplier twice: one with the same type, number and expiry date as another is refused. A renewed certificate may keep its number, and certificates without a number are never compared.
- Admins can mark a certificate type as **required**. Active suppliers without a valid certificate of that type are flagged in the supplier list.
- Uploaded files (PDF, JPG, PNG, up to 10 MB) are stored privately and can only be downloaded by signed-in users.

## Comments

- **Who writes:** buyers and admins can comment on a supplier and on its contracts. Everyone can read supplier comments; contract comments are for buyers and admins only, like the rest of the contract.
- **Where they show:** each page shows its own comments, oldest first, with the box for a new comment underneath. They read like a chat: your own comments on the right, marked "You", and other people's on the left. Supplier comments are on the supplier page and contract comments on the contract page.
- **Changing them:** people can edit their own comments (shown as "edited") and delete them. Admins can delete anyone's comment, for example to remove personal data.
- **Kept with their record:** comments on archived suppliers are read-only. Deleting a contract deletes its comments too.

## API for other systems

Other systems, such as an ERP or a reporting tool, can read company data through an API: suppliers, ratings, certificates, contracts, spend, and the projects an admin picks. They can also add suppliers and change their details, add and change certificates, set spend, and add and change packages in those projects, and the suppliers on them. There are no public endpoints: every request needs a valid access token. Each API client belongs to one company and only ever sees that company's data; a suspended company's clients get no tokens, and tokens they already have are refused.

- **Who gets access:** an admin adds the system on the **API clients** page, ticks what it may read and names a responsible person. The page asks for the admin's password again first.
- **Some scopes need another.** **Write suppliers** needs **Read suppliers**, because a system finds the suppliers it changes, and gets its answers, by reading them. Ticking one ticks the other, unticking Read suppliers unticks Write suppliers, and the server refuses a client that has Write suppliers without Read suppliers. **Write certificates** and **Write spend** need their read scopes in the same way, and so does **Write projects**, which reaches only the projects picked under **Read projects**.
- **Restricted data is marked.** "Read contracts", "Read spend" and "Write spend" give data that only buyers and admins see in the app; the dialog says so under the tick.
- **Projects are picked one by one.** Ticking **Read projects** opens a searchable list of the company's projects; the client reads only the ones picked there, and the form won't save "Read projects" with none picked. New projects are never added by themselves. Taking a project away works at once, even for tokens issued before; unticking "Read projects" clears the picks and ends the client's tokens. Changes to the picks are in the admins' audit log, with each project's code and name.
- **Signing in:** the system uses OAuth 2.0 client credentials. It sends its client ID and secret to `POST /api/oauth/token` and gets an access token that lasts 15 minutes. There are no refresh tokens; it simply asks again. No other OAuth flows are offered.
- **The secret is shown once.** The app keeps only a hash. If the secret is lost or may have leaked, create a new one: the old secret and its tokens stop working at once. Revoking a client is permanent; it stays in the list for the record.
- **Suppliers** (scope `suppliers:read`): `GET /api/v1/suppliers` and `GET /api/v1/suppliers/{id}` return company details, categories, latest rating and risk level. Notes, contacts, the responsible buyer, contracts and spend are never included. `GET /api/v1/categories` lists the supplier categories.
- **Adding and changing suppliers** (scope `suppliers:write`, with `suppliers:read`): `POST /api/v1/suppliers` adds a supplier and `PATCH /api/v1/suppliers/{id}` changes one, found by our id. Both answer with the supplier as `GET` shows it (a new one with `201` and its address in `Location`).
    - A system may set the name, supplier number, country, business ID, VAT number, address, website, email, phone, payment terms, currency, delivery term and place, and categories (`category_ids`). Status, archiving, risk, the responsible buyer and notes stay decisions made by people in the app: a request that sends any of them, or any other unknown field, is refused (`422`), never half done.
    - Fields are checked exactly as in the supplier form. New suppliers start **active** (a system adds suppliers the company already deals with) with no responsible buyer.
    - A change sends only the fields that change; `null` empties a field that may be empty; leaving out `category_ids` keeps the categories, `[]` takes them all away. An archived supplier can't be changed until someone restores it in the app (`409`).
    - Every change is in the audit log under the API client's name. A change of categories alone also counts as a change for `updated_since`.
    - Only the fields sent are checked (with the business ID when the country changes), so an old value that today's rules wouldn't take doesn't block other changes. A number taken by another request in the same moment gets the same `422` as any taken number.
    - Sending the same new supplier twice (for example after a timeout) adds it twice unless it carries a supplier number, which must be unique in the company, so a system should always send its own number.
- **Ratings** (scope `ratings:read`), every rating of the company (everyone in the company sees ratings in the app, so this is not restricted data):
    - `GET /api/v1/ratings` and `GET /api/v1/ratings/{id}` return the supplier (id, number, name, archived), the rating date, the overall score (1 to 5, the stored weighted average) and the score for each criterion. The comment written with a rating and who rated never leave the app; the API doesn't even read them.
    - `GET /api/v1/rating-criteria` lists every criterion with its weight, retired ones included, because old ratings still have scores for them.
- **Certificates** (scope `certificates:read`), every certificate of the company:
    - `GET /api/v1/certificates` and `GET /api/v1/certificates/{id}` return the supplier (id, number, name, archived), type, certificate number, issue and expiry dates, the status the app shows (expired before today, expiring soon within 30 days, else valid; no expiry date means valid), and whether a file is attached with its name, size and type. The file itself, where it is stored and the reminders never leave the app.
    - `GET /api/v1/certificate-types` lists the types and whether each is required.
    - `GET /api/v1/missing-certificates` lists the suppliers the supplier dashboard warns about (active, not archived, without a valid certificate of a required type), each with the ids of the types it misses.
- **Adding and changing certificates** (scope `certificates:write`, with `certificates:read`): `POST /api/v1/certificates` adds one to a supplier (`supplier_id`, `certificate_type_id`, and if known `reference`, `issued_on`, `expires_on`; `201` with its address in `Location`), and `PATCH /api/v1/certificates/{id}` changes the type, number and dates. Both answer with the certificate as `GET` shows it.
    - The fields are checked as in the certificate form. A date sent alone is checked against the other one as stored, and a date sent back as `GET` gave it is never refused. Files, reminders, moving a certificate to another supplier and deleting stay in the app.
    - A new certificate with an expiry date gets the reminders the app's form starts with (60 and 14 days before). A change keeps the reminders a certificate has and moves them with its expiry date. Without an expiry date there are no reminders: emptying it removes them, and a date set later through the API gets none, so someone adds them in the app.
    - Sending the same new certificate twice (for example after a timeout) is refused (`422` on `reference`) when it has a certificate number: same supplier, type, number and expiry date. Without a number it is added twice, so a system should always send the number. The app's form refuses it in the same way, also when a person and a system add it at the same moment.
- **Contracts** (scope `contracts:read`), restricted data, every contract of the company:
    - `GET /api/v1/contracts` and `GET /api/v1/contracts/{id}` return the supplier (id, number, name, archived), title, number, type, status, start and end dates, automatic renewal, renewal term, notice period, the last day to act (`action_by`) and its health (`draft`, `active`, `action_soon`, `expired`, `terminated`, as on the contract page).
    - Money never leaves the app: no value, currency or value period. Neither do notes, the owner, files, comments or reminders; the API doesn't even read those columns.
    - `GET /api/v1/contract-types` lists the contract types.
- **Spend** (scope `spend:read`), restricted data: `GET /api/v1/spend` returns one amount per supplier per year with its currency and the supplier (id, number, name, archived). Amounts come as exact decimal strings (`"125000.00"`), never as numbers, so no system rounds money.
- **Setting spend** (scope `spend:write`, with `spend:read`), restricted data: `PUT /api/v1/suppliers/{id}/spend/{year}` with `amount` and `currency_code` sets the supplier's amount for that year, from 2000 to this year (another four-digit year answers `422`, anything else `404`). It adds the year (`201`) or replaces its amount (`200`), so sending it twice is harmless. Send the amount as text with a decimal point and at most two decimals (`"1234.56"`): it is stored exactly. A JSON number is taken too, but JSON itself rounds one with more digits than a computer's number holds (about 15) before the app sees it. Commas and signs are refused. Spend is deleted only in the app.
- **Certificates and spend of an archived supplier** can't be changed until someone restores it in the app (`409`). Changes count as in the app: they are in the audit log under the API client's name, and a certificate can change the supplier's risk, and with it the risk of packages that chose the supplier. Sending what is already saved changes nothing.
- **Projects** (scope `projects:read`), only those picked for the client:
    - `GET /api/v1/projects` and `GET /api/v1/projects/{id}` return code, name, description, risk warning days, milestones and categories.
    - `GET /api/v1/projects/{id}/packages` and `GET /api/v1/projects/{id}/packages/{packageId}` return each package's work data: number, its reference in another system (`external_reference`), title, description, category, status, purchase type, quantity and unit, its milestone dates with the expected, due and latest dates the app works out, the need date, float, overdue, risk level and reasons, whether it is flagged and whether it is finished. Cancelled and closed packages are included.
    - People (owner, buyer, who flagged), notes and the reason text of a risk flag are never included, and neither is the chosen supplier: that is in **Suppliers on packages** below, which also needs `suppliers:read`. Risk reasons can still say that a package has no active owner or buyer (`no_owner`, `owner_deactivated`, …) or that its chosen supplier is at risk, without naming anyone.
    - Dates and risk follow the same rules as the app's own pages, worked out for the UTC day the answer gives as `as_of`. Every package request works out the whole project, because sub-packages roll up (about 0.3 s for a project of 3,000 packages).
    - Anything the client may not read (a project not picked, another company's, a package of another project) answers 404, the same as an id that doesn't exist.
- **Adding and changing packages** (scope `projects:write`, with `projects:read`), only in the picked projects. A client that already had **Write projects** can add packages too. Each answers with the package as `GET` shows it:
    - `POST /api/v1/projects/{id}/packages` adds a package, or a sub-package with `parent_id`, and the app gives it its number. `title` and `external_reference` (the package's number in the other system) are required; the other fields are those `PATCH` changes. A sub-package gets its parent's category unless `category_id` is sent, and a top-level package needs one when the project's numbers show it. Nothing is added below a finished package (`409`).
    - Package numbers are never reused, so a package must not be added twice by mistake. That is why the reference is required and unique in the project: a system that got no answer sends the same request again, and if the first one went through, the second is refused (`422`). `GET /api/v1/projects/{id}/packages?external_reference=...` then finds the package. The reference is in the audit log but not on the app's pages.
    - `PATCH /api/v1/projects/{id}/packages/{packageId}` changes the title, description, category (`category_id`), status, purchase type, quantity, unit and `external_reference`. Only the fields sent change and are checked; `null` empties a field that may be empty. The package number never changes, also when the category does.
    - `PATCH /api/v1/projects/{id}/packages/{packageId}/milestones` changes forecast and actual dates and lead times, one row per milestone (`{"milestones": [{"milestone_id": 31, "actual_date": "2027-01-12"}]}`). Milestones and fields left out keep their values. A planned date that is missing can be filled in, but one that is set is the original plan: only project managers and admins move it, in the app.
    - `PATCH /api/v1/projects/{id}/packages` changes up to 100 packages in one request: `{"packages": [{"id": 1201, "status": "ordered", "milestones": [{"milestone_id": 31, "actual_date": "2027-01-12"}]}]}`. Each row takes the fields and `milestones` of the two addresses above, with the same rules and messages. It is all or nothing: one wrong row and nothing is saved, and the errors name the row (`packages.3.title`). If some of the packages are finished, the `409` names their ids, so the system can leave them out. At most 300 rows of `milestones` in all packages together, because each takes about 5 ms to check and save: a full request takes about 2 seconds. A reference can't move from one package to another in one request.
    - Owner, buyer, notes, risk flags, and closing or cancelling a package stay decisions made by people: a request that sends any of them is refused (`422`), never half done.
    - A finished package (closed or cancelled, itself or a package above it) can't be changed until someone opens it again in the app (`409`).
    - A change that really changes something is in the audit log under the API client's name, counts as a change of the package (`updated_at`), and is checked for risk like a save in the app; nobody is left out of the notifications, as nobody in the app made it. Someone with an older edit form open is asked to reload instead of saving over it.
- **Suppliers on packages** (scopes `projects:read` and `suppliers:read`, because the answer names suppliers; a client that already had both reads them too, and the "Read projects" text in the dialog says so): `GET /api/v1/projects/{id}/package-suppliers` lists which suppliers were asked for a quote on each package of a picked project, and their status (`asked`, `offer_received`, `declined`, `chosen`). Suppliers archived or blocked since, and cancelled and closed packages, are included, as on the package page. The note written about a supplier on a package is never sent.
- **Changing suppliers on packages** (scopes `projects:read`, `projects:write` and `suppliers:read`), for example from a tendering tool, only in the picked projects. A client that already had these three scopes can do this too. Both answer with the entry as the list above shows it:
    - `POST /api/v1/projects/{id}/package-suppliers` adds a supplier (`supplier_id`) to a package (`package_id`), with the status `asked` unless another is sent. As in the app, an archived or blocked supplier can't be added, and a supplier is on a package only once (`422`), so sending the same request again after a timeout is safe.
    - `PATCH /api/v1/projects/{id}/package-suppliers/{entryId}` changes the `status`. Every status is allowed, `chosen` too: it moves the supplier chosen before back to `offer_received`. A supplier archived or blocked since can't become the chosen one.
    - The note stays in the app: a request that sends it is refused, and a change keeps the note people wrote. Only people take a supplier off a package. A finished package answers `409`, as above.
    - A real change is in the audit log under the API client's name, and the package's risk is checked when the chosen supplier changes.
- **Paging and filters:** results come 100 at a time (`per_page`, up to 200). Pass the returned `next_cursor` as `cursor` for the next page. Filters: suppliers by `status`, `updated_since` (changes to the supplier's own details) and `include_archived=true`; certificates by `supplier_id`, `certificate_type_id`, `status`, `expires_before`, `updated_since` and `include_archived`; contracts by `supplier_id`, `contract_type_id`, `status`, `action_by_before`, `updated_since` and `include_archived`; ratings by `supplier_id`, `rated_since` (ratings dated on or after that day), `updated_since` and `include_archived`; spend by `supplier_id`, `year`, `updated_since` and `include_archived`; package suppliers by `package_id`, `supplier_id`, `status` and `updated_since`; missing certificates by `certificate_type_id`; packages by `status`, `external_reference` (the exact reference), `category_id`, `overdue`, `at_risk` and `updated_since`. `overdue=true` and `at_risk=true` find the packages the project dashboard counts as overdue, and as amber or red; `false` finds the others. An empty `external_reference`, `category_id`, `overdue` or `at_risk` is refused (`422`), so a system that leaves the value out by mistake doesn't get every package. An empty `status` or `updated_since` counts as not sent. Certificates, contracts, ratings and spend of archived suppliers are left out unless `include_archived=true`. Plain dates are `YYYY-MM-DD`; `updated_since` is a moment with its offset (`2026-11-01T10:00:00+02:00`).
- **Syncing:** `updated_since` sees only changes to a record's own row. A certificate's status and a contract's health follow the date, a supplier's name and archiving show up in every record that names it, changing a criterion's weight recalculates every rating's overall score, and deleted records (a supplier taken off a package, removed spend) simply disappear, all without that. A package counts as changed when its own fields or typed-in milestone dates change; its risk, overdue and worked-out dates also change as days pass or through other packages, without the package changing. So a system that syncs with `updated_since` should also read the whole list now and then. A change gets its time when it is saved, but others see it only when the whole request is done, for a large one a second or two later. So ask for changes from a minute before the previous read started; getting a record twice does no harm.
- **API description:** the whole API is described in OpenAPI 3.1 at [`resources/api/openapi.yaml`](resources/api/openapi.yaml): the token endpoint, every endpoint and filter, each field and whether it can be null, and the error answers. Load it into an API tool or a code generator. `ApiDescriptionTest` sends real requests to every endpoint and checks the answers against it field by field, so a change to the API fails until the description changes with it.
- **Asking for a scope** when getting a token is optional; without it the token gets every scope the client has. Asking for one the client wasn't given still gives a token, without that scope, so its calls answer 403.
- **Never logged:** what a system sends in a request body is not written to the API log or to error reports. Fields go only in the JSON body: a write with anything in its address is refused, and the log keeps only the names of what was there. A list's filters are logged with their values when they are ids, numbers, dates or fixed choices; of a free-text filter (`external_reference`), and of every filter when the call was refused, only the name is kept.
- **Servers only:** web pages on other sites cannot call the API from a browser (CORS is off), and a login session never counts as API access.
- **Limits and records:** each client may make 120 requests a minute, of which at most 30 to the package endpoints (reading, adding and changing together), because each of those works out the whole project. An address that fails to get a token 10 times is blocked for 15 minutes. Every call under `/api/v1` is logged with the client, address and result in `storage/logs/api-*.log`, kept for 90 days, and so is every request for a token. That includes refused calls: without a valid token, without the scope, from a suspended company, over the limit, or to an address that doesn't exist. Without a valid token, or when the address or the text itself is wrong, no client can be named. So that nobody fills the disk, at most 60 such calls and token requests over their limit a minute are logged per visitor address, and at most 60 per client when it is over its limit or its company is suspended. Not logged are calls during maintenance and those too large to accept. The scope is checked before the record is looked up, so a client without it gets the same `403` whether the record exists or not.

```bash
curl -u "$CLIENT_ID:$CLIENT_SECRET" -d grant_type=client_credentials https://hyperspace.example.com/api/oauth/token
curl -H "Authorization: Bearer $ACCESS_TOKEN" "https://hyperspace.example.com/api/v1/suppliers?status=active"
```

On a server, create the signing keys once with `artisan passport:keys`, or put them in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. Keep the same keys across deployments; new keys log every system out (they simply fetch a new token).

## Projects

The project procurement register plans and tracks the items each project buys. Each purchasable item is a **package**. Projects live at `/{company}/projects`; the project dashboard at `/{company}/projects/dashboard`.

### Roles in a project

A company admin can do everything in every project of the company, and is the only one who creates projects and changes the company's risk warning defaults. Everyone else gets their rights from their role in each project, whatever their company role, so a person can lead one project and only look at another. People see only the projects they belong to; other projects don't show up anywhere, and their addresses (the project, its packages, anything in it) answer "not found", the same as an address no project has, so nobody can count or guess the company's projects. A member whose role doesn't allow something gets "no access" instead, as they know the project.

| Project role    | Can do                                                                   |
| --------------- | ------------------------------------------------------------------------ |
| Project manager | Runs the project: details, risk warnings, numbering, categories, members |
| Buyer           | Adds packages and edits every package in the project                     |
| Package owner   | Edits the packages they own, but can't hand them to someone else         |
| Viewer          | Looks at everything in the project but changes nothing                   |

Project managers can also add and edit every package. Only active members of the company (joined, with an active membership and account) can be chosen as project manager, project member, package owner or buyer. A package's owner must be a project manager, buyer or package owner in that project, and its responsible buyer a project manager or buyer. Removing someone from a project also removes them as owner or buyer of its packages. Each new project gets a project manager straight away, and a project can never lose its last project manager. Project codes are unique within a company, ignoring case; another company may use the same code. So a project manager who tries a code that a project hidden from them already uses learns that the code is taken, but nothing else about that project.

On the projects list, "Your role" shows a company admin as "Admin", with their role in that project in brackets when they have one. Sorting by it follows what the column shows: plain "Admin" comes before "Admin (Buyer)", and descending is the exact reverse.

Colleagues see each other's work email in projects: a project manager adding people sees the name and email of every active member of the company, and project members see each other's on the Members tab. Only members of the same company are ever shown.

### Risk warnings

Company admins set the default **risk warnings** (Administration → Project risk warnings): a package turns amber or red when its spare time (days between expected delivery and the date it is needed) drops below these numbers. A new project gets a copy of them, and its project manager can change the project's own copy. Changing the defaults later doesn't change existing projects.

### Packages

Each project's **Packages** tab shows all its packages as a tree that can be folded and searched, and filtered by status, category, risk level (amber or red, amber only, red only) and what needs attention (overdue, due within 14 days, missing owner or buyer, no need date, flagged by hand). The filters are kept in the page address, such as `/acme/projects/9/packages?risk=red`, so a filtered list can be bookmarked, shared and reloaded. Changing a filter updates the address without asking the server and without adding a Back step.

- **Quick adding:** type a title, pick a category and press Enter. The package gets the next number straight away, and the form stays open for the next one. The other details (status, purchase type, quantity, owner, buyer, description, notes) are filled in later on the package's edit page.
- **Sub-packages** can be divided again without limit. A sub-package gets its parent's category unless another one, or none, is chosen.
- A top-level package needs a category when category codes are part of the project's numbers.
- Packages are never deleted, so their numbers stay unique; set the status to **Cancelled** instead. A category that packages use can't be removed.
- The list opens in two steps. The header, the add form and the filters arrive at once; the whole tree follows in a second request straight after (an Inertia _deferred prop_), with grey placeholder rows holding its place so nothing jumps. Once loaded, folding, searching and filtering need no server round trip, and the query count doesn't grow with the number of packages. Adding a package from the list reloads only the tree, so the table and an open add form stay on screen.
- The browser draws only the rows on screen and a few around them, so a list of thousands of packages opens and scrolls quickly. The browser's own find (Ctrl+F) therefore finds only drawn rows; the list's search box finds every package.

For trying lists with realistic amounts of data, `./vendor/bin/sail artisan db:seed --class=DemoProjectSeeder` adds a made-up project with about 3,000 packages, most with milestone dates so some are late and some have time to spare (it takes a couple of minutes, and refuses to run in production).

### Milestones and lead times

**Milestone list.** Each project has its own list of milestones: the steps every package goes through. New projects start with Specification ready, Request for quotation sent, Offers received, Order placed, Delivered from supplier, Required on site and Installed / commissioned. Admins and the project's managers change the list on the project's **Milestones** tab: add (at the end, at most 30), rename (names are unique in the project, ignoring case), move up or down, and remove.

- One milestone is the **need date**: when the project needs the package ("Required on site" at the start). To change it, make another milestone the need date; the need date itself can't be removed.
- Removing a milestone also removes every package's dates and lead time for it. The tab shows how many packages have dates for each milestone, and the confirmation says how many will lose them.
- A lead time is the number of days from the previous milestone, so moving a milestone changes what existing lead times mean.

**A package's dates.** For every milestone a package has a planned, forecast and actual date and a lead time in calendar days. **Edit dates** on the package page changes them.

- Anyone who may edit the package can change forecasts, actual dates and lead times, and can fill in an empty planned date. Once a planned date is set, only a project manager or admin can change or clear it, so the original plan stays visible.
- Actual dates can't be in the future. "Today" is today where the date is furthest ahead (UTC+14), because the app doesn't know each person's time zone.
- Dates must be between the years 2000 and 2100, and lead times between 0 and 3,650 days.

**What the app works out:**

- **Expected date** of each milestone: the actual date if it has happened, else the forecast, else the previous milestone's expected date plus the lead time, else the planned date. A milestone that hasn't happened is never expected before today: once its date has passed, it moves forward with each day until someone marks it done, so the float shrinks daily. So a late order pushes every later milestone back.
- **Due date:** the forecast, else the planned date: the date someone committed to. A milestone is overdue once its due date has passed without an actual date, and due soon, the date reminders and your next actions count from it too. The expected date is only an estimate, so a package ahead of plan is never overdue, and a milestone with only a lead time is never due. To move the date a milestone is due, change its forecast.
- **Latest date:** counting back from the need date with the lead times, the last day each earlier milestone can happen without making the package late. A missing lead time leaves the earlier latest dates unknown instead of guessing zero days.
- **Float:** the days between the expected need date and the need date. "12 days to spare", or "5 days late" when it is below zero.
- **Sub-packages:** a package isn't ready until its sub-packages are, so a parent also shows the latest expected date among itself and all its sub-packages, and the float that gives. Closed and cancelled sub-packages, and everything below them, are left out.

**Timeline.** Above the dates table, the package page draws its milestones on one line: a hollow ring for the planned date, a dot for the expected date and a green check for an actual date. A curve joins planned and expected when a milestone is later than planned, coloured like the package's risk (grey once the milestone is done). A dashed line marks today (UTC, as the risk rules count) and a blue line the need date. Hovering a milestone shows its dates, and screen readers hear every milestone with its dates. An overdue milestone's dot is red and sits on today's line, and hovering or a screen reader names the date it was due. A package without dates shows no timeline.

The package list shows each package's **next milestone** (the first one without an actual date) with its expected date, the need date, the expected need date including sub-packages, and the float ("−5 d" in red when late). The rules live in one place only, `app/Modules/Ppr/Scheduling/PackageSchedule.php`; pages and lists only show its results.

### Risk levels

Each package is **red**, **amber** or not at risk. The level is worked out every time a page asks, never stored, so it always matches the dates. It is the worst of these reasons:

| Reason                                                                                        | Level |
| --------------------------------------------------------------------------------------------- | ----- |
| Flagged as high risk by hand, with a reason                                                   | Red   |
| Overdue: a milestone without an actual date has passed its due date (UTC)                     | Red   |
| Float (counting sub-packages, as the list shows it) below the project's red warning           | Red   |
| Float below the project's amber warning                                                       | Amber |
| No planned need date, so the float can't be judged                                            | Amber |
| No package owner or responsible buyer, or theirs is no longer an active member of the company | Amber |
| The chosen supplier is high risk (blocked included) or archived (see below)                   | Amber |

- "Below" means the number itself is still fine: with amber at 7 days, 7 days to spare is not at risk and 6 is amber. A package with only a planned need date is expected exactly then, so it has no days to spare and is amber under the company defaults (amber below 7 days, red below 0).
- Closed and cancelled packages are never at risk, and neither is any package below one, at any depth: it counts as finished, gets no date reminders and keeps its own status. Its page explains why.
- Only the float rolls up from sub-packages. A sub-package's overdue milestone or missing buyer makes the sub-package amber or red, not its parent.
- Anyone who may edit a package can flag it as high risk on its page (reason up to 500 characters), change the reason and clear the flag. The page shows who flagged it and when.

The package list has a **Risk** column (hover or a screen reader gives the reasons) and filters for the risk level and its reasons. The rules live in one place only, `app/Modules/Ppr/Risk/PackageRisk.php`; `App\Modules\Ppr\Risk\ProjectRisks::for($project)` works out every package of a project with three queries.

### Suppliers on a package

A package lists the suppliers asked for a quote, from the company's supplier register. Each has a status (**Asked for a quote**, **Offer received**, **Declined** or **Chosen**) and an optional note of up to 500 characters. Prices aren't kept here: money belongs in contracts, which viewers can't see.

- At most one supplier is chosen: the one the package is bought from. Choosing another moves the previous one back to "Offer received".
- Only suppliers that are neither archived nor blocked can be added or chosen. One archived or blocked later stays on the list, marked, and can still be removed.
- Everyone who can see the package sees its suppliers; everyone who may edit the package manages them. To add one, search the company's suppliers by name or number; the page asks the server for at most 20 matches and never loads them all.
- A supplier's own page lists the packages it is on, but only in projects the person can see (admins see all), at most 100, with the total.

**The chosen supplier and package risk.** A package whose chosen supplier is high risk (blocked included, overrides respected) or archived is amber: "The chosen supplier is high risk or archived". Dates still decide red. Supplier risk is worked out live (`Supplier::withRiskLevel()`), so nothing is stored. Any save that can change a supplier's risk (its status, archiving, the risk override, ratings, rating weights, certificates and required certificate types) checks the projects whose packages chose it, and their project managers and package owners get the usual "risk level changed" notification, except the person who made the change. Certificates that expire with time are caught by the daily check at 04:00.

This lives in its own module, `app/Modules/Sourcing`, because it joins the two others. The projects module offers a hook for risk reasons other modules know about (`App\Modules\Ppr\Risk\OutsideRiskReasons`); each is one more column of the query that reads the packages, so lists still need one query.

### Dashboard and project overview

The **Project dashboard** is personal; the Home page shows its start. It covers only the projects you are a member of, admins included; an admin who belongs to no project gets a link to the Projects page.

- **My next actions:** milestones of the open packages you own or buy that are overdue, or due within your notification period (Settings → Notifications). It is the same rule as your date reminders; with 0 days, only overdue dates show. The most overdue come first. Up to 50 are listed, with the total.
- **My projects:** one row per project with its red, amber, overdue and due-soon packages, plus missing owner or buyer, no need date and flagged.

Each project's **Overview** tab shows how many packages are open and the same seven numbers, a count per status, and two charts:

- **Open packages by category:** one bar per category, split into red, amber and no risk. The red and amber parts open those packages, except in the "No category" bar: the package list can't filter for packages without a category.
- **Milestones due per week:** milestones not done yet, by due date, for this week and the 11 after it, labelled with each week's Monday. Overdue milestones are in the Overdue number instead.

Every tile and status count above zero opens the package list filtered to exactly the packages it counts, and a browser test checks this. The open-packages total and the weekly milestone counts aren't links. The tiles mean:

| Number                 | Packages it counts                                                   |
| ---------------------- | -------------------------------------------------------------------- |
| Red, amber             | Their risk level                                                     |
| Overdue                | A milestone not done has passed its due date                         |
| Due soon               | Open, and a milestone not done is due within 14 days, today included |
| Missing owner or buyer | No owner or buyer, or one no longer active                           |
| No need date           | The need-date milestone has no planned date                          |
| Flagged                | Flagged as high risk by hand                                         |

The numbers are worked out live on each visit by `app/Modules/Ppr/Dashboard/ProjectAttention.php`, the only place they are defined, and arrive just after the page with grey placeholders meanwhile. It takes a fixed number of queries per project, however many packages it has: about 0.2–0.3 s for a project of 2,600 packages. The list filter each number opens is in `resources/js/lib/ppr/packageFilters.ts`.

### Package numbers

Each project has its own numbering, set by its project manager on the project's **Numbering** page:

- A number is built from up to four parts, in this order: an optional **prefix**, the **project code**, the **category code** and a **running number**. The prefix, project code and category code can each be left out.
- The parts are joined with one **separator** (hyphen, dot, slash, underscore or none). The running number is padded with zeros to the chosen number of digits and starts at the chosen first number.
- Sub-packages add their own number after a separator, which can't be "none": `P100-ELE-0007.01`, and its own sub-package `P100-ELE-0007.01.01`. A sub-package's number always follows its parent's, whatever its own category.
- The running number counts across the whole project, not per category, so every number is unique.
- Numbers are never reused. Changing the numbering, a code or a package's category only affects packages added afterwards; existing numbers never change. Lowering the first number doesn't reuse numbers already given.
- Each package also stores its place in the tree as a list of numbers (`number_path`, for example `{7,1,1}`). The list is sorted by it, so `.100` comes after `.99`, and a unique index makes duplicate numbers impossible even when two people add packages at the same moment.
- Categories (for example `ELE Electrical`) belong to one project. Project and category codes use only letters and digits, so they can never be mistaken for a separator.

The rules live in `app/Modules/Ppr/Numbering/PackageNumberFormat.php`. The numbering page shows a live preview made by `resources/js/lib/ppr/packageNumber.ts`, and a browser test checks that both give the same result.

### Notifications

Notifications cover both modules. The bell at the top of every page shows how many unread notifications a person has in the company and opens the **Notifications** page, newest first. Opening a notification marks it as read and goes to its package, supplier or contract; **Mark as read** and **Mark all as read** do the same without leaving the page. Back and Forward show the notifications page and the bell as they are now: the page asks the server again for its list, and other pages take the newest count the app has seen.

| Notification          | Who gets it                                                                                                      |
| --------------------- | ---------------------------------------------------------------------------------------------------------------- |
| You were assigned     | The person who becomes a package's owner or responsible buyer, unless they made the change themselves            |
| Date coming up        | The package's owner and buyer, when a milestone's due date is within their own notification period               |
| Date overdue          | The package's owner and buyer, the day after a milestone's due date has passed without an actual date            |
| Risk level changed    | The project's managers and the package owner, when the package's level changes either way, unless they caused it |
| Risk changes summary  | Instead of the above, when one check would send a person more than 10 of them                                    |
| Certificate expiring  | A supplier's responsible buyer, on the certificate's reminder days                                               |
| Contract needs action | The contract owner, else the supplier's responsible buyer, on the contract's reminder days; never with prices    |

- **Email:** on **Settings → Notifications** each person chooses **Daily summary** (the default) or **Off**. The summary is one email per person and company each morning at 06:30 UTC, after the reminders. It lists that company's unread notifications that arrived since the last summary (newest first, at most 20, then "and N more"), and its links lead into the company. Turning email on later never sends old notifications. Run it by hand with `sail artisan notifications:send-summaries`.
- Certificate and contract reminders addressed to a person arrive only this way, no longer as separate emails. When no person qualifies, the company's reminder email gets them by email as before.
- Contract reminders are shown only while the person may see contract details (buyers and admins).

- Each person sets on **Settings → Notifications** how many days ahead they want to hear about their packages' coming dates: 0 to 90, 7 at first, and 0 turns these reminders off. Overdue dates are still reported.
- **Risk changes** are noticed by a background check of the whole project, which runs right after every save that can change a package's risk (a package, its dates or risk flag, the risk warnings, the milestone list, a member's role, deactivating someone) and once a day for what time changes. The app remembers the level people were last told about (`packages.notified_risk_level`). The first check of a package, for example a new one, only stores its level, so nobody gets a flood of notifications.
- **Many changes at once:** when one check would send a person more than 10 risk-change notifications, they get one summary instead: how many packages in the project changed level, and how many became red, amber and not at risk. Opening it goes to the project's package list. Exactly 10 still arrive one by one.
- **Who caused it:** a save of one package (adding it, its details, dates or risk flag) leaves the person who saved out of the notifications for that package and the packages above and below it. Another package's change found by the same check, such as a date that passed overnight, is still told to them. A save that changes the whole project (risk warnings, the milestone list, a member's role, deactivating or reactivating someone) leaves them out of all of it. The daily check leaves nobody out.
- When overdue started counting from the due date, the release cleared `notified_risk_level`, so the first check after it only stored the new levels and recorded overdue dates as reminded without telling anyone. Coming dates people had already been reminded of were recorded again under their due dates, so only a coming date nobody had heard about arrives. To release such a change safely: stop the `queue` and `scheduler` containers, migrate, then start them, so no worker still running the old code makes that first check.
- **Date reminders** are sent by the daily check only, at 04:00 UTC (early morning in Finland), so nobody is reminded of a date they have just typed. "Today" is the UTC date. Finished packages (closed or cancelled, or below one), milestones with an actual date and milestones without a due date get none. Each reminder is sent once per person, package, milestone, kind and due date (`sent_reminders`); when the due date moves, the new date gets its own reminder. Dates that are already overdue when a package is first checked are recorded as reminded without telling anyone: the red risk badge already shows them.
- The daily check is `sail artisan packages:check-risks`, run by the `scheduler` container. It queues one job per project (`App\Modules\Ppr\Jobs\CheckProjectRisks`), which takes the same number of queries however many packages the project has.
- Only active people get notifications, and only about projects they can see. Someone who leaves a project no longer sees its notifications, and they don't count in the bell; admins see all of theirs.
- Notifications are private: nobody else, not even an admin, can open or mark someone's notifications.
- They are sent in the background by the `queue` container.
- **Companies:** notifications belong to the company of their project and are seen and counted only inside it. Opening or marking another company's notification answers "not found". The reminder period (Settings → Notifications) belongs to the person and is the same in every company.
- For developers: notifications live in Core (`App\Models\Notification`). Each module registers its kinds in `App\Notifications\NotificationKinds`: which stored types are its own, who may still see them (SQL), what they say (`NotificationMessage`, translated on the server and shared by the page and the email) and where opening one leads. A kind no module registers is never shown. Project kinds extend `PackageNotification` (about one package) or `ProjectNotification` (about the whole project), implement `message()`, and are listed in `ProjectNotificationKinds`.

## Audit log

The audit log records who changed which of the company's records, when, and from what to what. It is for the company's own people. The [security event log](docs/monitoring.md) for whoever runs the service is a separate thing.

- **Who did it:** a member, named as the company knows them (former members keep the name they had). _Platform_ means the people who run the service acting on the company, never named. _API: ERP integration_ means another system changed it through the API, named by its API client (revoked clients keep their name); the person filter never counts these. _System_ means automatic work, such as renewing a contract.
- **Where to read it:**
    - **Administration → Audit log** shows company admins every change. Filter by person, kind of record and dates (a day starts at the reader's own midnight). The log and the History pages are never counted (they only grow), so they page with Newer/Older.
    - **Suppliers:** every supplier has a **History** page, open to everyone who may see the supplier, archived ones too. It covers the supplier and its contacts, certificates, contracts, documents, comments, ratings and spend. Viewers don't see changes to contracts (including their documents and comments) or spend.
    - **Contracts:** each contract has its own History page, for buyers and admins.
    - **Packages:** everyone in a project can open a package's **History**, which covers its details, dates, risk flag and the suppliers on it.
    - **Projects:** project managers and admins also get the project's **History** tab, with every change in the project.
    - **Suppliers on packages:** changes to a supplier on a package also show on that supplier's History, but only to people who can see the project.
    - **Admin-only changes:** changes to members, invitations, API clients, the company, categories, certificate and contract types, rating criteria and settings appear only in the admins' audit log.
- **Old and new values** are kept for each changed field. Some things are recorded only as "changed", never their content:
    - personal data: a contact's name, job title, email and phone; a supplier's email, phone and address (a sole trader's address can be their home);
    - free text: notes, descriptions, comments and the reasons for risk levels and flags.

    People's names are never stored with an entry; they are shown as the company knows them today. A deleted contact therefore has no name in its history. Supplier names and the file names of documents and certificates are kept with their entries for good, so a deleted record's history still reads.

- **Never recorded:** secrets (invitation links, API client secrets) and values the app works out by itself (rating scores, risk, the last day to act on a contract).
- **Grouped entries:**
    - An import records each supplier and contact it adds, plus one entry for the import as a whole.
    - Deleting a contract records each of its documents and comments as deleted too. The contract's old entries then lead to the supplier's page.
    - A declined invitation is recorded as done by "Invited person", without any name. A withdrawn one reads "Invitation withdrawn", done by the admin who withdrew it (or "Platform"), and is named as the inviter typed it, as the Users list named it. Entries written before this was added keep "System" and "Deactivated".
    - A demo company's made-up data is not recorded.
- **Kept for good.** Entries are never changed or deleted: the database refuses it, whoever asks. They stay as long as the company exists.
- For developers:
    - **Recording.** The audit log lives in `app/Audit`. A model records its saves with the `Audited` trait and a static `auditDefinition()`, which lists the fields it records and how each reads (`private()` for personal data and free text, `ignore()` for the rest).
    - **Changes without model events.** Query-builder updates and inserts, pivot syncs and imports fire no model events, so they record through `AuditLog::record()` / `recordMany()`.
    - **Who may see what.** Each module registers its kinds in `AuditKinds` with a SQL rule for who may see them, the same rule as the record's own page. Entries are read only through `AuditEntry::visibleTo()`.
    - **Coverage.** `AuditCoverageTest` fails when a company table, or a column of a recorded model, is neither recorded nor left out with a reason, and when a field named like a secret (a token, key, password or hash) would keep its value.

## Page loading

Procurement Hyperspace is a single-page app, so a click never reloads the whole page. These cues show that the next page is on its way:

- **Loading on hover.** Links in the sidebar, the project tabs and the settings menu load their page while the pointer rests on them (Inertia _prefetch_), so a click usually shows the page at once. A page loaded this way is kept for 10 seconds, and every save (any form that posts, changes or deletes) forgets all of them, so they never show data from before the save. The server checks permissions on these requests exactly as for a click. Only pages whose opening changes nothing are loaded this way: the Security settings page (it may ask for the password again), notifications (opening one marks it read) and the company switcher (opening a company records it as the last one used) are excluded; set `prefetch: false` on a nav item for any such page.
- **Instant highlight.** The clicked menu item or tab is highlighted the moment it is clicked. If the page takes longer than a quarter of a second, a small spinner appears next to it.
- **Slow pages.** After a quarter of a second, a 3 px bar in the app's main colour runs along the top, and the current page fades to 60 %, can't be clicked or tabbed into, and is marked busy for screen readers until the new page arrives. Faster pages show none of this, so quick clicks never flicker.
- **New pages fade in** over 150 ms; search filters, page numbers and parts that load later don't replay it. With "reduce motion" turned on in the system settings there is no fading; the page still dims, but instantly.

- **On a phone** the menu closes when a page is chosen, and keyboard focus moves to the page.

`resources/js/composables/useNavigationState.ts` alone decides what counts as a page change and when it is slow.

## List tables

Every list (suppliers, projects, packages, company users, platform companies, and the contracts, certificates and members tables on detail pages) is one shared table in the style of shadcn-vue's data table.

- **Sorting.** Click a column heading to sort by it; click again for the other direction. Lists that come from the server a page at a time (suppliers, projects, company users, platform companies) are sorted by the database, so the order covers every page, not just the rows on screen. The order is kept in the page address (`?sort=name&direction=desc`), so it survives a reload, the Back button and paging, and can be shared as a link. Small tables that are loaded whole (project members, a supplier's contracts and certificates) and the package tree sort in the browser; the package tree sorts the packages under each parent and keeps the tree.
- **Loading.** When one of those server lists takes longer than a quarter of a second to answer a new search, filter, order or page, its rows give way to grey placeholder rows of the same height until the new rows arrive, and for a new order the heading's arrow becomes a spinner. Faster answers show none of this, so typing in a search box never flickers; the page itself never dims. The Previous and Next links wait for the list: a click while it is loading does nothing, and while the placeholder rows show the links are greyed out (they stay in place for the keyboard), so a click can't load a page of the old results while the new ones are on their way.
- **What can be sorted.** In the server-sorted lists, plain values and counts. Values worked out after the query (a supplier's risk level, a member's status) can't be sorted by the database, so their headings aren't buttons. The package tree sorts in the browser, where its risk and dates are already worked out, so every column but the actions can be sorted there. The column the list is sorted by can't be hidden, so the order is always visible.
- **Wide tables.** A table wider than its box scrolls sideways inside it, and the edge with more content fades out, so it's clear there is more to the side. While a table scrolls, its box can be reached with Tab and scrolled with the arrow keys. Long names wrap rather than push columns out of view.
- **Actions.** A list leaves out its actions column when the person has nothing to do on any row (a project viewer's package list, say).
- **Choosing columns.** The **Columns** button opens a menu with a checkbox per column. The column with the row's link (the name, or a package's number and title) and the actions column always stay. The choice is saved per account the moment it is made, quietly in the background, and comes back on every device. The only thing stored is the column names (`user_table_settings`, one row per account and table), never any data from the table.

For developers: a list controller names its sortable columns in an allowlist mapping the page's column key to the SQL to order by, and reads the order with `ListFilters::sort()`; a key that isn't in the list means the default order. Hidden columns come from `App\Tables\ColumnSettings` and are saved through `PUT /settings/tables/{table}`. The Vue side is `resources/js/components/data-table` with the composables `useListReload` (every reload of a server list: search, filters, sorting and paging, and its loading state), `useServerSort`, `useClientSort` and `useColumnSettings`; the supplier list is the reference. A wide table, or a row of tabs, scrolls inside `HorizontalScroll` (also used by `DataTable` and the package tree) rather than a bare `overflow-x-auto`; its label must not repeat the name of the section around it. Free text shown on a details page (notes, descriptions, names) wraps long words (`wrap-break-word` with `min-w-0` in grids and flex rows), so a long link never runs out of its card.

## Forms

- **A form opened before a change.** The supplier form, the contract form, the package form and a package's dates form refuse a save when the record has changed since the form was opened: by someone else, in another tab, or by this form's own earlier save brought back with Back. Nothing is changed. The form says so and offers **Reload page**, which shows the latest version, so the change is made again on top of it instead of quietly writing old values over newer ones. A change the form doesn't show (a supplier's risk override, say, or a contract reminder being sent) doesn't stop it; a contract's reminder days are part of its form, so changing them does. A supplier archived after its form, or the form of one of its contracts, was opened gets its own message, and Reload page leads to the supplier, which offers Restore. Pressing Save again on a refused form gives the same message and puts focus back on Reload page.
- **Numbers.** Money and quantities can be typed with a decimal comma or a dot (12,5 or 12.5). Separators between thousands (1 234,56, 1.234,56, 1,234.56) are refused rather than guessed, with a message that says what a number there may look like. A quantity such as 2,125 or 2.125 could be a thousand or a number with three decimals, so it is refused with a question too, unless it is the quantity already saved; two buttons under the message ("Save as 2125", "Save as 2,125") save the meaning the person chooses without retyping. Fields for whole numbers (days, years, weights) refuse a comma instead of reading 2,5 as 25, and accept a leading zero: 07 is saved as 7. A refused number gets a message about what is actually wrong: separators between thousands, too many decimals, or not a number at all. Number fields are plain text fields, so the browser never changes what was typed; on phones they bring up a number keyboard, except the risk warning days, which can be negative and phone number keyboards have no minus sign.
- **Adding several in a row.** In quick add and Add milestone, Enter empties the box at once, so the next name can be typed straight away; the names are saved one at a time, in the order typed, each with the category chosen when Enter was pressed. A name the server refuses (a milestone name already used, say) comes back into the box with the reason, to be corrected, and the names after it are still added. If a save gets no answer at all, the names still waiting are listed under the box, as they may or may not have been added, and the next Enter sends them again. Each name added is confirmed in a line under the box (for example "Package PP3-ELE-0002 added."), not by a pop-up, so nothing covers the rows just added. The package page's Add supplier search keeps what is typed while a supplier is being added. A category removed in another tab is named as removed, and quick add drops it from its list.
- **Messages** name a field the way the form labels it (Amount, Renews for (months), Digits, Amber below), never an internal name, and say "whole number", not "integer". A reminder's message says which reminder ("Reminder 2 …"), and a message about one row of a table form names its row (a lead time's milestone on Edit dates), because on a phone the table scrolls sideways and the row's name can be out of view. Numbers in messages have thousands separators (3,650).

For developers: an edit form that saves a whole record sends `form_version` (`App\Forms\FormVersion`), a fingerprint of the values the form shows, worked out by the form's own class (`SupplierEditForm`, `ContractEditForm`, `PackageEditForm`, `PackageDatesForm`). The save locks the record, works the fingerprint out again and refuses a mismatch with a `form_version` error, which `OutdatedFormAlert.vue` shows. A field added to such a form goes into its class's `values()`; the `Outdated*FormTest` classes fail until it does. Decimal fields accept a comma through `AcceptsDecimalComma` in their form request (`App\Http\DecimalText`); whole-number fields call `acceptWholeNumbers()` and name themselves with `wholeNumberMessages()` (`App\Concerns\AcceptsWholeNumbers`). A field whose key isn't a plain word gets a label in the request's `attributes()` or a message; the `FormMessagesTest` classes check the wording (`Tests\Concerns\AssertsPlainFormMessages`), and `lang/en/validation.php` rewords the few framework messages that read badly everywhere; number fields are `type="text"` with `inputmode` (`NumberInputsTest`). Forms that add one name after another use `useAddQueue`.

## When something can't be done

The app answers in its own pages, never with Laravel's bare error page.

- **A change that is refused** (a record changed or removed in another tab, rights lost meanwhile, a page that expired, too many tries) goes back to the page it was sent from, with a message saying what happened; the page then shows what is there now. "Not found" and "not allowed" get the same words, so the message never tells whether a record exists. Back only ever leads to a page of this site.
- **A page that can't be shown** is an error page inside the app, with the menu for someone signed in, so they can carry on. An address the app doesn't know at all gets the simple page without the menu: it runs without a session, so the countless addresses bots try never start one. Someone who has just lost access to a company sees nothing of it. Once a browser tab gets a "not found" or "not allowed" answer for someone signed in (a page, a refused change or a suspended company), it forgets the pages it kept, so Back asks the server for each of them again. Until then, and in other tabs, Back can still show pages the person had already seen; the server never sends anything new. An expired page, too many tries and server faults don't, as they take away no access. Server faults get a simple page without any account data, as the database may be the cause.
- Every error page links to the source code, like every other page. JSON and API answers are unchanged.

For developers: all of this lives in `App\Http\Responses\ErrorAnswers`, the exception handler's one respond callback (there can be only one, so it also keeps redirects after a change at 303). The error page is `resources/js/pages/errors/Error.vue`.

## Languages

The interface is in English, built so that other languages can be added later without changing the code.

- Write every text in English and pass it through `__('Text')` in PHP (`trans_choice('One|Many', $n)` for counts), `$t('Text')` in Vue templates or `trans('Text')` in Vue scripts (from `@/lib/i18n`). The English text is the key, so PHP and Vue share one language file per language.
- Fill in changing values with placeholders, never by joining texts together: `$t('Invitation sent to :email.', { email })`. Word order differs between languages.
- A text that is set before a page runs, such as a title in a page's `defineOptions`, is a function: `title: () => trans('Users')`. It is then translated when it is shown.
- Translations are shown as plain text. Never put them in `v-html` or `{!! !!}`.
- `lang/en.json` lists every text. `TranslationsTest` fails if a text is missing from it, if it lists a text the code no longer uses, or if a Vue template contains text without `$t()`. Country and currency names come from Symfony Intl in the app's language.
- To add a language, copy `lang/en.json` to, for example, `lang/fi.json` and translate the values. The same test checks that the new file has every text and keeps every placeholder. Laravel's own messages (validation, password reset) come from separate files, created with `sail artisan lang:publish`; `lang/en/validation.php` rewords a few of them in English ("whole number" instead of "integer"), so a new language gets its own copy of those too.
- Not built yet: choosing the language per user (today the whole app uses `APP_LOCALE`), plural forms in Vue, and translating the starting lists a new company gets (contract types, rating criteria), which are saved as data its admins edit.

## How the code is organised

The app has a **Core** (sign-in, companies, users, settings, API clients and the layout) and two **modules**: suppliers (`app/Modules/Srm`, `resources/js/pages/srm`) and projects (`app/Modules/Ppr`, `resources/js/pages/ppr`). Each module keeps its code, database tables, pages and tests in its own folders and plugs itself into Core: its routes, timed jobs, sections on other pages (such as Home), its kinds of notification and the data it shares with every page. A third module, **Sourcing** (`app/Modules/Sourcing`), connects the two: it alone may use both, and neither uses it. Core's server code doesn't use a module's code, and a test checks this. The sidebar still lists both modules' pages, so a module can't be switched off yet. CLAUDE.md lists the folders.

## Everyday commands

```bash
./vendor/bin/sail artisan test            # run all tests
./vendor/bin/sail composer lint           # fix PHP code style
./vendor/bin/sail php vendor/bin/phpstan analyse   # find PHP type errors
./vendor/bin/sail pnpm run check:fix      # fix frontend style and lint
./vendor/bin/sail pnpm run types:check    # find TypeScript errors
```

Tip: add `alias sail='./vendor/bin/sail'` to your shell config to type less.

## Working on several changes at once

A folder can hold only one branch at a time. To work on a second change while the first is still going on (yourself, or another Claude session or agent), give it a **workspace**: a second checkout of the repository (a git worktree) on a branch of its own, in `../procurement-hyperspace-workspaces/<name>`, with its own containers, database, Redis, Mailpit and ports. Everything in this README works inside a workspace as in the main folder, and nothing done there reaches the main folder or another workspace.

```bash
bin/agents/workspace new export feat/csv-export       # a new branch from origin/main (or an existing branch)
bin/agents/workspace new export feat/csv-export --demo-data   # also the large demo data, a few minutes more
bin/agents/workspace list                             # every workspace, its branch, address and whether it runs
bin/agents/workspace stop export                      # stop its containers to free memory; start brings them back
bin/agents/workspace remove export                    # remove it after the merge (the branch stays)
```

`new` copies `vendor/` and `node_modules/` from the main folder, starts the containers, makes the workspace its own app key and database (with the Demo Company from `db:seed`), builds the frontend, and prints the folder and the app's address. Each workspace's ports are the main folder's plus 10 per workspace, and its app answers at `http://<name>.localhost:<port>`, so its sign-in stays apart from the main app's in the same browser. Open the folder in its own editor window and run every command there. `remove` refuses while there are uncommitted changes or commits that aren't on GitHub.

Docker Desktop's memory (Settings > Resources) decides how many can work at once: a running workspace takes about 400 MB, and one running tests 1 to 2 GB. Browser test runs take turns across all workspaces (`bin/browser-test` waits for a run elsewhere to finish), because each needs a lot of memory.

## Browser tests

The tests in `tests/Browser` use a real Chrome browser to sign in as each role, click through the main features of both modules and check that viewers never receive contract or spend data and never see projects they don't belong to. Every test also fails on a JavaScript error or a blocked script.

```bash
bin/browser-test                     # run all of them (under 10 minutes on a 4-core laptop)
bin/browser-test viewer              # run only the files matching "viewer"
bin/browser-test --changed --list    # which ones your changes can affect, and why
bin/browser-test --changed           # run only those
bin/browser-test --edited            # only the test files you edited (part of bin/check-changed)
```

`--changed` knows which pages each test opens from a page map: the tests write it down as they run (on every push to `main` on GitHub, and on every full run here). A changed component runs the tests of the pages that show it, a changed text the tests of the pages that show that text, and a change to something every page uses (the layout, CSS, routes, middleware, test setup) runs them all. GitHub runs every browser test on every pull request anyway.

Three test files run at once, each worker on a copy of the app of its own (`tests/Browser/serve.sh`): copy 1 erases and refills the `testing` database, the others get a copy of it (`testing_browser_2` and so on), so tests never see each other's changes, and your development data, files and emails are not touched. `BROWSER_APP_COPIES=1 bin/browser-test` runs them one at a time, which helps to find out whether a failure comes from the computer being busy; 2 uses less memory. Don't run them at the same time as `sail artisan test`, which uses the same database. Stop `pnpm run dev` first.

If a test fails, its screenshot and what was on the page are in `tests/Browser/.output`. Add `--trace retain-on-failure` for a step-by-step recording too (it makes every test about a fifth slower). On GitHub, all of them are attached to the failed run.

The Playwright version is set in three places that must match: `package.json`, `compose.yaml` and `.github/workflows/tests.yml`.

## QA testing

Browser tests check what someone thought of; QA testing tries what nobody did. A QA tester (a person or an agent) uses the app in a real browser as each role, the way the people it's made for would: odd input, double clicks, the Back button, two tabs, keyboard only, Firefox and Safari's engine, phone sizes, and an automatic accessibility check (axe-core, WCAG 2.1 AA) on every page. Every reported problem is reproduced before it's fixed, with a test that fails without the fix.

Each tester gets a copy of the app of their own, filled with the browser test data on a database of its own (`qa_<name>`). Its emails go to Mailpit (http://localhost:8025 by default).

```bash
bin/agents/qa-app start q1                              # build the frontend and start copy "q1"
bin/agents/qa-app run q1 tests/Qa/.work/q1/script.ts    # run a Playwright script against it
bin/agents/qa-app logs q1                               # the server's errors
bin/agents/qa-app stop q1                               # remove the copy and its database
```

Two things a copy can't show: rate limits (it keeps its cache in memory, so limits don't hold between requests) and which copy sent an email to a seeded address (the copies share Mailpit, so testers invite addresses of their own). Expiry of links needs the clock moved by hand.

Scripts go in `tests/Qa/.work/<name>/` (ignored by git) and use the helpers in `tests/Qa/support/qa.ts`: signing in as any role, screenshots, the accessibility check and emails. Three habits keep a script fast: `await settled(page)` after a step instead of a fixed wait (it waits until the page has finished, a search box's pause included), `signedInPage(browser, 'admin', { openAt: '/browser-test/suppliers' })` to start on the page you test, and `Promise.all` for roles that don't change each other's data. Pull requests that change a page or a user flow get a QA pass before they are marked ready (docs/standards.md "Review").

## Security rules for developers

- **No inline JavaScript.** The Content Security Policy only lets the browser run scripts from this app's own files. `<script>` blocks, `onclick="..."` attributes and scripts from other websites are blocked. If a Blade view truly needs an inline script, give it `nonce="{{ Vite::cspNonce() }}"`.
- **Never show user input as HTML.** Vue's `{{ }}` and Blade's `{{ }}` escape text automatically. Do not use `v-html` or `{!! !!}` with anything a user typed.
- **Check permissions on the server.** Hiding a button is only for convenience; every route needs a `->can(...)` check.
- **Expect any type of input.** A field may arrive as a list, a number or text that isn't valid UTF-8. Read list filters with `App\Http\ListFilters`, tidy text with `LowercasesInput` only when it is text, give date fields `DateValidationRules` (and `keepDatesText()`), and shorten lists before item rules (`ShortensLongLists`). Invalid UTF-8 is refused before any page (`RefuseInvalidText`), and record ids PostgreSQL can't hold are "not found" before any query (`App\Http\CheckRouteIds`).
- **Give every rate limit its own name** (`throttle:20,1,invite-member`), so limits don't share one counter.

### Keeping companies apart

- **A new company table** gets its company column, row-level security and company links in its migration with `App\Companies\CompanyIsolation` (see `0001_01_01_000100_create_supplier_tables.php` and `0001_01_01_000200_create_project_tables.php`), and its model uses `BelongsToCompany`. `CompanyIsolationTest` fails if a table with a `company_id` has no row-level security.
- **A new company page** goes under `/{company}/...` (the `company` middleware) and, if it takes a record, into `CrossCompanyAccessTest`. Pages outside companies (account, invitations, platform) never read company data, except a person's own counts in the menu worked out in their home company (`App\Companies\NavigationCompany`); their first path segment must be in `App\Rules\CompanySlug::RESERVED`, which `CompanySlugTest` checks. Company routes use `Company::routePattern()`, which never matches a reserved word, so `/settings/notifications` can't be taken for a company called "settings".
- **Work outside a request** (commands, timed jobs) opens each company with `CurrentCompany::runAs()` or `EveryActiveCompany`; without a company nothing is visible.
- **Tables without row-level security on purpose:** `memberships`, `company_slugs` and `oauth_clients` (the token endpoint looks clients up before any company is known). Queries on them always name the company.

### Account protection

- **Links in emails come from `APP_URL`, never from the request.** Outside local development and tests the app only accepts requests for `APP_URL`'s own host name; set it to the real address.
- **Forgot password** gives the same answer whether or not the address has an account, and a wrong reset link gets the same error for every address. Both answers always take at least one second (`AUTH_TIMEBOX_DURATION`), so their speed doesn't give it away either. Asking for links and resetting passwords are limited to 5 tries a minute per IP address. Reset and invitation emails are sent in the background, encrypted while they wait in the queue because they hold working links.
- **Signing in** with a wrong password takes as long for an unknown address as for a known one (`AUTH_TIMEBOX_DURATION`). Sign-in, two-factor codes, passkeys and every form that checks the current password have their own limits (two-factor codes and password checks also per hour, per account); IPv6 visitors count per /64 block. Failed sign-ins are also limited to 30 a minute per visitor, whatever addresses they try; successful ones don't count, so an office sharing one address can sign in. Passkeys are limited per person, with a much higher limit per visitor address. "Remember me" lasts 30 days.
- **Passwords** need at least 12 characters on every server (only local development and the automated tests allow shorter ones) and must not appear in known password leaks (Have I Been Pwned's range check, which never sends the password); there are no rules about capitals, digits or symbols. At most 72 bytes, the most the password hash reads.
- **Changing the email address** asks for the current password and takes effect only when the person opens the link sent to the new address, so nobody can take over an address, or the invitations sent to it, by typing it in. The answer is the same whether or not the address is taken. The old address then gets an email about the change.
- **Changing how someone signs in** (two-factor sign-in, recovery codes, passkeys) needs, once two-factor sign-in is on, a session that used it, not just the password. A session that didn't (a "remember me" sign-in) can open the security page, which then asks the person to sign in again with their code before showing recovery codes; trying a change from such a session signs it out. Turning two-factor sign-in on or off or adding or removing a passkey signs out every other session (`App\Auth\SignInVersion`); clearing a two-factor setup that was never confirmed doesn't. The two-factor secret is shown only while setting it up.
- **Changing or resetting the password** signs out every other browser where the person was signed in, which then says so on the sign-in page (`EndSessionsWithOldPassword`, on top of Laravel's `AuthenticateSession`). API clients are not affected; they sign in with their own credentials.
- **Signing out** (and every other way of landing on the sign-in page: an expired session, a password change elsewhere, a deactivated account) clears the pages the browser kept, so the Back button can't show them to the next person. So does being refused a company, project or record ("When something can't be done"). The browser keeps them encrypted (Inertia's history encryption), which needs HTTPS or `localhost`.

## Ground rules

The full standard is in [docs/standards.md](docs/standards.md).

- **Security first.** Every change is reviewed for security and performance before it is merged.
- **Readable code.** Code should explain itself through clear names and small functions. Comments are for _why_, not _what_.
- **Tests.** New behaviour comes with tests.

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Report security problems privately, as [SECURITY.md](SECURITY.md) explains, never in a public issue.

## Licence

Procurement Hyperspace is free software, licensed under the
[GNU Affero General Public License v3.0 only](LICENSE) (AGPL-3.0-only).
Copyright (C) 2026 joni-dot.

In plain words: you may use, change and host this software, including
for your own company, at no cost. If you share a copy (changed or not),
you must share its source code under the same licence. If you let other
people use a changed version over a network, for example as a hosted
service, you must also offer those users the source code of the exact
version they use. Every page has a **Source code** link for this; it points to this
repository unless `SOURCE_CODE_URL` says otherwise, so set it when you
run a changed copy. The software comes with no warranty. Parts come from other
open-source projects under their own permissive licences; see
[THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
