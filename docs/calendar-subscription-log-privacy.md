# Calendar subscription credential handling

Calendar subscription URLs are bearer credentials. The feed controller removes the token from request query data and server URI fields before database processing. This is defense in depth, not a guarantee of upstream log redaction; middleware, cached URI values, web servers, proxies, CDN and APM may observe the original URL before the controller.

## Deployment prerequisite

Do not expose subscriptions to real users until the deployment operator verifies that every access-log and telemetry layer omits query strings for `/calendar/subscriptions/` and does not capture subscription issuance response bodies. Use a disposable synthetic credential, exercise successful and rejected requests, inspect logs at every layer, and rotate or revoke the credential afterward. Preserve request paths, status codes and timings for diagnostics without credentials. Never paste real subscription URLs into tickets or logs.

This change does not modify production or demo infrastructure. External calendar providers may retain URLs and cached events; revocation blocks subsequent requests, not previously downloaded copies.
