# 276. Tygodniowe podsumowanie obciążenia instruktorów i pojazdów

## Cel

Biuro widzi w nagłówku każdej kolumny tygodniowego planera instruktorów i pojazdów podsumowanie formalnych jazd przypisanych do danego zasobu. Ułatwia to szybkie porównanie obciążenia zasobów bez ręcznego liczenia kart jazd.

## Zakres i semantyka

- Podsumowanie obejmuje pełny widoczny tydzień od poniedziałku do niedzieli.
- Liczone są wyłącznie formalne jazdy (`driving_lesson` ze źródłem `training_session`).
- Jazdy anulowane są pomijane.
- Wyświetlane są: liczba wszystkich nieanulowanych jazd, liczba zaplanowanych, liczba zakończonych oraz łączny czas jazd w godzinach/minutach.
- Czas jest liczony jako różnica rzeczywistych `starts_at` i `ends_at`, nie jako liczba etykietowanych godzin ściennych; zachowuje więc poprawność na dniach zmiany czasu.
- Podsumowanie nie zmienia się po włączeniu filtrów prezentacji typów/statusów — opisuje obciążenie całego harmonogramu w widocznym tygodniu.
- Wskaźniki są projekcją istniejących danych kalendarza. Nie wyliczają wolnej dostępności, produktywności ani czasu pracy i nie zastępują zapisanych grafików, nieobecności czy preflightu konfliktów.
- Wartości są przeliczane lokalnie z już pobranej, autoryzowanej projekcji; brak dodatkowych żądań API.

## Bezpieczeństwo i granice

- Zachowane są istniejące tenant scope, filtry autoryzacji i źródła danych kalendarza.
- Brak endpointów, migracji, uprawnień, automatycznego planowania, zapisów, rezerwacji i powiadomień.
- Brak aktywacji OSK/CRM, wdrożeń produkcyjnych/demo, płatnych dostawców i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**, A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Testy akceptacyjne

- Unit: liczenie formalnych jazd, pomijanie anulowanych i wpisów niebędących formalnymi jazdami, rozdzielenie planned/completed, poprawne sumowanie rzeczywistego czasu i bezpieczne formatowanie.
- Chromium: tygodniowy planer instruktora pokazuje obciążenie po utworzeniu jazdy, także gdy filtr jazd jest wyłączony.
- Chromium: tygodniowy planer pojazdów pokazuje liczbę i czas jazd przypisanych do konkretnego pojazdu.
- Frontend lint/typecheck/build, pełne browser-e2e, PostgreSQL runtime, Implementation CI i API Contract Gate na dokładnym finalnym SHA.
