# Integration boundaries

These are design options for a future deployment. The repository has no provider clients or bank credentials. Confirm the interfaces, contracts and identifiers available at the warehouse before choosing an adapter.

| System | Possible handoff | Controls before rollout |
|---|---|---|
| Equinox WMS | An import adapter maps warehouse customer and order identifiers to local rows. Map the agreed receipt event to `arrived` and route ambiguous or corrected events to review. | Deduplicate source events, handle late delivery and agree which system owns amount and status. Lock affected clients in ID order for changes. Preserve invoiced lines and design corrections separately. |
| Montonio | A payment adapter receives a provider notification, verifies it using the contracted integration and confirms the final payment state, amount, currency and customer. Only then request a top-up. | Do not credit a browser redirect. Derive a stable payment key from the confirmed transaction. Replay it on delivery retries, retain the provider reference and reconcile against settlements. |
| Swedbank | An importer could consume an agreed account statement export or authorised bank feed. Match booked incoming EUR entries to customer references before posting. | Deduplicate statement entries across overlapping exports. Quarantine ambiguous matches. A bank payout for an already credited provider transaction belongs to settlement reconciliation, never a second top-up. |
| Accounting or ERP | Export issued invoices, linked order IDs, wallet entries and settlements with stable record IDs through a versioned export or transactional outbox. | Record the export watermark and destination acknowledgements. Retry by stable ID. Check journal totals, unmatched cash and open invoices. Agree tax, numbering, corrections and period close with the accounting owner. |

## Boundaries that matter

The existing key is scoped to a local client. A provider adapter would also need a unique external event mapping to prevent posting one transaction to two clients. Store the source identity and posting outcome durably. A failed delivery can occur after a successful local commit. Reuse the same key and compare the stored receipt before advancing an import checkpoint.

Provider and accounting network calls should happen outside wallet-locking transactions. A short local transaction can record an outbox event with the financial entry. A separate delivery process can retry it. Add that machinery when reliable delivery to another system is required.

Before any rollout, define authentication and per-client authorization, separate import and reporting roles, agree retention and backup policies, and test restore and daily reconciliation. Refunds, reversals, chargebacks, tax documents, exchange rates and payment-provider fees need explicit business decisions. The current charge endpoint spends wallet funds and does not model those operations.
