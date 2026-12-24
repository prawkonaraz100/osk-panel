# 601. Calendar — find genuinely free driving-lesson windows

## Operational gap

The availability workspace can filter and compare already-published slots, but it does not help the office discover candidate windows directly from the instructor's recurring work schedule and the current resource claims. Staff must switch between the instructor planner, resource filters and existing slot projections to find a workable time.

## Intended behavior

- The office selects a date range (maximum 90 days), lesson duration (30/45/60/90/120 minutes), and optional instructor, vehicle, location and student.
- The server returns candidate intervals inside the selected instructor's effective weekly work schedule, intersected with any configured resource availability where such availability is represented by the existing domain.
- Candidate windows exclude every current overlapping claim for the selected instructor, vehicle and location. When a student is selected, the projection also excludes that student's current overlapping claims.
- The search uses half-open intervals [start, end), organization IANA timezone, and canonical UTC instants. Ambiguous/nonexistent local times at DST boundaries are handled by the existing timezone rules; candidates are never fabricated by shifting a local time silently.
- Results are suggestions only. Search does not create availability slots, reservations, claims, calendar events, training sessions or waitlist offers.
- The existing create/book/reschedule command remains the final authority and rechecks every claim transactionally. A result can become stale immediately after it is read.
- The response is bounded and deterministic: stable ordering by start, then instructor/resource identifiers; explicit truncation metadata; maximum 100 candidates per request.
- The UI clearly distinguishes calculated free windows from published/bookable slots. It must not present a suggestion as a reservation or guarantee of availability.

## Safety and authorization

- Reuse existing tenant-scoped calendar and resource visibility authorization; do not introduce permission codes, role changes or automatic grants.
- Student selection is optional. When supplied, the server resolves the student in the active organization and enforces the caller's existing student scope.
- Do not expose student identity in broad resource availability results. Student-specific results are only visible under the existing authorized student scope.
- No new external provider, messaging channel, SMS, e-mail, push, payment or paid service.
- No automatic scheduling, rescheduling, cancellation, publishing, booking or learner contact.
- No production/demo operations, PKK/PWPW changes or automatic OSK activation. CRM remains NOT FOR RELEASE; A17 remains OPEN and A21 remains BLOCKED_EXTERNAL_EVIDENCE.

## Implementation and verification requirements

- Define the request/response contract in OpenAPI and required-operations traceability before exposing the endpoint.
- Feature tests on PostgreSQL cover tenant isolation, instructor schedule boundaries, vehicle/location/student claim conflicts, half-open adjacency, stale-result semantics, maximum range/result limits, stable ordering, and DST transitions in at least two IANA zones.
- Concurrency tests prove that search is read-only and that a subsequent create still rejects a claim inserted after the search.
- Chromium E2E covers the complete office workflow, filters, empty results, truncation, timezone rendering and clear distinction from published slots.
- Unit tests cover interval generation and DST edge cases.
- Update the calendar operator documentation and traceability map.
- Implementation CI and API Contract Gate must both be SUCCESS on the exact same final commit SHA before the PR can be marked Ready or merged.

## Implementation status

The branch now contains a read-only server projection, authenticated GET route, OpenAPI/required-operations registration, tenant-scoped office panel, operator documentation, PostgreSQL feature tests and Chromium workflow coverage. The service reads weekly instructor templates, instructor absences and active resource claims; it does not persist schedule data.

The acceptance suite includes DST boundary coverage in America/Los_Angeles, assigned-student and assigned-location scope assertions, and cross-tenant rejection for instructor/student filters. The assigned-scope tests prove that a staff member sees only candidates derived from the students or locations linked to that staff profile; unassigned and foreign-tenant identifiers fail closed. Search results are suggestions only; every scheduling write remains subject to the existing transactional claim boundary. **Accepted in PR #580** on final head `e9e83bc1f34c6775810e34185c6acfe104345040`: [Implementation CI run 51544553803](https://github.com/prawkonaraz100/osk-panel/actions/runs/51544553803) and [API Contract Gate run 51544553765](https://github.com/prawkonaraz100/osk-panel/actions/runs/51544553765) both completed SUCCESS on that identical SHA. Squash merge: `dadb2245fcaa2f0b01dde0232a8e0f2f7ee7bc8e`.


## Odbiór zakresów i konfliktów

Weryfikacja PostgreSQL rozdziela konflikty instruktora, pojazdu, lokalizacji i kursanta, tak aby konflikt instruktora nie maskował zajętości pozostałych zasobów. Osobny przypadek potwierdza wykluczanie nieobecności instruktora bez tworzenia `training_sessions` ani `calendar_resource_claims`. Testy uprawnień obejmują `calendar.view:own`, `calendar.view:assigned_students` i `calendar.view:assigned_locations`; filtry dla nieprzypisanych i obcych tenantowo identyfikatorów kończą się not-found. Są to wyłącznie testy syntetyczne; endpoint pozostaje projekcją tylko do odczytu.


## Diagnostyczny preflight zajętości

Wynik wyszukiwarki obejmuje także ograniczoną projekcję terminów zajętych/niedostępnych (blocked_windows). Dla każdego okna serwer zwraca kody przyczyn: zajęty instruktor, pojazd, lokalizacja, kursant lub nieobecność instruktora. To diagnostyka oparta o tenant-scoped claims i konfigurację nieobecności, a nie rezerwacja ani gwarancja dostępności. UI rozdziela propozycje wolne od zajętych i pokazuje przyczyny. Błąd pobrania ma jawny przycisk „Ponów”; stan pusty rozróżnia brak okien od listy samych terminów zajętych.

Nie zmienia się zapis jazdy: istniejący command nadal ponownie sprawdza konflikty w transakcji i pozostaje źródłem prawdy. Nie dodano uprawnień, automatycznego przypisywania ani nowych tabel.


Wynik diagnostyczny odróżnia także okno wynikające wyłącznie z tygodniowego szablonu od przedziału w całości pokrytego aktywnym, opublikowanym AvailabilitySlot. Flaga published_window jest tylko informacją o publikacji; nie zmienia statusu rezerwacji ani nie omija ponownej walidacji przy zapisie.
