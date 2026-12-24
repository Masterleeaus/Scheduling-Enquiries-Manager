# Local customer portal sign-in request protection

The sign-in request handler recognizes POST and verifies its form nonce before counting an attempt. One site's address counter permits at most five accepted attempts until 600 seconds have elapsed since the last accepted attempt. Each accepted attempt atomically increments the count and refreshes the expiry; a refused attempt does not extend the window. A separate per-email fixed-window limit remains unchanged. Limited requests receive the same neutral response as a valid request for an unknown address, before any email lookup or send.

## Existing installations

A counter left by the old transient-based implementation is treated conservatively during upgrade. Any present legacy counter, including a malformed value, blocks remaining attempts without refreshing its expiry. For a normal legacy counter this temporary hold is at most the remainder of its original 600-second lifetime. Even a visitor who used fewer than five attempts may need to wait that long. Once the old transient expires, the new atomic counter begins; a previously capped visitor cannot gain another five attempts immediately after the upgrade.

The old implementation writes only positive integer counts; WordPress returns false for a missing or expired transient. Do not manually reset active counters during upgrade. Upgrade with the old PHP workers quiesced as usual, so no old request can write a fresh transient after the new code begins. No customer or booking records are changed. All rate counters remain in the local WordPress store.

## Verification

The installed disposable WordPress test `tests/runtime/portal-ip-rate-wp-tests.php` checks positive, capped, malformed and expired legacy counters, a forged nonce, real two-connection contention for the fifth slot, staggered expiry semantics and unchanged fixed-window behavior. It denies and counts all mail and HTTP attempts. The unit test models the same counter SQL predicates without requiring a database; actual installed WordPress matrix results are required separately.
