# BROWSER-E2E-001 — browser runtime foundation

Status: CANDIDATE / CI validation required. Tracking issue #110 remains open.
Base: 9f05772ef4eaf14a931486a93d605aad7bb24f3f (main).

## Scope

- Playwright Chromium against built Vue assets and real Laravel HTTP, PostgreSQL, Redis and the existing Compose Moto S3 emulator.
- Fresh isolated Compose job, controlled migration helper, existing reference/sample seeders, no production data, no mocked API, real session and CSRF behavior (APP_ENV=local, not testing).
- One worker, no retries, fresh browser context per test, loopback servers only; one additional server disables sample discovery to exercise the fail-closed UI without pretending to be production.
- Four initial scenarios: anonymous dashboard rejection, real sample Terms discovery / registration / no implicit login / explicit login / dashboard projection, neutral forgot-password response, unavailable Terms.
- Browser gate runs in Implementation CI on pull requests and main pushes; release artifact depends on it. HTML/JUnit, screenshot, trace and video failures are CI artifacts (synthetic data only).
- Playwright dependency graph is pinned in the isolated test package with registry-generated integrity fields. The browser job also enforces `npm audit --audit-level=high`.

## Candidate validation and dependency remediation

- CI #750 (`46959186353`, candidate `6cdec795a082196927a2f1fb03099d90e3259d54`): Chromium 4/4 PASS (5.8 s), PostgreSQL 389 tests / 6444 assertions, restore PASS, contracts/secret scan/backend PASS. Frontend lint/typecheck/build PASS; root npm audit FAIL (1 critical, 3 high, 9 moderate).
- Registry-generated locks from temporary CI #751 (`46961856341`, job `143751821749`): Vite 8.4.1 and typescript-eslint 8.74.0, transitive remediation through npm audit fix without --force. Candidate root audit PASS at unchanged high threshold (2 moderate findings remain); lint/typecheck/build PASS. Browser lock regenerated with integrity fields; browser npm audit reports 0 vulnerabilities. Temporary export job removed; acceptance requires full CI on the committed candidate, not merely the generated locks.

## Traceability

| Authority | Runtime | Browser evidence |
| --- | --- | --- |
| specs/design/auth-registration.yml; docs/231-registration-ui-001-closure.md | /register; sample Terms discovery; POST /api/v1/auth/register | register / no implicit session / disabled registration |
| docs/228-auth-recovery-ui-authority.md; docs/229-auth-recovery-ui-001-closure.md | /login; /forgot-password; POST auth/login and password/forgot | browser login, anonymous redirect, generic recovery acknowledgement |
| specs/screens/main-dashboard.yml; docs/74-main-dashboard.md | GET /api/v1/dashboard; tenant-authorized projection | real authenticated empty dashboard |

No domain, migrations, public APIs, app components, pricing, RBAC, PKK/PWPW provider routes or integration changes. Existing policy and integration tests remain mandatory. No production evidence is claimed.

## Local reproduction (disposable checkout only)

Use PHP 8.5, repository Node version and Docker. Do not use a populated local database or shared production infrastructure; ensure the Compose ports are free. Start from an empty Compose volume and a fresh checkout.

    composer install
    npm ci
    npm run build
    cp .env.example .env
    php artisan key:generate
    docker compose up -d --wait
    export OSK_BROWSER_E2E=1 APP_ENV=local SAMPLE_DATA_ENABLED=true MAIL_MAILER=array
    php tests/Browser/bootstrap.php
    cd tests/Browser
    npm ci --omit=optional
    npx --no-install playwright install chromium
    npm test
    cd ../..
    docker compose down -v

The final cleanup deletes the disposable volumes. Do not run it against an existing development or production Compose project. Recreate the disposable runtime before rerunning mutating scenarios. CI runs on a fresh isolated runner.

## Remaining #110 work

Full reset happy path with safe test mail transport and verified synthetic identity; settings, student/course/manual local PKK, learning access, both checkout flows, histories, exam and formal document flows; permissions, cross-tenant and idempotency browser coverage; defects found by E2E; final RC. Production Terms and #106 external evidence remain outstanding. PKK/PWPW remains FROZEN_UNTIL_EXPLICIT_UNFREEZE.
