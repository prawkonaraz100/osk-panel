# 512. Kalendarz — zbiorcze przeprzypisanie instruktora lub pojazdu z podglądem konfliktów

## Luka względem istniejących przepływów

Bulk assignment (#283–284) dotyczy kolejki jazd bez zasobów. Bulk reschedule (#280) może zmienić wspólny zasób, ale nie pokazuje przed zapisem per-jazda podglądu konfliktów i wymaga atomowego powodzenia całej paczki. Biuro potrzebuje osobnej operacji dla już zaplanowanych jazd, z jawnym pominięciem konfliktowych pozycji.

## Przepływ

- Operator wybiera 2–20 zaplanowanych jazd z aktualnej projekcji kalendarza.
- Wybiera nowego instruktora i/lub pojazd; niewskazany zasób pozostaje bez zmian.
- Dla każdej zaznaczonej jazdy UI odpytuje istniejący `POST /calendar/driving-lessons/{sessionId}/reschedule-preflight`. Ten sam serwerowy preflight weryfikuje kursanta, instruktora, pojazd, lokalizację, nieobecności i wymagane dokumenty, z wyłączeniem własnych claims tej jazdy.
- Wynik niedostępny lub błąd preflight blokuje zapis. Konflikt wymaga jawnego zaznaczenia „Pomiń tę jazdę”; żadna pozycja nie jest pomijana automatycznie.
- Jedno potwierdzenie wysyła wyłącznie bezkonfliktowe pozycje do istniejącego idempotentnego `POST /calendar/driving-lessons/bulk-reschedule`, zachowując czas i datę.
- Istniejący `TrainingSessionService::update` ponownie waliduje wszystkie zasoby i uprawnienia, zapisuje atomowo, utrzymuje tenant scope, claims i kanoniczny audyt. Konflikt po podglądzie wycofuje całą wybraną do zapisu paczkę; operator odświeża i ponawia decyzję.

## Bezpieczeństwo i granice

Wyłącznie istniejące `training_sessions.edit` i istniejące zakresy own/organization. Bez nowych endpointów, schematu, uprawnień, grantów, auto-włączania, auto-umawiania, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo lub zmian PKK/PWPW. CRM NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Weryfikacja

PostgreSQL: podgląd pokazuje konflikt instruktora; operator zapisuje tylko bezkonfliktową jazdę; konfliktowa jazda pozostaje bez zmian. Chromium: wybór dwóch jazd, zmiana instruktora, konflikt i jawne pominięcie, atomowy zapis pozostałej jazdy. Pełne Implementation CI oraz API Contract Gate muszą być SUCCESS na identycznym finalnym SHA.
