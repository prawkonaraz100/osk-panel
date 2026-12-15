# 267. Kalendarz — dobowy planer osi czasu

## Cel
Widok „Dzień” pokazuje grafik jazd jako rzeczywistą oś czasu, a nie wyłącznie listę. Operator ocenia kolejność, długość i nakładanie wpisów oraz rozpoczyna tworzenie wpisu z wybranego wolnego przedziału.

## Kontrakt widoku
- Oś obejmuje pełną dobę cywilną aktywnej organizacji, od lokalnej północy do następnej lokalnej północy.
- Zakres osi jest liczony jako rzeczywisty przedział instants UTC pomiędzy granicami lokalnego dnia; doba może mieć 23, 24 lub 25 godzin.
- Etykiety osi są formatowane w IANA timezone organizacji. Powtórzona godzina przy jesiennym DST musi być rozróżnialna przez offset strefy; nieistniejąca godzina wiosenna nie jest renderowana.
- Siatka ma kroki 30 minut. Wpisy są pozycjonowane według rzeczywistych instants, z wysokością odpowiadającą czasowi trwania; minimalna wysokość wizualna nie zmienia czasu źródłowego.
- Wpisy nakładające się czasowo są rozmieszczane w oddzielnych, równoległych torach, bez zasłaniania treści. Kolejność torów jest deterministyczna.
- Wpisy całodniowe są prezentowane w osobnym pasie nad osią godzinową.
- Wpisy formalnych jazd pozostają klikane i otwierają istniejący TrainingSessionDrawer. Widok nie zmienia źródła prawdy ani lifecycle.
- Kliknięcie wolnego przedziału otwiera istniejący formularz i wstępnie ustawia lokalną datę oraz jednoznaczną godzinę organizacji. Przy DST nie wolno konstruować nieistniejącego ani niejednoznacznego czasu.
- Na wąskim ekranie oś zachowuje czytelność przez poziome przewijanie; nie powoduje poziomego overflow całej strony.
- Widok korzysta z istniejącej projekcji wydarzeń i filtrów. Nie wykonuje dodatkowych zapytań, nie tworzy rezerwacji i nie zmienia konfliktowej walidacji serwera.

## Bezpieczeństwo i granice
- Tenant scope, calendar.view, training_sessions.view, training_sessions.create, wersjonowanie, idempotencja i ScheduleClaimService pozostają bez zmian.
- Brak automatycznego przesuwania, drag-and-drop w tym widoku, auto-grantów, automatycznej aktywacji CRM/OSK, powiadomień, zewnętrznych providerów, kosztów, zmian PKK/PWPW, produkcji i demo.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Akceptacja
- Unit/frontend: oś 23/24/25 h, formatowanie lokalnych godzin, rozróżnienie powtórzonej godziny DST, pozycjonowanie i deterministyczne tory nakładających się wpisów.
- Chromium: zmiana widoku Dzień, pełna oś, wpisy formalne otwierają istniejący drawer, kliknięcie wolnego slotu wypełnia datę/godzinę formularza, filtrowanie nie zmienia geometrii źródłowych danych.
- Chromium w strefie przeglądarki różnej od organizacji: etykiety, zakres dnia i prefill pozostają w strefie organizacji.
- Pełne Implementation CI oraz API Contract Gate na dokładnym finalnym SHA.
