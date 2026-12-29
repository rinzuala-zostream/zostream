# ISP bandwidth partners and sub-branches

An existing **Bandwidth Only** branch is the parent bandwidth partner (A). Create a branch with type **Sub-branch — partner sharing**, choose A, set **Parent A share (%)** (60 means A 60%, B 40%), assign its router and available packages, then assign B's panel users using the existing **Branch operator** role. A and B can use the same router.

Run the normal database migrations before serving the updated application. The additive migration is `2026_12_29_000001_add_isp_partner_sharing.php`. It creates no service charges or settlements for existing customers. A populated standard branch cannot be silently converted to a sub-branch, and a sub-branch with customers or financial history cannot be reparented or converted. Configure a new sub-branch for new service instead. History is retained when an administrator deletes a customer or panel user.

If an earlier MySQL attempt failed because the allocation unique-index name was too long, deploy the corrected version of this same migration and rerun it. MySQL may have retained the tables and branch columns from the failed attempt. The corrected migration preserves them, adds the short allocation unique index, and fills in missing allocation foreign keys without duplicating existing constraints. No table deletion or rollback is needed:

```sh
php artisan migrate --path=database/migrations/2026_12_29_000001_add_isp_partner_sharing.php --force
```

## Customer service and sharing

- Creating an active B customer records the first 30-day inclusive service period and sharing snapshot. A suspended customer gets its initial record when first activated. Router-device purchases retain their existing separate payment flow.
- B uses **Partner sharing → Renew 30 days** rather than customer payment checkout. An early renewal starts the day after the existing expiry; an expired customer's new period starts today. Changing to a different package requires the current service to expire. Renewal keeps manual suspension intact.
- Each period shares the full package price without OTT deduction. Price, percentage, customer identity and package name are snapshots; later settings changes affect new periods only.
- Service records represent value owed between B and A, not cash received from customers. The operating assumption is that B collects customer money and settles A's share. There is no automatic customer-payment gateway order, automatic renewal, historical backfill, daily charge, proration, or refund on suspension/deletion.
- A renewal submission has a unique request key, and a customer cannot receive duplicate records for the same period end. Replaying the same submission does not extend service again. A deliberate subsequent renewal creates another service period.
- Monthly reporting groups full periods by their start month, rather than prorating across months. All-time settlement balances remain independent of the selected reporting month.

## Settlement and permissions

B submits the amount paid to A with a unique payment reference. Pending submissions reserve available balance but do not reduce the amount owed. A or a ZoStream administrator confirms receipt or rejects it; rejection requires a note. Confirmation allocates the amount to the oldest unpaid service shares first. Repeated confirmation and repeated identical submissions do not duplicate the settlement. Confirmed decisions cannot be edited or deleted through the portal.

The **Partner sharing** page scopes B to its own records and A to its immediate sub-branches. A can inspect customer/service/settlement reports, suspend or restore a downstream customer or entire B branch, and review settlements. A cannot create B service renewals, submit B settlements, change sharing percentages, or access unrelated branches. B cannot clear its branch-level suspension or review its own settlements. ZoStream administrators configure parent relationships, rates, routers and packages. Reasons and actor snapshots are retained for control actions, with service and settlement audit history.

The workspace has separate **Overview**, **Customers**, **Service periods**, **Settlements** and **Activity** views. Select the sub-branch under its parent and choose a service start month at the top. The month applies to service reports; the settlement balance and settlement history span all months. Customer search opens the Customers view. Renewal and access controls expand only when selected, and pending settlements can be reviewed in the Settlements view. Settlement status filtering does not change the all-time balance.

On the administrator's **Customers** page, **Parent bandwidth partner** includes customers assigned directly to A and customers in A's immediate sub-branches, even when other branches share the same router. Combine it with **Branch** to select one sub-branch. Pagination, filtered CSV export and bulk RADIUS sync retain this scope. Branch operators remain limited to their own assigned branch; submitting a parent filter does not expand their access. Directory summary totals continue to describe all customers accessible to the signed-in account.

## Access enforcement

A's existing bandwidth invoice is the only upstream bandwidth invoice; B does not receive another bandwidth invoice. Access is rejected if A has any overdue unpaid bandwidth invoice, B has a manual branch suspension, the customer is suspended, or its validity has expired. Clearing one block does not override the others. Unsettled A/B sharing alone does not automatically block internet.

The existing scheduled `isp:bandwidth-billing` command reconciles A and its sub-branches, including retrying failed router disconnects. Paying or changing the due date of A's invoice also reconciles B immediately. Keep the existing scheduler running. RADIUS rejects affected logins before attempting router disconnects; router outages retain retry state.

## Validation

`php vendor/bin/phpunit --filter 'Isp|ZoStreamComplimentaryAccessTest'`

Partner coverage is included in `tests/Feature/IspBandwidthBillingTest.php`, alongside the original bandwidth billing regressions.
