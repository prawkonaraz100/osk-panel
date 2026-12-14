# 241. Cykliczne jazdy praktyczne

## Cel

Biuro może zaplanować serię formalnych jazd jednego kursanta w regularnym tygodniowym rytmie, bez ręcznego tworzenia każdego wpisu w kalendarzu.

## Zachowanie

- Seria obejmuje od 2 do 12 jazd, zawsze w odstępie jednego tygodnia.
- Wybór obejmuje aktywny kurs kursanta, instruktora oraz opcjonalnie pojazd i lokalizację.
- Data i godzina są interpretowane w strefie IANA aktywnej organizacji. Każda kolejna jazda zachowuje lokalny dzień tygodnia i godzinę, także po zmianie czasu.
- Czas trwania musi mieścić się w zakresie 15–240 minut.
- Nieistniejące lub niejednoznaczne godziny, w tym godziny z przejścia DST, wymagają ręcznego zaplanowania.
- Każda jazda jest kanonicznym praktycznym TrainingSession; nie powstają kopie w calendar_events ani terminy dostępności.

## Granice transakcyjne i bezpieczeństwo

- Endpoint wymaga uprawnienia training_sessions.create, tenant scoping kursu i aktywności kursu oraz istniejącej walidacji zasobów.
- Wszystkie wystąpienia serii zapisują się w jednej transakcji. Konflikt kursanta, instruktora, pojazdu lub lokalizacji w dowolnym tygodniu wycofuje całą serię.
- Idempotency-Key chroni przed ponownym utworzeniem serii po powtórzeniu żądania.
- Każda jazda przechodzi przez istniejący TrainingSessionService i ScheduleClaimService, więc zapis zachowuje atomowe claims, audyt i ograniczenia bazy danych.
- Seria nie jest cyklicznym zadaniem w tle. Nie tworzy powiadomień, płatności, rezerwacji kursanta ani automatycznej publikacji.
- Funkcja nie zmienia domyślnych uprawnień ani aktywacji funkcji dla OSK.

## Testy akceptacyjne

- Feature: utworzenie serii w lokalnym czasie Warszawy.
- Feature: konflikt w późniejszym wystąpieniu wycofuje wszystkie wcześniejsze wpisy.
- Feature: idempotentne powtórzenie nie tworzy duplikatów.
- Feature: limit tygodni, DST gap i uprawnienie są egzekwowane bez częściowych zapisów.
- Chromium E2E: pełna ścieżka w kalendarzu z wyborem kursanta, kursu, instruktora, pojazdu, lokalizacji i liczby tygodni.
