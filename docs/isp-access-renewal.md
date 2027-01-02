# ISP activation and renewal

ISP activation/renewal starts a new period ending 30 days from the action date, even if the old period still has time remaining. An explicit activation/renewal restores customer status to active. Branch invoice and suspension blocks still apply to internet access.

Standard branch operators have no expiry picker. Bandwidth Only customers can activate/renew directly with the default or an optional expiry. Sub-branch renewals offer the same expiry choice and continue recording partner sharing. Replaying a renewal request or verified payment does not issue another renewal.

When the package includes Zo Stream, mobile and TV benefits use plans 22 and 24 and end on the customer's selected internet expiry date. Without a valid phone, internet can continue and the panel shows a warning; no Zo Stream benefit is activated. Cashfree requires a payer phone: an operator phone can be used for checkout without associating the customer with that phone's streaming account. Alternatively, record a payment already received using the appropriate manual method.

Streaming access uses one effective subscription per user and device type. The hidden `isp_access` state stores the independently purchased period and a benefit entry for each linked ISP customer. The effective expiry covers whichever valid source lasts longer; an active paid plan retains its quality. A source audit in `n_subscription_grants` uses `isp_customer:<customer ID>` and kind `isp`. Sharing a phone does not create another active mobile/TV subscription.

ISP suspend/expiry removes only that customer's benefit, then recomputes the same subscription from paid access and any remaining ISP benefits. Paid purchases and QR bonuses extend independently purchased time, rather than adding days onto an ISP expiry. Internet-only package changes and removal/change of the customer phone also remove that customer's old benefit. The subscription API never exposes source metadata.

The midnight `isp:suspend-expired` schedule enforces internet expiry. `isp:reconcile-streaming-access` runs every minute to switch back to the ISP plan when a shorter paid period expires, or disable access when every source has expired. Device-specific subscription reads also reconcile managed access. Ordinary subscriptions without ISP state retain their existing lifecycle. Verified payment replays and customer Sync can retry activation without renewing the internet period again.

Legacy complimentary access is adopted only when ownership can be verified. Historical rows already merged with paid access retain the previously authorized period; new source boundaries are recorded separately so future ISP revocation cannot remove paid access.

Deploy all three `2027_01_02_*` migrations before using the new flow. They allow distinct renewals sharing an expiry date (request keys still deduplicate submissions), index ISP ownership lookup, and add source tracking to the shared subscription. The source metadata migration deliberately retains its data on rollback. No production database migration or deployment is performed by this source change.
