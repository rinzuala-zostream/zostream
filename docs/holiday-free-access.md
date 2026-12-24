# December 2026 free viewing

Published, enabled non-PPV movies and episodes can stream without a subscription
from **December 25, 2026, 00:00:00 IST** until **January 1, 2027, 00:00:00 IST
(exclusive)**. The interval is fixed in `HolidayFreeAccess`; it does not recur.
Only the server clock in `Asia/Kolkata` determines eligibility.

`PLAYBACK_HOLIDAY_FREE_ENABLED` defaults to `true`. Set it to `false` and rebuild
the Laravel configuration cache to stop the offer early. The PHPUnit environment
disables it by default; offer tests explicitly enable it and freeze time.

## Behavior

- Public catalog read responses project `isPremium` / `premium` to `false` after
  reading the original catalog/cache data. Original database and cache flags are
  retained, so newly loaded responses revert automatically at the deadline.
- Admin routes, admin clients, catalog editing, billing, subscriptions, channel
  access, and offline download licences retain their existing behavior.
- PPV flags, prices, rentals, and device ownership requirements are unchanged.
  Episodes in PPV seasons and episodes with missing seasons do not receive the
  promotional subscription exemption.
- Stream start independently checks the offer against database content flags.
  It still requires an identified user and registered device. Blocked devices
  are rejected for every stream, including free streams.
- Promotional streams are stored without a subscription. A later heartbeat
  re-reads their original content flags and rejects premium access after expiry;
  a new stream then requires the ordinary subscription entitlement.
- Catalog responses use `private, no-store`. Existing internal caches retain
  original premium flags and cannot prolong the offer.

## Deployment and verification

Deploy the changed PHP files and rebuild the production configuration cache
(`php artisan config:cache`). No migration, premium-flag update, subscription
grant, scheduled job, or client release is required for the catalog/start policy.
If a reverse proxy already caches catalog responses, purge that existing catalog
cache at rollout so clients receive the new policy immediately.

Verify a signed-in account without a subscription on movie and episode playback,
an expired subscription, PPV rentals, a blocked device, and catalog reads on each
deployed client. Refresh already-open catalog/detail screens to obtain the new
flags. Check that the server clock is correct.

The API cannot withdraw an already delivered media URL or buffered media. Clients
that do not send/enforce heartbeat requests can continue an existing playback
past midnight. Enforcing a hard stop on every media request requires expiry at
the CDN/media-delivery layer; that is not provided by this catalog/start change.
Offline access remains under its existing subscription/rental policy.

## Tests

`HolidayFreeAccessTest` covers IST/UTC boundaries, the following year's exclusion,
the disable switch, PPV aliases, PPV seasons, orphan episodes, unpublished and
disabled content, original data preservation, API middleware integration, and
admin/write/billing exclusions. `V4PlaybackSecurityTest::test_holiday_playback_and_cutoff`
exercises real stream start and heartbeat for movies and episodes, including
expired subscriptions, PPV, blocked devices, season exclusions, and expiry.
