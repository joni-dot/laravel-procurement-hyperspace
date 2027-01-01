# Security and code quality standards

The rules every change to Procurement Hyperspace must meet before it is merged. They apply to people and to AI agents alike. [CLAUDE.md](../CLAUDE.md) holds the project's short list of things that are easy to break; this page is the standard those rules come from.

The service holds many companies' procurement data on one server. One mistake can show one company's data to another, so the standard is strict on purpose. When a rule here and a shortcut disagree, the rule wins. When a rule turns out to be wrong, change the rule in a pull request; don't work around it.

Target level: [OWASP ASVS](https://owasp.org/www-project-application-security-verification-standard/) level 2 for the whole app, with level 3 for sign-in, sessions and keeping companies apart.

## How to use this page

1. Before building, read the sections this change touches and the matching README section.
2. While building, follow the rules. Where a rule names a helper (`CompanyIsolation`, `ListFilters`, `Uploads`), use that helper instead of writing your own.
3. Before saying a change is done, go through the **definition of done** below. Every item is either met, or named as not met with the reason. The change summary and the pull request quote the result; "security and performance check" in CLAUDE.md means this list.
4. A rule learned the hard way gets three things at once: the fix, a test that fails without it, and a line under "Things that are easy to break" in CLAUDE.md.

## Definition of done

A change is done when every line below is true, or the pull request says which one isn't and why.

**Access and data**

- [ ] Every new or changed route checks permission on the server (`->can(...)` or a policy); no rule lives only in Vue.
- [ ] Every response was checked per role (viewer, buyer, admin, project roles, platform admin): data a role may not see is left out of the response, not hidden.
- [ ] Every new table with company data has `company_id`, row-level security and company links from `CompanyIsolation`, and its model uses `BelongsToCompany`.
- [ ] Every new company page is under `/{company}` and, if it takes a record, is in `CrossCompanyAccessTest`. Every new top-level path is in `App\Rules\CompanySlug::RESERVED`.
- [ ] Nothing is deleted that is kept on purpose: suppliers are archived, packages cancelled, users and memberships deactivated (README; CLAUDE.md "Records are kept").
- [ ] Every change to a company's records reaches the audit log (README "Audit log"): a new table or column is recorded in its model's `auditDefinition()` or left out on purpose, personal data and free text are `private()`, and saves without model events (query-builder updates, pivot syncs, imports) record through `AuditLog`. A new kind of entry is read only through `AuditEntry::visibleTo()`, with the same rule as the record's own page.

**Input and output**

- [ ] Every request field is validated by a form request with explicit rules, and every list is read with `ListFilters`. Fields were tried as a list, a number and invalid text.
- [ ] No `v-html`, `{!! !!}` or inline script; no user text ends up in a URL, header, file name or SQL without the matching helper.
- [ ] Every new rate-limited action has a limit with its own name, and every new email takes its link from `APP_URL`.
- [ ] No answer, error or timing says whether an email address has an account.

**Secrets, logs and privacy**

- [ ] No secret, key, token, `.env` or real company, supplier or personal data is in the diff (`git diff` searched; `git status --ignored` checked for new files).
- [ ] New log lines and error-report context hold ids only: no emails, names, typed text, tokens or codes. Security-relevant actions get a `SecurityEvents` entry.
- [ ] New stored personal data is listed in the README and has a reason to exist.

**Code quality**

- [ ] Controllers are CRUD or single-action, actions have one `handle()`, business rules live in one class, and no rule was copied into a second place without a test that keeps the copies equal.
- [ ] Names say what things are; functions do one thing; comments explain why. No commented-out code, no `TODO` without an issue.
- [ ] PHPStan, Pint, ESLint, Prettier and `vue-tsc` pass with no new suppressions (`@phpstan-ignore`, `eslint-disable`, `any`, `as unknown as`). Every suppression left has a comment saying why.
- [ ] Every text a person sees goes through translation and is in `lang/en.json`.

**Tests and performance**

- [ ] New behaviour has feature tests, including one per role for access and one for another company's record. A new page or user flow has a browser test.
- [ ] A fix has a test that failed before the fix.
- [ ] Access tests for new routes and unit tests for new business rules were written before the code and seen to fail.
- [ ] A change to a page or user flow had a QA pass (or the pull request says why not): its confirmed bugs, security and serious accessibility problems are fixed with tests.
- [ ] New lists and filters were measured against the demo data (about 2,000 suppliers, a project of about 3,000 packages): queries don't grow with the number of rows, and new filters use an index.
- [ ] Background work is idempotent (safe to run twice) and runs inside a company.

**Dependencies, docs and release**

- [ ] A new package is needed, maintained, has a licence AGPL allows, and is pinned in the lock file; copied code is in `THIRD-PARTY-NOTICES.md`. A new GitHub action is pinned to a commit digest.
- [ ] `composer audit` and `pnpm audit --prod` are clean.
- [ ] README, CLAUDE.md and `docs/` describe the change where a person or agent would look for it. A new environment variable is in `.env.example` with a comment, and blanked for services that don't need it.
- [ ] `bin/check-changed` passes (every quick check, the PHP tests the change can affect and the browser test files it edits), and so does the `ci` check on GitHub, which runs every test.

## Security standard

### Access control

- **Deny by default.** A route without a permission check is a bug, even if the page shows nothing sensitive today. Every route group under `/{company}` runs the `company` middleware; every record route uses a policy.
- **Check the object, not just the role.** A buyer may edit _this_ supplier, a project member may see _this_ project. Policies take the record. The role alone is enough only for pages without a record.
- **Leave data out, don't hide it.** A response is built from what the role may see. A `v-if` in Vue is for layout, never for protection. Test this by asserting on the response's props for each role.
- **404 for what you may not know exists.** Another company's record, an unknown company and a platform page for a non-platform admin all give 404, never 403, so nothing leaks about what exists.
- **Platform admins are not super users.** They see no company data and never join a company that has members. Anything new on `/platform` keeps that line.
- **Rights come from one place per area.** Company roles: the membership. Project rights: `ProjectRoles` and the project policies. Contract details and spend: `ContractPolicy::viewDetails` and `SupplierSpendPolicy::viewAny`. Don't write a second rule next to a query; call the one that exists.

### Keeping companies apart

- **Two walls, always both.** The app sets the current company and every company table has PostgreSQL row-level security. Neither one is enough on its own: the app wall gives good error messages and fast queries, the database wall catches the bug the app wall missed.
- **The app's database user stays restricted.** It can't create tables, can't bypass row-level security and runs migrations never. If a feature seems to need more rights, the design is wrong.
- **Tables without row-level security are listed and justified** in the README. Every query on them names the company.
- **No company means no data.** Commands, jobs and timed work open a company with `CurrentCompany::runAs()` or `EveryActiveCompany`. A job queued from inside a company is queued after commit, while the company is open.
- **Nothing per-request survives the request.** The app serves many requests from one process (FrankenPHP, tests): a static cache or a singleton holding the current company or role is a cross-company leak. Store per-request state on the request or forget it after every request.
- **Every new record route gets a cross-company test:** a member of company A asks for company B's record by id and gets 404.

### Input and output

- **Validate everything, in a form request, with explicit rules.** `required`, type, size and allowed values for every field; `array` plus item rules for lists; `max:` on every string. `$request->all()` never reaches a model. Models list `$fillable`, never `$guarded = []`.
- **Expect the wrong type.** Any field can arrive as a list, a number, `null` or text that isn't UTF-8. Use `ListFilters` for list pages, `DateValidationRules` for dates, `ShortensLongLists` before item rules. Tests send the wrong type on purpose.
- **Ids are checked before they reach a query.** `CheckRouteIds` answers 404 for integer ids PostgreSQL can't hold. A route parameter that isn't an integer id (a slug, a token) needs its own pattern in the route; one that takes an id as a plain number uses `CheckRouteIds::ID_PATTERN`. A lookup of its own (`Route::bind`, also a package's) skips `CheckRouteIds`, so it checks the id itself and finds only what the person may reach, as the passkey lookup in `FortifyServiceProvider` does.
- **Output is escaped by default.** Vue `{{ }}` and Blade `{{ }}` only. `v-html` and `{!! !!}` need a review comment explaining why the content can't contain user text, and a test.
- **The Content Security Policy stays strict.** No inline scripts or styles, no scripts from other sites, no new `unsafe-*` source. `ContentSecurityPolicyTest` and `SecurityHeadersTest` keep the headers; a change there needs a reason in the pull request.
- **User text never builds a path, a shell command, a header or SQL.** File names go through `UploadedFileName`; SQL fragments take bindings only; redirects go to named routes, never to a URL from the request.
- **Files are what they claim to be.** Uploads check the content type and the extension (`mimes` and `extensions` rules), size and count, use `App\Files\Uploads`, keep their own name, and are served with headers that stop the browser from running them. Word and Excel uploads also go through `App\Rules\NoOfficeMacros`, which looks inside the file. Imports (CSV, Excel) parse with a library that has limits and never evaluate formulas; an export of text people typed escapes formulas.

### Authentication and sessions

- **Fortify and the helpers decide; features don't.** New ways to sign in, change sign-in methods or confirm a password go through `StrongSignIn`, `RequireSecondFactorForSignInChanges`, `LimitPasswordConfirmations` and `SignInVersion`. Never write `users.email` or `users.password` from a form.
- **Same answer for known and unknown.** Forgot password, reset, invitation and email-change forms give the same answer for every address, and send any email from a queued job so the answer takes the same time. Forgot password and reset also take at least a fixed time (Laravel's `auth.timebox_duration`); a failed sign-in runs in a `Timebox` (`FortifyServiceProvider`). A new form that takes an email address meets the same rule, with a test.
- **Sessions end when trust changes.** A password change, a second-factor change or a passkey change signs out every other session. Deactivating an account signs it out on its next request (`EnsureUserIsActive`), and a deactivated membership closes that company's pages on the next request (`EnterCompany`), not at the next sign-in.
- **Cookies are `__Host-`, secure, `HttpOnly`, `SameSite=Lax`.** Nothing readable by JavaScript holds a session or a token.
- **Tokens are random, short-lived, single-use and hashed at rest.** Reset links, invitation links and email-change links are signed with the account id and expire. A link that was used is dead. API tokens are shown once.
- **Passwords:** at least 12 characters, at most 72 bytes, checked against known leaks, no composition rules, hashed with the framework's default. Only local development and tests use Laravel's default rule instead (shorter minimum, no leak check).

### Secrets and configuration

- **The repository is public. Nothing secret is ever in it,** not in code, tests, fixtures, docs, workflow files, commit messages, pull requests or screenshots. Test credentials are the obvious `password` of a factory, nothing else.
- **Secrets come from the environment** and are read through `config/`, never `env()` in app code. A new secret gets a line in `.env.example` (empty, with a comment) and is blanked in `compose.production.yaml` for every service that doesn't need it. `bin/image-smoke-test` checks that.
- **Production refuses to run unsafe.** The image's start script (`docker/app/entrypoint.sh`) stops with `APP_DEBUG` on or with the `local` or `testing` environment, and seeders refuse to run in production (`SeedersRefuseProductionTest`). Keep those guards when you touch the image or startup.
- **A leaked secret is rotated, not deleted.** Rewriting git history doesn't un-leak; change the key, then clean up.

### Logs, error reports and privacy

- **Ids only.** Logs and error reports hold ids and event names, never email addresses, names, typed text, tokens, codes or query values. `SecurityEvents` and `ErrorReportPrivacy` are the only ways to write them; tests in `tests/Feature/Monitoring` check the content.
- **Every security-relevant action gets an event:** sign-in success and failure (the failure names nobody), sign-in method changes, password and email changes, membership and role changes, platform actions, API client changes, refused requests.
- **Retention is a decision, not an accident.** Security events are kept one year, other logs 30 days (docs/monitoring.md). A new kind of stored data states how long it is kept and why.
- **Personal data is the least that does the job.** A contact can be deleted on request; an account is deactivated, never deleted, because records are kept. Don't add personal fields "for later".
- **Error pages tell the user nothing about the server.** No stack traces, versions, file paths or query text leave the server in any environment but local.

### Rate limits and abuse

- **Every limited action has its own named limit** (`throttle:20,1,invite-member`), per person where there is one and per visitor address otherwise (`VisitorAddress`, IPv6 per /64). Unnamed limits share a counter and break each other.
- **Company-wide work has a daily cap** counted only when the work really happens (`DailyLimits`), inside the controller after the permission and form checks.
- **Expensive work is bounded.** Lists are paged or drawn on screen only, searches have a minimum length or a result cap, exports and imports have row limits, uploads have size and count limits, and a request never waits on another server without a timeout.
- **Overload fails closed and quietly.** A limit answers 429 with no detail, and a health check shows only ok or failing.

### Dependencies and the supply chain

- **Lock files are the truth.** `composer.lock` and `pnpm-lock.yaml` are committed, and every install reads them (`composer install`, `pnpm install --frozen-lockfile`). The production image installs from the lock files only, without development packages.
- **Audits block merges.** CI runs `composer audit --locked` and `pnpm audit --prod`; a new advisory stops the next pull request until the package is updated or the advisory is reviewed and the reason written down.
- **Dependabot proposes, a person merges,** weekly, grouped, after a cooldown so a bad release is noticed by others first. Security fixes skip the cooldown. Read the changelog of a major update before merging it.
- **GitHub actions and base images are pinned to a digest,** with the version in a comment. The checkout step never persists credentials.
- **A new package must earn its place:** actively maintained, a licence AGPL-3.0 allows (MIT, BSD, Apache-2.0, LGPL; never a licence that forbids network use or changes), few transitive dependencies, and nothing the framework already does. Copied code goes into `THIRD-PARTY-NOTICES.md`.
- **The image is small on purpose.** Only the folders the `Dockerfile` lists are copied, build tools are purged, and the app runs as an unprivileged user. Don't add a tool to the image that only development needs.

### Background work, emails and outside systems

- **Jobs are idempotent.** The queue may run a job twice; the job must leave the same result. Use `UPDATE … RETURNING` or `INSERT … ON CONFLICT DO NOTHING` where two runs could race, as the actions behind `CheckProjectRisks` do (`NotifyRiskChanges`, `SendDateReminders`).
- **Jobs that hold links or personal data are encrypted while they wait** (`ShouldBeEncrypted`), as the reset and invitation emails are.
- **Emails say little.** No secrets, no other people's names, links from `APP_URL` with a signed, expiring token; the same message for every address where an address is the input.
- **Outside calls have timeouts, retries with a cap, and an off switch.** Error reporting, the leaked-password check and storage each work without the network being up and leave the user's request alive when the other side is down.
- **Webhooks and the API authenticate every call and check the company** on every record (`ApiClient` queries name the company).

### When a security problem is found

Follow [SECURITY.md](../SECURITY.md). In short: fix it quietly first, deploy, then publish. On the way:

- The fix's branch, commits and pull request describe the behaviour, not the attack ("protect password resets", not the hole). Attack details stay out of the public repository until the advisory.
- The fix comes with a test that fails without it, and with a line in CLAUDE.md if the cause is a rule others could break again.
- Related code is checked for the same mistake before the fix is called done.
- Afterwards, ask what rule or test would have caught it earlier, and add that.

## Code quality standard

Readable code is a security control: a reviewer can only find what they can read.

### Structure

- **Core and modules.** Core (sign-in, companies, settings, layout) is in Laravel's usual folders. Each module keeps its code, routes, migrations, pages and tests under its own name; modules don't use each other except through the connector module, and `ModuleBoundariesTest` enforces it.
- **Controllers are thin.** CRUD names only (`index`, `create`, `store`, `show`, `edit`, `update`, `destroy`), or a single-action controller named verb + noun. A controller checks permission, validates, calls an action, returns a response. Business logic belongs in an action or a domain class.
- **Actions do one thing.** A class in an `Actions` folder is named verb + noun and has one public `handle()`. An action that needs another gets it through its constructor.
- **A rule lives in one place.** Scores, risk, dates, numbering, dashboard counts and permissions each have one home. If a rule must exist twice (PHP and SQL, PHP and TypeScript), a test keeps the copies equal, and CLAUDE.md names both.
- **Pages get their data from the server.** Inertia props are the contract; Vue formats and shows, it doesn't compute business rules. Heavy or optional data is a deferred prop.

### Writing code

- **Names say what things are,** in full words: `invitedEmail`, not `invEm`; `ArchiveSupplierController`, not `SupplierActions`. A name that needs a comment is the wrong name.
- **Functions are short and do one thing.** If a function needs a comment to separate its parts, split it.
- **Comments explain why,** never what. Good: why a limit is 72 bytes. Bad: "loop over suppliers".
- **Fail loudly, early and closed.** Throw on impossible states; don't `return null` and hope. A missing permission is an exception, not an empty page. Catch only what you can handle, and never swallow an exception without a log or a rethrow.
- **Transactions wrap multi-step writes,** and work that must follow a commit (queueing a job, sending an email) runs `afterCommit`.
- **No dead code, no commented-out code, no `TODO` without an issue link.** Remove a feature flag when the feature ships.
- **Dates and times are UTC in the database and the code;** "today" is read once per request and passed down. Money and quantities are integers or decimals, never floats.

### Types and static analysis

- **PHP:** PHPStan level 7 with Larastan, no errors, no baseline. A new `@phpstan-ignore` needs a comment with the reason and is rare. Typed properties, parameters and returns everywhere; `mixed` only at the edge where input arrives.
- **TypeScript:** strict mode, `vue-tsc` with no errors. No `any`; `unknown` plus a check when the type isn't known. Props and page data are typed in `@/types`, never inline `as` casts of server data.
- **Style is automatic.** Pint (Laravel preset), ESLint and Prettier through `vp check`. Style is never discussed in review; the tools decide.
- **Generated code is not edited.** `resources/js/actions`, `routes` and `wayfinder` come from `wayfinder:generate --with-form`.

### Database

- **Migrations run as the owner** (`--database=owner`) and are the only place the schema changes. The app's user can't change it.
- **Every migration is reversible or says why not.** A migration that drops or rewrites data is split: add the new, copy, switch, drop later in its own pull request, so a failed deploy can roll back.
- **Indexes match the queries.** Every foreign key, every column a list filters or sorts by, and every `company_id` is indexed. Check new queries against the demo data with query logging on; `EXPLAIN` a query that grows with the rows.
- **Constraints live in the database too:** `NOT NULL`, unique indexes, foreign keys, check constraints. Validation protects the user; constraints protect the data.
- **No N+1.** Lists eager-load what they show; tests count queries for new list pages and fail when the count grows with the rows.

### Frontend

- **No full page reloads.** Inertia navigation only; `useNavigationState.ts` is the only thing that decides whether a page is loading.
- **Prefetch only pages whose GET changes nothing.**
- **Long lists draw only the rows on screen.** A list that can hold thousands of rows is virtualised, like `PackageTreeTable.vue`.
- **Avoid CSS that re-checks on every change** (`:has()` and Tailwind's `has-*` on wrapping elements).
- **Every text goes through `$t()`/`trans()`** and is in `lang/en.json`. No text in code.
- **Accessible by default (WCAG 2.1 AA):** every form field has a label, every icon button has a name, dialogs trap focus, and the page works from the keyboard. The browser tests use roles and labels to find things, which keeps this honest, and `tests/Browser/support/accessibility.ts` runs the accessibility checker (axe-core) on a page.
    - Text keeps a contrast of at least 4.5:1. Use the theme's colours (`text-destructive`, `text-muted-foreground`), which are set to keep it on white and on light tints of themselves; a new colour pair is checked with axe.
    - A field's error and hint are tied to the field: `FormField` does it, and a field outside one passes its id to `InputError` (`field`), which marks the field `aria-invalid` and describes it by the message (`useFieldDescription`). After a refused save, focus goes to the first invalid field when it was lost, and its message is scrolled into view too (`lib/focusInvalidField.ts`); a message that appears on its own (sign-in status) sits in a `role="status"` region.
    - Focus goes back where it came from, also when that element is gone: a dialog opened from a menu item focuses the menu's button (`admin/users/Index.vue`), and a closed editor or a used button focuses what replaced it (`ManageTwoFactor.vue`, `CommentItem.vue`). reka-ui's dialogs return focus in a timer of their own, so do it in a later one.
    - A link's or button's spoken name starts with the text it shows, so voice control can use it.
    - Every page has exactly one `h1`, its visible title: `Heading` draws an `h1` in its default look and an `h2` in the small one (`as` overrides it; on a package's pages the package title is the `h1` and the project name above it no heading). The sidebar is the "Main menu" navigation landmark, the page content the one `main`, and "Skip to content" is the first Tab stop. `expectNoAccessibilityProblems` runs axe's `page-has-heading-one`, `landmark-*` and `region` rules too, and `tests/Browser/admin/page-structure.spec.ts` opens every page: a new page goes into it.

### Tests

- **Every change has tests at the right level.** A rule gets a unit test. A route gets a feature test. A page or user flow gets a browser test. A bug fix gets a test that failed before the fix.
- **Access and business rules are tested first.** Before writing a new route, write its access tests from the README: every role, another company's record and a signed-out visitor. Before writing a business rule (risk, dates, numbering, counts, scores), write its unit tests from the README. Run them, see them fail, then write the code. A test written after the code tends to check what the code does, mistakes included; a test written from the README checks what it should do. A refusal test passes before the route exists, so the set always includes a role that is allowed in, which fails until the code is there. Pages and user flows are built first and get their browser test before merge, because their layout changes while they are built.
- **Every new route is tested for every role,** including a user from another company and a signed-out visitor, and the test asserts on what the response contains, not just the status code.
- **Tests are independent and fast.** Each test builds its own data with factories and runs inside its own company. No test depends on another's data or on the clock (`Carbon::setTestNow`).
- **Guard tests protect the rules.** `CompanyIsolationTest`, `CrossCompanyAccessTest`, `CompanySlugTest`, `ModuleBoundariesTest`, `TranslationsTest`, `SeedersRefuseProductionTest`, `ContentSecurityPolicyTest`, `SecurityHeadersTest` and the query-count tests exist so a rule can't be broken quietly. A new rule gets a guard test.
- **Browser tests run against a built app** with the real server, Content Security Policy and headers on, so a change that breaks the policy fails there.

### Review

Every pull request is reviewed before it is merged, by someone (or some agent) who didn't write it.

- **Reviewers see the code and the rules, not the author's reasoning.** A reviewer told what to expect confirms it.
- **Three lenses, every time:** security (who can reach each route, what each response holds per role, input), correctness (does it do what the README says, edge cases, the rules in CLAUDE.md), and speed and house rules (queries, indexes, naming, tests).
- **A finding is proved before it is fixed,** best by a test that fails because of it; a finding that can't be proved is judged by reading the code and named as not proven. False alarms are dropped and counted.
- **A confirmed high or medium finding blocks the merge** until it is fixed with a test. Low findings are fixed when small, or written down as open.
- **A behaviour decision belongs to the product owner,** not the reviewer or the author: ask, don't guess.
- **The pull request reports the review:** found, confirmed, refuted, not proven; fixed; left open and why.
- **A change to a page or user flow also gets a QA pass** (README "QA testing"): testers who don't see the code use the app in real browsers as every role it changes, with an accessibility check (WCAG 2.1 AA) on every page. Every report is reproduced before it is fixed with a test; a confirmed bug, security problem or serious accessibility problem blocks the merge like a review finding; suggestions go to the product owner. Changes with nothing a person sees in the browser (API only, docs, dependencies) skip it and say so.

## What blocks a merge

| Finding                                                                                       | Severity | Blocks merge                    |
| --------------------------------------------------------------------------------------------- | -------- | ------------------------------- |
| Data of one company visible to another; sign-in or session weakness; secret in the repository | High     | Yes                             |
| Role sees data it may not; missing permission check; input reaches a query or page unchecked  | High     | Yes                             |
| Personal data in a log or error report; email link from the request host                      | Medium   | Yes                             |
| Query count grows with the rows on a list page; missing index on a filtered column            | Medium   | Yes                             |
| Business rule copied without a test keeping the copies equal                                  | Medium   | Yes                             |
| Missing test for new behaviour; missing browser test for a new page                           | Medium   | Yes                             |
| New suppression without reason; `any`; dead code; text not translated                         | Low      | Fix if small, else written down |
| Naming, structure, comments                                                                   | Low      | Fix if small, else written down |

## Keeping this standard alive

- A rule is added here when a problem would have been prevented by it. The same change adds the test that guards it and, if the rule is easy to break, the line in CLAUDE.md.
- A rule is removed when the test that guards it makes the rule unnecessary to state, or when the product decision behind it changes.
- Once a year, and before the first paying customer, the standard is checked against the current OWASP ASVS and the open items in the project notes, and an outside security test is run against a production setup.
