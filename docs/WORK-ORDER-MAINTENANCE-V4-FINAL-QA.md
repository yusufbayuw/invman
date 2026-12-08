# InvMan Maintenance V4 — release candidate verification

**HOLD for production.** This integrated A–E candidate plus final QA is submitted to main as a draft for full-diff review and the existing desktop/mobile Operational UAT trigger. The stacked PRs remain separate review references. Do not merge those branches independently while reviewing the integrated candidate.

## Prior evidence (parent candidate only)

Stage E parent 35cf7a4bbfa8a8a60cc922233c2b1fb4d85a6461 passed Quality Guard run 47771544755: SQLite 501 passed, one skipped, 5,681 assertions; MySQL 501 passed, one skipped, 5,687 assertions. PHP and both Node audit logs reported no advisories/vulnerabilities on that run. These results do not prove the final-QA candidate passes.

## Verification cadence (Fast CI / Release Gate)

Draft PR updates run Fast CI: the complete SQLite/Laravel regression suite, existing security audits, PHP lint, Node session recovery test and asset build. No existing test is removed. Full MySQL, concurrency, migration rehearsals and desktop/mobile UAT run on review-ready PRs, on new commits to those PRs, and when their respective workflows are manually dispatched. Quality Guard also retains its full main-push verification. Returning a PR to draft defers expensive jobs; obsolete PR runs are cancelled within each workflow. Manual dispatches use an independent concurrency group. The browser release gate is divided into four isolated parallel lanes (legacy desktop/mobile and V4 desktop/mobile) as documented in the [UAT harness README](../tests/Support/OperationalUat/README.md); all remain mandatory, with module and read-load verification in the V4 desktop lane. UAT has no path filter on ready PRs targeting main, so changes limited to dependencies, migrations, configuration or tests cannot accidentally omit the release journey.

For money, authorization, inventory or migration changes during draft development, run the relevant focused tests locally and manually dispatch Quality Guard when MySQL or migration evidence is needed. A draft Fast CI success, or any skipped job, is not release evidence. Before merge, require successful, non-skipped `php-tests`, `mysql-regression`, `operational-uat`, `operational-uat-mobile`, `operational-uat-v4`, and `operational-uat-v4-mobile` for the exact current candidate SHA, plus independent business review. Prefer ready-for-review to trigger both workflows; manual dispatches must target the candidate branch, and results must match its SHA. If a commit changes, evidence from the previous SHA is insufficient. Branch protection is not currently enabled on main; this cadence is a workflow/reviewer policy, not enforced merge protection. Changing repository protection requires a separate owner decision. Do not merge on draft/skipped checks.

## Required final gates

- Exact final candidate Quality Guard, fresh MySQL schema, isolated legacy-upgrade rehearsal (extended to all V4 flags and ledgers), no implicit legacy enrollment, full regression and existing authority/security tests.
- New concurrent MySQL probes: cap reservation on the same approved revision, issued-material consumption, exact-source RKA recommendation creation. Separate clients overlap while the first writer holds the ticket transaction. Each case must commit once, reject the competing write, and reconcile persistent balances/history.
- Existing desktop/mobile Operational UAT plus dedicated synthetic V4 browser journeys. Preconditions (synthetic organization, published workflow, repair start approvals/dispatch, reviewed shortage and replacement disposition) are prepared through services in a disposable CI database. Actual browser actions cover two distinct procurement approvals, cash handover and receipt, invoice upload/verification, return and reconciliation, receipt/QC/issue, used/unused materials, progress, result rejection/new proof, independent staff/reporter QC and separate managerial acknowledgement, close, replacement budget review, approval and acknowledgement, administrative closure, carry-forward, manual submission and CSV download. Read-only database checks verify persisted invariants. This is not initial report-to-dispatch browser coverage.
- Preserve screenshot and JSON results, source revision and database invariants as CI artifacts. No production credentials, actual payments, or real employee records.
- Full independent review, migration upgrade with populated intermediate B/C/D/E records, new action-specific authority revocation races, UI quality/accessibility and business acceptance remain necessary.

## Remaining business gaps

Targeted assessment revision, named/delegated consultation, unavailable reporter/cash-holder recovery, supplier refunds/returns, overspend/reimbursement, global stock and custody integration, vendor/hybrid correction and comprehensive waiting/SLA reporting are not covered by the happy-path and negative regression suite. Where unsupported, block rather than fabricate resolution. RKA assessment, handoff and completion remain manual attestations, not API integration or automatic funding/asset release. Waiting/overdue cases require a staff-created recommendation; no automatic review reminders or global management aggregation. No V4 production activation is part of final QA.

Do not merge or deploy without independent review and explicit owner approval.
