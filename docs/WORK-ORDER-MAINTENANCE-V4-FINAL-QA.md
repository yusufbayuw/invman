# InvMan Maintenance V4 — release candidate verification

**HOLD for production.** This integrated A–E candidate plus final QA is submitted to main as a draft for full-diff review and the existing desktop/mobile Operational UAT trigger. The stacked PRs remain separate review references. Do not merge those branches independently while reviewing the integrated candidate.

## Prior evidence (parent candidate only)

Stage E parent 35cf7a4bbfa8a8a60cc922233c2b1fb4d85a6461 passed Quality Guard run 47771544755: SQLite 501 passed, one skipped, 5,681 assertions; MySQL 501 passed, one skipped, 5,687 assertions. PHP and both Node audit logs reported no advisories/vulnerabilities on that run. These results do not prove the final-QA candidate passes.

## Verification cadence (Fast CI / Release Gate)

Draft PRs run full SQLite regression, audits, PHP lint, Node session recovery and asset build. Review-ready PRs require successful non-skipped php-tests, mysql-regression, and essential-browser-uat at the exact candidate SHA. MySQL uses a conservative path-based scope: only known low-risk UI/report, theme, harness, workflow and documentation changes use a targeted regression suite; other changes, main pushes and manual Quality Guard runs use full regression. Schema, concurrency, authority and upgrade checks remain mandatory. See the [harness README](../tests/Support/OperationalUat/README.md). Full Operational UAT (all four isolated browser lanes) is manual; run the relevant extended journeys for high-risk changes and before production activation where appropriate. Obsolete PR runs cancel; manual dispatches remain independent. Do not treat manual full UAT or skipped jobs as a substitute for essential checks. Independent business review remains separate. Main branch protection is not changed by this policy.

## Required final gates

- Exact final candidate Quality Guard, fresh MySQL schema, isolated legacy-upgrade rehearsal (extended to all V4 flags and ledgers), no implicit legacy enrollment, full regression and existing authority/security tests.
- New concurrent MySQL probes: cap reservation on the same approved revision, issued-material consumption, exact-source RKA recommendation creation. Separate clients overlap while the first writer holds the ticket transaction. Each case must commit once, reject the competing write, and reconcile persistent balances/history.
- For V4 production activation or changes requiring extended coverage, run the manual desktop/mobile Operational UAT plus dedicated synthetic V4 browser journeys. Preconditions (synthetic organization, published workflow, repair start approvals/dispatch, reviewed shortage and replacement disposition) are prepared through services in a disposable CI database. Actual browser actions cover two distinct procurement approvals, cash handover and receipt, invoice upload/verification, return and reconciliation, receipt/QC/issue, used/unused materials, progress, result rejection/new proof, independent staff/reporter QC and separate managerial acknowledgement, close, replacement budget review, approval and acknowledgement, administrative closure, carry-forward, manual submission and CSV download. Read-only database checks verify persisted invariants. This is not initial report-to-dispatch browser coverage.
- Preserve screenshot and JSON results, source revision and database invariants as CI artifacts. No production credentials, actual payments, or real employee records.
- Full independent review, migration upgrade with populated intermediate B/C/D/E records, new action-specific authority revocation races, UI quality/accessibility and business acceptance remain necessary.

## Remaining business gaps

Targeted assessment revision, named/delegated consultation, unavailable reporter/cash-holder recovery, supplier refunds/returns, overspend/reimbursement, global stock and custody integration, vendor/hybrid correction and comprehensive waiting/SLA reporting are not covered by the happy-path and negative regression suite. Where unsupported, block rather than fabricate resolution. RKA assessment, handoff and completion remain manual attestations, not API integration or automatic funding/asset release. Waiting/overdue cases require a staff-created recommendation; no automatic review reminders or global management aggregation. No V4 production activation is part of final QA.

Do not merge or deploy without independent review and explicit owner approval.
