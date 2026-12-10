# Learner booking global emergency switch

`LEARNER_BOOKING_ENABLED` is a platform-wide emergency kill switch, not an organization rollout switch. Its configuration default is `false`; absent environment configuration must keep learner booking disabled. Setting it to `false` disables learner booking for every organization without changing any organization's stored preference. Setting it to `true` only removes the global block; each OSK must still explicitly opt in through `organization_settings.preferences.learner_booking.enabled=true`.

The effective authorization decision is the conjunction of the global switch and the current organization's explicit opt-in. The conjunction is enforced by the learner course scope resolver and the shared feature-access service used by the learner workspace, PWA manifest/service worker and staff publication API/service. Learner booking reads and writes re-resolve the learner's own active course and organization; staff publication checks the active membership's organization. A disabled organization must not be made eligible by the global switch.

Test environments may explicitly set `LEARNER_BOOKING_ENABLED=true` to exercise opted-in synthetic organizations. This is an environment-specific test override and does not change the default configuration. Production/demo environments must not inherit that test override.

## Booking notifications

The current notification center is a generic staff-facing projection. This repository state does not yet contain a learner-booking notification producer or a booking-notification delivery worker. Therefore no booking notification is currently emitted, and this change does not claim delivery behavior is implemented. The upcoming booking-notification stage must check the same effective organization access both when creating the event and immediately before delivery, so disabling the OSK or global switch suppresses pending booking notifications. Existing unrelated OSK notifications must remain unaffected.
