# 513. Kalendarz — zbiorcza zmiana lokalizacji jazd z podglądem konfliktów

## Luka operacyjna

Zbiorcze przeprzypisanie (#512) pozwala zmienić instruktora i/lub pojazd już zaplanowanych jazd, ale panel nie udostępnia zmiany lokalizacji. Model jazdy, projekcja kalendarza i istniejąca komenda bulk-reschedule już przenoszą `location_id`; brakowało wyłącznie kompletnego przepływu operatora, który przed zapisem sprawdzi wybraną lokalizację i wymusi decyzję przy konflikcie.

## Przepływ operatora

1. Operator wybiera 2–20 zaplanowanych jazd z aktualnie załadowanej projekcji.
2. Wskazuje nową lokalizację; opcjonalnie może równocześnie zmienić instruktora i/lub pojazd. Puste pole pozostawia dany zasób bez zmian.
3. Dla każdej jazdy panel wywołuje istniejący serwerowy `POST /api/v1/calendar/driving-lessons/{id}/reschedule-preflight`, przekazując docelową lokalizację, instruktora i pojazd oraz niezmieniony przedział czasu.
4. Preflight weryfikuje aktywny zasób w tej samej organizacji, kursanta, instruktora, pojazd, lokalizację i ich claims, nieobecności oraz wymagane dokumenty. Podgląd nie tworzy jazd ani claims.
5. Konflikt lokalizacji lub innego zasobu wymaga jawnego zaznaczenia „Pomiń tę jazdę”. Błąd lub niedostępność preflight blokuje zapis; brak automatycznego pomijania.
6. Jedno jawne potwierdzenie wysyła wyłącznie bezkonfliktowe pozycje do istniejącego idempotentnego `POST /api/v1/calendar/driving-lessons/bulk-reschedule`. Backend ponownie waliduje wszystkie pola i zapisuje całą wybraną paczkę atomowo.
7. Sukces odświeża kalendarz i pokazuje liczbę zmienionych jazd. Błąd transakcji pozostawia wszystkie pozycje bez zmian i jest pokazany operatorowi.

## Bezpieczeństwo i integralność

- Używane są istniejące `training_sessions.edit`, tenant/scope authorization, wersje TrainingSession, Idempotency-Key, `TrainingSessionService::update`, claims i kanoniczny audyt.
- Lokalizacja jest wybierana wyłącznie z autoryzowanej listy bieżącej organizacji; backend potwierdza, że wskazany rekord jest aktywny i należy do tego samego tenanta.
- Wszystkie daty/godziny pozostają bez zmian i są wyświetlane w strefie IANA OSK.
- Default-deny i istniejące uprawnienia pozostają bez zmian; brak nowych grantów.
- Stany: ładowanie preflight, pusty okres, brak wybranych jazd, konflikt, błąd preflight, błąd zapisu, sukces. Nie można zapisać przed ukończeniem wszystkich podglądów.
- Bez automatycznego umawiania, automatycznego pomijania konfliktów, SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo, automatycznego włączania OSK lub zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- PostgreSQL/Feature: zbiorcza aktualizacja lokalizacji dla dwóch jazd zapisuje lokalizację w TrainingSession, odtwarza location claims i zwiększa wersje; istniejąca atomowość i idempotencja pozostają aktywne.
- Chromium: dwie jazdy bez konfliktu i jedna kolidująca o lokalizację; test sprawdza serwerowy preflight, jawne pominięcie konfliktu, zapis tylko dwóch jazd, zachowanie lokalizacji pominiętej jazdy oraz brak zapisu przed potwierdzeniem.
- Testy obejmują istniejące default-deny, tenant isolation, optimistic concurrency, timezone OSK i audyt kanonicznego TrainingSession.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
