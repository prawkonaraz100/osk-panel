# OSK Panel — Core V1 application and clean-room specification

Repozytorium zawiera działającą aplikację Laravel + Vue oraz jej canonical specs,
testy, migracje i production-readiness tooling dla własnego panelu administracyjnego
OSK PrawkoNaRaz.

Projekt pozostaje clean-room: mapujemy klasę procesów biznesowych i wymagania,
ale nie kopiujemy kodu, layoutu, assetów ani chronionej implementacji innych produktów.

## Stan operacyjny — 2026-12-08

Core V1 oraz minimalna productization UI (#110) są zamknięte w repozytorium. Aktualny zweryfikowany main: `b340c727ebbf8de6709add61b9b96c30dc5df6a3`, [CI #799](https://github.com/prawkonaraz100/osk-panel/actions/runs/47121514789) 7/7, 399 testów PHP i 26/26 Chromium. Pakiet istnieje, ale nie jest to dowód wdrożenia. #146 (teoria i bezpieczna obsługa konfliktu) jest zielonym, niescalonym Draft PR. Bieżące demo pozostaje niezweryfikowane z powodu braku dostępu do hosta. Produkcja pozostaje zablokowana przez #106. Kierunek rozwoju: [kompleksowy CRM i centrum zarządzania OSK](docs/product-roadmap-crm.md), bez AI na obecnym etapie; automatyzacja regułowa i raportowanie pozostają w zakresie. Poniższe wrześniowe sekcje zachowują kontekst historyczny; bieżące dowody grudniowe są w [dokumencie 227](docs/227-current-project-status-authority.md).

## Historyczna baza — 2026-09-15

**Core V1 repository jest implementacyjnie zamknięty.**

Canonical publication branch:

`main`

Canonical branch jest `main`. Dokładny bieżący HEAD należy odczytywać z refa `main`; nie utrzymujemy samoreferencyjnego „current HEAD” wewnątrz pliku, bo każda zmiana dokumentacji zmieniałaby ten SHA.

Najnowszy w pełni zweryfikowany accepted `main` runtime baseline przed tym closure-only sync:

`a9d96553caff3a6b6d3955c224627451a4effd14`

Implementation CI #747 (`35022787325`): **6/6 PASS**. API Contract Gate #548 (`35022787327`): **PASS**.

- backend-quality: PASS,
- frontend-quality: PASS,
- contracts-and-traceability: PASS,
- secret-scan: PASS,
- PostgreSQL runtime + migrations: PASS,
- immutable release artifact: PASS,
- runtime suite: **389 tests / 6444 assertions**,
- deterministic restore: **122 -> 122 PASS**,
- release archive SHA-256: `60e1686b033facdd52bfd368210f59fa6d337b355b608ada72bc4c8b8df0c546`.

Repository branch cleanup z 2026-09-15 jest zamknięty **PASS**: zweryfikowany
snapshot zachował historię, usunięto 287 historycznych refów, a aktywne branche
zredukowano z 289 do dwóch: `main` i
`archive/branch-snapshot-2026-09-15`.

Repository-owned production substrate jest kompletny, ale **produkcja nie jest jeszcze
udowodniona jako gotowa**. Realny go-live pozostaje:

`GO_LIVE_STATUS=BLOCKED_EXTERNAL_EVIDENCE`

Target evidence jest śledzone w GitHub issue #106 i wymaga rzeczywistego środowiska
produkcyjnego, backup/PITR, object restore, secrets injection, monitoringu, paging,
scheduler proof i release smoke.

PKK/PWPW pozostaje:

`FROZEN_UNTIL_EXPLICIT_UNFREEZE`

i **nie jest wymagane do uruchomienia Core service**. Formalny `CourseEnrollment` nadal posiada lokalną, course-scoped identity PKK wprowadzaną ręcznie. Zamrożenie dotyczy importu z PWPW, live calls i provider-specific operacji/integracji, nie lokalnego modelu numeru PKK.

Aktualne luki produktowe po audycie kodu nie dotyczą już modelu domenowego ani
podstawowego backendu.

Ukończone w productization:
- **AUTH-RECOVERY-UI-001** — login, forgot-password i reset-password są częścią accepted runtime od `d6b2089903ac830581b8606914cd484f1207dee2`; PR #111, accepted CI #665 = 6/6 PASS.
- **REGISTRATION-UI-001** — `/register` jest częścią accepted runtime od `da8b5c35590c77f512a17e21f1e173bce46a6088`; PR #123, accepted CI #733 = 6/6 PASS. UI korzysta z istniejącego backendu i nieprodukcyjnego sample Terms discovery bez hardcodowania wersji regulaminu. Produkcja nadal wymaga realnego, opublikowanego i wersjonowanego regulaminu/authority.
- **LICENSE-PURCHASE-UI-001** — `/licencje/wykup` jest częścią accepted runtime od `394c24d73eb7514e68f4996342b769f4a35b432c`; PR #125, accepted CI #738 = 6/6 PASS. Checkout nie wysyła cen z przeglądarki, używa server-authoritative product projection/order create i pozostawia provider-specific payment runtime jako deferred.
- **ORGANIZATION-SETTINGS-UI-001** — provider-neutral `/ustawienia` jest częścią accepted runtime od `4006607dd2aecdc6fabb97a34ba5edf40d07729b`; PR #113, accepted CI #675 = 6/6 PASS. PKK pozostaje zamrożone, e-mail read-only; development ma jawny sample Terms resolver, natomiast produkcyjne odtworzenie dokładnej treści regulaminu nadal wymaga realnego versioned document resolvera/authority.
- **INTERNAL-EXAM-PURCHASE-UI-001** — `/egzamin-wewnetrzny/wykup` jest częścią accepted runtime od `a9d96553caff3a6b6d3955c224627451a4effd14`; PR #127, accepted CI #747 = 6/6 PASS, API Contract #548 = PASS. Checkout korzysta z `GET /api/v1/internal-exam/purchase-offer` i `POST /api/v1/internal-exam/orders`, nie wysyła cen z przeglądarki, nie hardkoduje obserwowanych 1,23 PLN/62,73 PLN ani niezweryfikowanego slidera/max quantity. `SAMPLE-INTERNAL-EXAM` = 2,00 PLN pozostaje jawnie developerski i zabroniony w produkcji.

Pozostałe luki produktowe:
- produkcyjny realny/versioned Terms authority dla rejestracji,
- browser E2E dla głównych golden paths i naprawy wykryte przez te ścieżki,
- finalny immutable release candidate po E2E,
- realny deployment i external production evidence.

Bieżący status authority: **`docs/227-current-project-status-authority.md`**.

## Authority dla dalszej pracy

1. `AGENTS.md`
2. `docs/227-current-project-status-authority.md` — bieżący status wykonania
3. `specs/current-project-status.yml` — machine-readable status
4. `specs/implementation-baseline-v1.yml` — canonical zakres/inwarianty Core V1
5. właściwe `specs/legal/*.yml`, `specs/design/*.yml`, `specs/screens/*.yml`
6. nowsze closure/authority docs dla konkretnego gate

Dokumenty takie jak `docs/10-gap-register.md`, `docs/71-admin-osk-module-mapping-status.md`
oraz historyczne sekcje closure w baseline zachowują kontekst decyzji z wcześniejszych
etapów. Nie są bieżącą listą otwartych P0/P1.

## Struktura repo

### `specs/legal/`
Reguły formalne/prawne zweryfikowane dla własnego produktu, m.in.:
- ewidencja kursanta,
- 45 min teorii / 60 min praktyki,
- zwolnienia z teorii,
- wymagania egzaminu wewnętrznego.

### `specs/design/`
Jawne decyzje naszego produktu w miejscach, gdzie nie kopiujemy nieobserwowalnego zachowania konkurenta, np.:
- lifecycle egzaminu,
- student finance ledger.

### `specs/screens/`
Najbardziej szczegółowe machine-readable mapy bieżących ekranów audytowanego panelu.

### `docs/17-...` i późniejsze
Dokumenty screen-level i decyzje architektoniczne wynikające z audytu.

### `docs/01-16`
Starsze dokumenty ogólne i historyczny kontekst. Nie są nadrzędne wobec nowszych screen/legal/design specs.

## Zasady clean-room

Nie kopiujemy:
- kodu HTML/CSS/JS,
- backendu/API konkurenta,
- logo,
- grafik,
- treści marketingowych,
- layoutu pixel-perfect,
- chronionych assetów.

Mapujemy:
- usługi biznesowe,
- role i uprawnienia,
- ekrany i przepływy,
- pola/akcje/statusy,
- state machines,
- zależności między modułami,
- wymagania bezpieczeństwa i zgodności.

## Architektura docelowa

- Backend: Laravel,
- Frontend: Vue,
- DB: PostgreSQL,
- Cache/queue: Redis,
- Storage: S3-compatible,
- background jobs: Laravel Queue,
- obecny frontend runtime: Vue 3 + cienka warstwa `fetch`/API,
- Vue Query/TanStack Query i Pinia pozostają opcjonalnym kierunkiem ewolucji, a nie aktualnie zainstalowanym wymaganiem.

Architektura domenowa musi pozostać niezależna od komponentów Vue.

## Fundamentalne inwarianty

- pełna tenant isolation po `organization_id`,
- permission-based RBAC egzekwowany na backendzie,
- krytyczne operacje audytowane,
- brak hard-delete historii formalnej/finansowej,
- PKK powiązane z konkretnym `course_enrollment`,
- godziny bieżącego OSK wynikają z ewidencji zajęć/ledgera,
- formalny egzamin wymaga trwałego kursanta i kursu,
- egzamin core v1 konsumuje sztukę przy rozpoczęciu zgodnie z `specs/design/internal-exam-lifecycle.yml`,
- cofnięcie nieaktywowanej licencji atomowo przywraca dokładnie jedną sztukę inventory,
- money nigdy jako float,
- zmienne języki/kategorie/ceny/parametry są konfiguracją, nie hard-code.

## Dokumenty startowe dla developera/Codex

1. `AGENTS.md`
2. `specs/implementation-baseline-v1.yml`
3. właściwy `specs/legal/*.yml`
4. właściwy `specs/design/*.yml`
5. właściwe `specs/screens/*.yml`
6. `docs/71-admin-osk-module-mapping-status.md`
7. `docs/05-domain-model.md`
8. `docs/06-api-contract.md`
9. `docs/07-architecture.md`
10. `docs/08-security-compliance.md`
11. `docs/13-acceptance-criteria.md`

## Dokumenty statusowe

- `docs/02-screen-inventory.md` — skonsolidowany inwentarz ekranów,
- `docs/10-gap-register.md` — historyczny snapshot luk; bieżące luki są w `docs/227-current-project-status-authority.md` i `specs/current-project-status.yml`,
- `docs/71-admin-osk-module-mapping-status.md` — historyczna gotowość mapowania/evidence, nie bieżący status implementacji,
- `docs/81-developer-consolidation-plan.md` — historyczny, zakończony plan konsolidacji,
- `docs/227-current-project-status-authority.md` — bieżący status implementacji/backlog/freeze,
- `specs/current-project-status.yml` — machine-readable bieżący status,
- `docs/230-documentation-code-consistency-audit.md` — ostatni audyt zgodności dokumentacji z kodem/runtime.

## Ważne rozdzielenia domen

- `student` ≠ `learning account`,
- `course enrollment` ≠ licencja,
- `course enrollment` ≠ egzamin,
- `student finance` ≠ zakupy OSK na platformie,
- `license inventory` ≠ `license assignment` ≠ `license activation`,
- `exam inventory/reservation` ≠ `exam attempt`,
- typ pracownika ≠ permission,
- lokalizacja ≠ adres organizacji.

## Zasada dla dalszej pracy

Każda kolejna zmiana powinna aktualizować najbliższy właściwy spec (`legal`, `design`, `screen`) oraz baseline, jeżeli zmienia inwariant core. Nie dopisujemy nowych wymagań wyłącznie do starego dokumentu agregującego.
