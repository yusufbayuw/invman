# Maintenance V4 — execution and quality control candidate

**Release HOLD until CI, browser validation and business acceptance.** The new execution switch is off by default and requires published procurement and cash V4 settings. Existing tickets keep their immutable workflow profile.

## Flow

- Assigned active team records append-only progress (0–99%) and notes per attempt. A rejection starts the next attempt without rewriting previous progress, approved procurement or cash entries.
- Team accounts for issued quantities as used or unused returned. A return reserves custody until independently confirmed by scoped staff. No automatic global stock adjustment. The cumulative work-order ledger must balance at result submission, with no pending returns. Additional material for rework is requested on a new requirement; previously returned/consumed quantities are not automatically reissued.
- Team submits an immutable result version, diagnosis, work performed, outcome, material snapshot, and one to three fresh private evidence files. Evidence is linked to that version via authorized ticket attachments and content digests. Proofs are validated before acceptance and closure.
- Scoped facility staff reviews physical results, then the original reporter verifies. Either may reject with reason, returning to assigned team. All prior result versions and decisions remain immutable. New version needs fresh QC and proof. Override completion or reporter verification is not permitted for this opt-in path; a missing/inactive reporter remains a blocker pending a separately designed audited substitution workflow.
- Supervisor then manager record acknowledgement (not another financial authorization or physical QC). Their scoped inbox exposes result and review summaries, not unrestricted ticket/file access. Four different reviewers, distinct from PIC, are required. Existing configured final approvals remain separate and are gated until awareness is complete; rework resets final approvals as applicable.
- Administrative closing requires the latest result and four decisions, reconciled materials, intact evidence, and successful cash settlement where applicable. Temporary/unrepairable outcome is not safe to release. Existing vendor receipt/QC and asset safety rules remain intact. No new asset status or global stock mutation is introduced.
- SLA deadlines are not extended or paused silently. Existing working-hour, response, resolution and waiting mechanisms remain in place; progress is descriptive, not an SLA extension.

## Remaining scope

Dedicated real-browser tests for new V4 actions, concurrency and migration-upgrade proof, auditable reporter replacement/exception recovery, richer vendor/hybrid rework and supplier-return handling, post-order refunds, extended SLA/wait metrics, and next-year RKA recommendation/backlog (stage E). Complete outcomes require the existing issued-material guard; non-complete results may be submitted while waiting for parts, but cannot release a safety hold. If cash or procurement remains outstanding, closure is still blocked.

Do not merge or deploy from this branch without review. Unit and integration tests added here must be executed by CI; do not infer passing results from the presence of tests.
