# 552. Kalendarz — opublikowana dostępność na pasach dziennej dyspozytorni

## Luka potwierdzona na bazie main `f1ab79a`

Dzienna dyspozytornia (`view=dispatch`) prezentowała jazdy, obciążenie, kolejkę braków przydziału i szybkie tworzenie jazdy, ale nie pokazywała opublikowanych okien dostępności na pasach instruktorów i pojazdów. Jednocześnie:
- tygodniowa dyspozytornia pobierała już `GET /api/v1/availability-slots` i prezentowała opublikowane okna dla obu typów zasobów;
- mobilne agendy instruktora i pojazdu prezentowały te same projekcje;
- funkcje `loadInstructorAvailability` i `loadVehicleAvailability` celowo odrzucały widok `dispatch`, więc dzienny board nie miał danych do wyświetlenia.

Operator musiał przełączać widoki, aby zweryfikować publikację dostępności zasobu dla dnia, który właśnie rozdzielał.

## Zachowanie

- Dzienna dyspozytornia ładuje istniejące projekcje opublikowanych slotów dla instruktorów i pojazdów.
- Każdy pas pokazuje tylko sloty danego zasobu, których początek przypada na wybrany lokalny dzień OSK i które przechodzą istniejące filtry lokalizacji.
- Godziny są formatowane w aktywnej strefie IANA organizacji, niezależnie od strefy przeglądarki.
- Dostępne są jawne stany ładowania, błędu z ponowieniem oraz pustej projekcji.
- Widoczny komunikat wyjaśnia, że publikacja jest podglądem, nie rezerwacją ani gwarancją braku konfliktu.
- Istniejące karty jazd, liczniki, sortowanie, filtry, kolejka braków, szybkie tworzenie i jawne zapisy pozostają bez zmian.

## Bezpieczeństwo i integralność

- Wyłącznie istniejący tenant-scoped `GET /api/v1/availability-slots`; bez nowych endpointów, migracji, persystencji, uprawnień, grantów, ról lub feature flags.
- Wyświetlane są wyłącznie sloty ze statusem `available` z przypisanym odpowiednim `instructor_id` albo `vehicle_id`.
- Podgląd nie tworzy rezerwacji, claims, przypisań ani blokad.
- Serwerowy preflight i transakcyjne claims pozostają źródłem prawdy przy zapisie jazdy.
- Bez automatycznego przydziału, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium przełącza dzienną dyspozytornię i potwierdza, że pobierane są istniejące projekcje dostępności.
- Dla syntetycznego slotu instruktora i pojazdu test sprawdza poprawne filtrowanie zasobów oraz konwersję UTC do czasu OSK.
- Test potwierdza komunikat o charakterze podglądowym.
- Istniejące testy tygodniowej dyspozytorni, mobilnych agend, filtrowania lokalizacji, tenant scope, preflightu i zapisu pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.


## Diagnoza czerwonego CI — 2026-12-23

- Browser E2E początkowo nie znajdował pasa instruktora, ponieważ nowy mock zwracał obiekt `{ data: [...] }`, podczas gdy endpoint `GET /api/v1/availability-slots` i istniejące mocki tego samego klienta zwracają tablicę slotów jako payload. Klient `api()` opakowuje sparsowany payload w `result.data`; błędny mock powodował więc, że `result.data` nie było tablicą, a projekcja kończyła się wyjątkiem przechwyconym przez stan błędu ładowania. Test poprawiono, aby odzwierciedlał rzeczywisty kontrakt endpointu — nie zmieniono asercji ani timeoutów.
- ESLint wskazał cztery ostrzeżenia formatowania Vue w przycisku ponowienia i informacji o podglądzie. Atrybuty przeniesiono do osobnych linii zgodnie z regułą repozytorium; limit lint pozostaje bez zmian.
- Test nadal sprawdza widoczność obu pasów, konwersję UTC do czasu Europe/Warsaw oraz disclaimer. Pełne bramki CI są wymagane ponownie na jednym finalnym SHA.
