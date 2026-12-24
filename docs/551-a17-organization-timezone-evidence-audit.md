# A17 — audyt dowodów strefy czasu OSK (pakiet audytowy)

**Status A17: OPEN.** Ten dokument porządkuje istniejące dowody kodowe i wskazuje luki dowodowe. Nie jest deklaracją zamknięcia A17 ani odbiorem operatora. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Zakres i źródło prawdy

- Strefa IANA zapisana w `organizations.timezone` jest źródłem prawdy dla cywilnych dat i godzin organizacji.
- Domyślna strefa nowej organizacji to `Europe/Warsaw`; ustawienie może być zmieniane przez istniejący, wersjonowany endpoint organizacji.
- Instants zdarzeń i sesji są przekazywane i utrwalane jako UTC/offset-aware wartości. Daty cywilne są interpretowane w strefie aktywnej organizacji.
- Klient nie może narzucić strefy urządzenia jako autorytetu. Widoki i zakresy dat są wyliczane dla strefy OSK.
- Nieistniejące i niejednoznaczne godziny lokalne muszą zostać odrzucone albo pominięte w generatorze; nie wolno po cichu przesuwać ich na inną godzinę.

## Dowody kodowe i automatyczne istniejące na bazowym `main`

| Obszar | Dowód PostgreSQL / backend | Dowód Chromium / frontend |
|---|---|---|
| Kontekst i konfiguracja organizacji | `CalendarEventCoreTest::test_calendar_context_returns_only_the_active_organizations_validated_timezone`; nowy test w tym PR sprawdza odrzucenie nieznanej strefy IANA, brak zapisu i odświeżenie kontekstu po poprawnej zmianie | `resources-calendar.spec.js` zmienia strefę OSK przez istniejący formularz/API i porównuje kontekst |
| Kalendarz, zakresy i raport dnia | `CalendarEventCoreTest::test_daily_plan_pdf_uses_organization_local_day_scope_and_performs_no_writes`; `::test_daily_plan_pdf_uses_23_and_25_hour_organization_local_days`; testy ICS z granicami półotwartymi i powtarzaną godziną | A17 cross-view/resource-board tests, day timeline, PDF planu dnia i ICS w przeglądarce o innej strefie |
| Cykliczne jazdy | `CalendarRecurringDrivingLessonCoreTest`: tygodniowy lokalny dzień/godzina, zachowanie wall-clock w obu kierunkach DST, odrzucenie gap/fold i atomowy brak częściowych zapisów | Chromium test serii z przeglądarką `America/Los_Angeles` i OSK `Europe/Warsaw` |
| Waitlista i preferencje terminów | `CalendarInternalWaitlistTest::test_waitlist_rejects_dst_gap_and_repeated_minutes_then_matches_post_transition_slots`; `::test_waitlist_wall_time_and_category_dates_use_organization_timezone` | A17 waitlist DST: gap/fold nie wysyła POST, poprawny termin po przejściu jest mapowany do UTC |
| Generator propozycji i dostępność | `DrivingScheduleProposalCoreTest` pokrywa pomijanie niejednoznacznych/nieistniejących okien oraz kolejne lokalne sloty po DST; availability i category validity używają daty organizacji | Chromium proposal generator, availability publication/comparison, resource overlays i mobile views w strefach urządzenia innych niż OSK |
| Dokumenty i kolejki dyspozytorskie | Backendowe projekcje i testy domenowe sprawdzają daty ważności i lokalne dni | Chromium A17 pokrywa ostrzeżenia dokumentów pracownika/pojazdu, kolejkę nieprzydzielonych jazd, tygodniową dyspozytornię, mobile instructor/vehicle oraz day plan |
| Czas pracy | Backendowe endpointy korzystają z kontekstu organizacji | Chromium `calendar work-time OSK timezone` sprawdza daty, przedziały i zapis formularza w OSK timezone |

## Dodatkowy test w tym PR

