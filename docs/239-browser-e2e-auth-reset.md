# BROWSER-E2E-AUTH-RESET — full password recovery golden path

Status: CANDIDATE. Base `e9f4c3b58afa9943e1660c727d9073543fd92ef9`, merged PR #134. Identical tree to exact-head candidate `81993bc4e325d384945544f99b5179c382999528` validated by CI #767 (46992630427) 6/6 PASS, 17/17 Chromium. Post-merge CI #768 (46993477432) is a prerequisite to acceptance. Refs #110.

## E2E-018
Real UI registration, initial old-password login, separate anonymous browser context requests recovery. Genuine synchronous Laravel SMTP delivery to an in-process local test mailbox, fetch the exact delivered link once, open it in Chromium, submit new password, check HTTP 200 and token-free URL. Assert previous session rejected, reuse of link 422 PASSWORD_RESET_INVALID, old password rejected and new password logs into dashboard. No token minted or extracted from cache by the test.

## Fixture and security boundaries
Registration currently leaves email unverified; docs/198 and AuthPasswordRecoveryCoreTest require a verified primary email for self-service. CLI-only eligibility fixture verifies only the exact synthetic owner in the isolated local sample DB with explicit OSK_BROWSER_E2E guard. No real email verification capability or production behavior is changed. Local SMTP sink binds to 127.0.0.1, accepts only the synthetic recipient and expected reset URL, stores only a read-once link in memory, no durable mailbox, no raw mail logs. Existing CI gates and original scenarios unchanged. Only this sensitive test suppresses screenshot/video/trace retention to keep ephemeral reset secrets out of browser artifacts; JUnit and test status remain. No production SMTP, PKK/PWPW, schema or runtime code changes.

Local checks: PHP syntax; Node syntax; local SMTP smoke using quoted-printable message and one-time read. Full real-browser result pending CI. Acceptance requires 18/18 Chromium and all required controls, following accepted post-merge 004B validation.
