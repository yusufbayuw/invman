# Work Order cash settlement — V4 review candidate

**Release HOLD.** This stacked branch implements an opt-in cash accountability path for new, explicitly published V4 procurement workflows. It does not execute payments, order goods, or change accounting balances in an external system. Existing procurement profiles default to the legacy B behavior.

## Workflow

1. Staff records a cash advance against the exact approved procurement revision. The assigned, active team member independently confirms receipt; pending advances reserve the immutable approved cap.
2. Staff records the authorized procurement order at its approved ceiling, after funds are confirmed. The team records actual expenditure, quantities and a private JPG/PNG/PDF invoice under that order. The actual price may be lower than the authorized ceiling.
3. Staff verifies expense or rejects with reason. The team declares purchase completion after the verified quantity matches the approved quantity. Cash returns remain pending until staff confirms receipt. Pending expenses/returns reserve funds without reducing outstanding confirmed cash.
4. Material receipt and independent QC are still separate from cash. Technical completion can proceed with material issued. Administrative closure fails closed until active orders are settled, all deliveries are inspected and there are no unconfirmed movements.
5. Before an order is placed, a procurement revision or cancellation is blocked by outstanding or pending cash, verified spending, or a completion record. Unused cash must first be returned and confirmed. New workflow publication is manual.

## Boundaries

- Ticket, line, order and revision are locked before ledger writes, using the existing versioned procurement decision and current scoped authority.
- Invoice identity and evidence digest are unique. No public attachment URL; evidence is stored privately, content-checked, hashed and delivered through an authorized Filament action. Generic ticket audit records do not expose amounts or invoice paths.
- All amounts are positive integer IDR. The gross approved commitment never silently increases after a return. A pending advance is not money confirmed as received. No self-confirmation.
- One invoice is tied to one advance and one order revision; cross-order allocations and correction/reuse of rejected invoice identities are not supported yet. Vendor refunds, reimbursements/overspend, placed-order cancellation, custody handover when the assignee becomes unavailable, separately configured finance custodian authority, and exception closure require further design. A change that cannot be reconciled through these paths must remain blocked. No silent write-off.
- Pending items have a status and custody reference in the cash history, but a dedicated aging dashboard, notifications, delegated verification, and full historic-revision cash views remain future work.
- Integration and migration changes require verification on fresh and upgraded SQLite and MySQL 8 databases, concurrent submission tests, and desktop/mobile Filament browser verification. New feature and unit regression tests are provided; CI is the independent source of the actual execution result. Do not merge or release until gates pass.

No deployment is performed by this branch.