`CalendarEventCoreTest::test_organization_timezone_rejects_unknown_iana_zone_and_calendar_context_tracks_valid_changes` sprawdza ścieżkę konfiguracji, a nie tylko odczyt:
1. odczytuje bieżącą wersję ustawień organizacji;
2. wysyła nieznaną strefę `Mars/Olympus` z aktualnym ETag i kluczem idempotencji;
3. oczekuje HTTP 422 i potwierdza w PostgreSQL, że `organizations.timezone` pozostaje `Europe/Warsaw`;
4. zapisuje `America/Los_Angeles` z tą samą wersją, jeśli poprzednia operacja odrzuciła zmianę;
5. sprawdza wartość w odpowiedzi, w `calendar/context` i bezpośrednio w PostgreSQL.

Test nie zmienia ustawień istniejących szkół ani konfiguracji środowiska. Wykorzystuje syntetyczną organizację testową.

## Granice audytu — czego nie wolno uznać za udowodnione

- Automatyczne testy kalendarza, dostępności, grafiku, waitlisty, PDF/ICS, ostrzeżeń dokumentów i czasu pracy nie stanowią dowodu, że **każdy** raport finansowy/CRM, eksport lub przypomnienie w całym systemie używa lokalnej daty organizacji. Te rodziny raportów i przypomnień wymagają osobnego przeglądu wszystkich punktów wejścia i harmonogramów, jeśli są objęte formalnym kryterium A17.
- Testy syntetyczne w PostgreSQL/Chromium nie potwierdzają konfiguracji strefy, zegara systemowego, tzdata ani harmonogramu na rzeczywistym środowisku docelowym.
- Nie ma w repozytorium niezależnego, podpisanego odbioru operatora OSK obejmującego zimowy i letni czas, lokalne granice dnia oraz praktyczne scenariusze biura. To dowód zewnętrzny względem repozytorium; nie można go wygenerować kodem ani zastąpić zielonym CI.
- Nie wykonano wdrożenia ani testu na produkcji/demo, nie zmieniono strefy żadnej realnej organizacji.

## Decyzja statusowa

A17 pozostaje **OPEN**. Ten PR naprawia nieprawidłowy odnośnik traceability i dodaje test walidacji strefy IANA. Automatyczne dowody kodowe wskazane powyżej nie zastępują brakującego odbioru operatora ani pełnego audytu raportów/przypomnień poza zakresem udokumentowanych testów.

Niezależny odbiór operatora i dalsza inwentaryzacja raportów/przypomnień pozostają pozycjami do wykonania. Nie zmieniaj statusu A17 na CLOSED na podstawie tego PR. Jeśli odbiór zewnętrzny nie jest dostępny w repozytorium, odnotuj to jako blokadę dowodową i kontynuuj kolejną zatwierdzoną pozycję A29 w osobnym PR.

## Dalszy przegląd raportów i przypomnień — pozycja 605

Audyt kodu na bazie `00eb4e7fb72f1a3fe32c90df6ee0c4c2bea3cd31` wykazał dwa konkretne przypadki stałej strefy `Europe/Warsaw` w funkcjach organizacyjnych:

- raport finansowy grupował i filtrował `student_payments.paid_at` według stałej strefy;
- harmonogram przypomnień finansowych obliczał `today` i horyzont trzech dni raz dla całej instalacji.

Zakres naprawy i testy między strefami opisuje `docs/605-a17-finance-report-reminder-organization-timezone.md`. Raport CRM już korzystał z `organizations.timezone`; eksport widocznej strony CSV zachowuje znaczniki czasu z projekcji i nie wylicza lokalnych granic dnia; przypomnienie rezerwacji kursanta operuje na przedziale 24 godzin jako elapsed instants. Ta korekta nie zamyka A17: nadal wymagany jest pełny przegląd pozostałych wejść/wyjść dat oraz niezależny, podpisany odbiór operatora OSK.

## Granice bezpieczeństwa

Brak automatycznej aktywacji funkcji dla OSK, nowych uprawnień, rozszerzenia scope, SMS/e-mail/push, płatnych dostawców, płatności, zmian PKK/PWPW, wdrożeń produkcyjnych i demo. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.
