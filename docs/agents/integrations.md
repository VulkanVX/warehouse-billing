# Integration boundaries

[Start here](../../agents/README.md) · [Service operations](operations.md) · [Payment rules](decisions.md#how-payments-stay-consistent)

These are design options for a future deployment. The repository has no provider clients or bank credentials. Confirm the interfaces, contracts and identifiers available at the warehouse before choosing an adapter. Keep provider-specific rules in adapters so external systems need only the [API contract](../openapi.yaml) or an agreed import or export format. They do not need to run TPE workers.

| System | Possible handoff | Controls before rollout |
|---|---|---|
| Equinox WMS | An import adapter maps warehouse customer and order identifiers to local rows. Map the agreed receipt event to `arrived` and route ambiguous or corrected events to review. | Deduplicate source events, handle late delivery and agree which system owns amount and status. Lock affected clients in ID order for changes. Preserve invoiced lines and design corrections separately. |
| Montonio | A payment adapter receives a provider notification, verifies it using the contracted integration and confirms the final payment state, amount, currency and customer. Only then request a top-up. | Do not credit a browser redirect. Derive a stable payment key from the confirmed transaction. Replay it on delivery retries, retain the provider reference and reconcile against settlements. |
| Swedbank | An importer could consume an agreed account statement export or authorised bank feed. Match booked incoming EUR entries to customer references before posting. | Deduplicate statement entries across overlapping exports. Quarantine ambiguous matches. A bank payout for an already credited provider transaction belongs to settlement reconciliation, never a second top-up. |
| Accounting or ERP | Export issued invoices, linked order IDs, wallet entries and settlements with stable record IDs through a versioned export or transactional outbox. | Record the export watermark and destination acknowledgements. Retry by stable ID. Check journal totals, unmatched cash and open invoices. Agree tax, numbering, corrections and period close with the accounting owner. |

## Example of a retried payment

1. Verify the provider's final transaction and map it to one local customer. Store a unique mapping from the source, merchant account and payment identifier to the customer, EUR amount and posting key. A second notification for that payment may have a different delivery identifier.
2. Send `POST /clients/{id}/top-up` with the stable `Idempotency-Key`. A payment may settle open invoices immediately. Use the returned balance and `settled_invoice_ids` to explain the result.
3. If confirmation is lost, retry the same operation, customer, amount and key. Compare the stored result before marking the import complete. Escalate conflicting mappings or a business decline. A new key could post a second credit.
4. Reconcile booked cash separately from wallet credits. For a provider payout covering several customer payments, match the component transactions and investigate differences such as fees.

In both engines, the [local receipt](../../stacks/traditional/app/Accounts/AccountWrite.php) is scoped to one customer. It cannot catch the same provider transaction accidentally routed to a different customer. That is why the external mapping needs its own uniqueness check.

## Deployment boundaries

A client can keep its existing application stack and call the HTTP API. The order importer needs its own [write contract](operations.md#warehouse-writes). On TPE it must leave the derived arrival ranges and invoice lists to PostgreSQL.

Keep provider and accounting network calls outside wallet-locking transactions. A future transactional outbox could save an event with the financial entry and let a separate process deliver it. This adds storage, monitoring and retry handling. The recipient still needs a stable record ID for deduplication.

The [local deployment](operations.md#api-examples) has no authentication. Keep the demo isolated from company data. Before any rollout, define authentication and per-client authorization, separate import and reporting roles, agree retention and backup policies, and test restore and daily reconciliation. Refunds, reversals, chargebacks, tax documents, exchange rates and payment-provider fees need explicit business decisions. The current charge endpoint spends wallet funds and does not model those operations.
