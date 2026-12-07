# Work Order cash settlement — domain foundation

This review branch contains a pure financial projection and unit tests. It is **not a complete implementation of the cash advance workflow**. The production application is unchanged; no route, database, Filament action or payment operation uses the projection yet.

## Contract

Use one projection per immutable, current, approved procurement revision. Its input is trusted persisted records, not request payload. Whole-rupiah amounts only. Each pending or confirmed advance reserves the approved cap; rejected advances do not. A confirmed advance is the only source of spend and returns. Pending spend and return reserve funds so simultaneous claims cannot overdraw one advance. Only verified spend and confirmed returns reduce actual outstanding cash. The ledger is settled only if no outstanding balance or pending confirmation remains and purchasing is explicitly declared complete. Returned money does not restore authorization for a new advance.

## Integration gates (HOLD)

- Integrate only after the versioned procurement approval implementation is available on the same review branch.
- Use transactions and a consistent lock order for ticket, material line, order, procurement revision and ledger. Re-project using persisted current records under lock before and after each mutation. Do not allow client-supplied confirmation statuses or caps.
- Check distinct current authorized actor roles and scope for handover, receiving, expense verification and cash return. Preserve immutable audit history, receipt identities, attachments and idempotency keys. Reject stale, duplicate or altered requests; enforce database constraints and private attachment access.
- Tie actual expense quantities and specifications to the approved request and physical QC. Do not interpret the original approved order amount as actual cash spent.
- Prevent revision or cancellation with unresolved commitments. Technical completion and financial settlement remain separate; enforce closure guard at the server. Define audited refund, overspend and exceptional resolution pathways separately.
- Test real service transactions, MySQL concurrency, legacy/module-off isolation, migrations, role-scoped Filament forms and desktop/mobile browser flows. No merge or production deployment until independent review and acceptance.
