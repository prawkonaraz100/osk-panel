# 411. Kalendarz — serwerowy podgląd jednoczesnych konfliktów zasobów

## Problem operacyjny

Dotychczas formularz dodania jazdy porównywał wybrane zasoby wyłącznie z wydarzeniami w aktualnie załadowanej projekcji kalendarza. Taki podgląd nie widział wszystkich rezerwacji i nieobecności instruktora, a poza zakresem załadowanego widoku nie mógł dać wiarygodnej odpowiedzi. Operator dowiadywał się o części konfliktów dopiero po próbie zapisu.

## Zachowanie

- Po wybraniu aktywnego kursu, instruktora, daty, godziny i czasu trwania formularz wykonuje debounced POST do `/api/v1/calendar/driving-lessons/preflight`.
- Jedno żądanie sprawdza jednocześnie kursanta wynikającego z kursu, instruktora, opcjonalny pojazd i opcjonalną lokalizację.
- Backend weryfikuje aktywny kurs, aktywność zasobów w tej samej organizacji, aktualne uprawnienie i zakres widoczności.
- Konflikty są odczytywane z kanonicznych `calendar_resource_claims` z przedziałem półotwartym `[start,end)`; sprawdzane są również nieobecności instruktora.
- Odpowiedź podaje typ zasobu, rodzaj zajętości i przedział konfliktu, bez identyfikatorów lub danych osobowych właściciela zajętości.
- UI odróżnia stan niekompletnych danych, sprawdzanie, brak konfliktów, wykryte konflikty i niedostępność preflight. Błąd odczytu nigdy nie jest pokazywany jako „wolny termin”.
- Zmiana parametrów unieważnia poprzednią odpowiedź; spóźniona odpowiedź nie może nadpisać nowszego wyniku.

## Granice integralności

- Preflight jest tylko odczytem. Nie zapisuje jazdy, rezerwacji, claimów, audytu, outbox ani powiadomień.
- Nie zakłada blokad ani nie gwarantuje, że stan pozostanie niezmieniony po odpowiedzi.
- Zapis jazdy nadal przechodzi przez istniejący `TrainingSessionService` i `ScheduleClaimService`, które ponownie i atomowo sprawdzają zasoby, nieobecności i konflikty. Preflight nie zastępuje walidacji zapisu.
- Używane jest wyłącznie istniejące `training_sessions.create`; brak nowych uprawnień, grantów, ról, flag i automatycznej aktywacji.
- Brak SMS/e-mail/push, płatnych dostawców, płatności, zmian PKK/PWPW, produkcji/demo. CRM pozostaje **NIE WYDAWAĆ**, A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Weryfikacja

- PostgreSQL: wszystkie cztery zasoby konfliktują równocześnie; granica stykająca się `[start,end)` jest wolna; endpoint nie tworzy sesji ani claimów; obcy kurs i cofnięte uprawnienie są odrzucane.
- Chromium: formularz wysyła żądanie serwerowego preflight, wyświetla wszystkie cztery konflikty i nie tworzy nowej jazdy; przy błędzie odczytu pokazuje stan niedostępności.
- API Contract Gate i traceability opisują dokładny kontrakt. Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
