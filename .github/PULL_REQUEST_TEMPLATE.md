<!-- Say what changes and why, in plain language. The rules are in docs/standards.md. -->

**What changes**

-

**Security**

<!-- Who can reach each new route; what each response leaves out for each role; which tests cover it. -->

**Performance**

<!-- Queries added and whether they grow with the data; measured against the demo data where a list changed. -->

**Review**

<!-- Found N, confirmed C, refuted R, not proven P. Fixed: … Left open: … and why. -->

**QA**

<!-- Pages and flows changed: N testers, browsers and sizes. Reported N, confirmed C, suggestions G, not reproduced R. Fixed: … Left open: … Or: not needed, and why (API only, docs). -->

**Checks**

<!-- bin/check-changed: quick checks pass; PHP tests N/N of the affected; browser test files edited here N/N. GitHub's ci runs every test. -->

**Definition of done** (short form; the full list is in docs/standards.md)

- [ ] Server-side permission check on every new or changed route; responses checked per role
- [ ] New company tables have row-level security; new record pages are in `CrossCompanyAccessTest`
- [ ] Changes to company records reach the audit log; personal data and free text recorded only as "changed"; new entries visible only to those who may see the record
- [ ] Every field validated by a form request; lists read with `ListFilters`; no `v-html`, inline script or unescaped text
- [ ] New rate limits have their own name; new email links come from `APP_URL`; no answer or timing reveals whether an address has an account
- [ ] No secret or real data in the diff; new logs and error context hold ids only
- [ ] Rules live in one place; no new static-analysis suppressions without a reason; texts translated
- [ ] Tests for new behaviour (every role, another company's record); browser test for a new page or flow; QA pass for a changed page or flow; access and business-rule tests, and a fix's test, failed before the code
- [ ] New lists and filters measured against the demo data; background work is idempotent and runs inside a company
- [ ] New packages and actions pinned, licence checked, `composer audit` and `pnpm audit --prod` clean
- [ ] README, CLAUDE.md, `docs/` and `.env.example` updated where someone would look
