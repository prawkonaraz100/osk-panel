# 505. CRM — kolejka planowania i niedokończonych jazd

## Luka operacyjna

Dotychczasowa kolejka spraw kursantów wykrywała brak zaliczonych godzin i problemy ze świeżością dokumentów. Biuro nadal musiało osobno przeglądać kursy w kalendarzu, aby znaleźć aktywne kursy bez następnej jazdy oraz zaplanowane jazdy, których termin już minął, ale nie zostały zakończone. To utrudniało codzienną kontrolę ciągłości szkolenia.

## Zakres

- Każdy aktywny kurs ma projekcję liczby przyszłych, zaplanowanych jazd praktycznych.
- Kurs bez przyszłej jazdy praktycznej otrzymuje powód „Brak zaplanowanej kolejnej jazdy praktycznej”.
- Zaplanowane jazdy praktyczne, których koniec przypada nie później niż pojedynczy as_of, a status nadal wynosi planned, są liczone jako niezakończone jazdy z przeszłości.
- Kolejka udostępnia filtry „Brak następnej jazdy” oraz „Niezakończone jazdy”. Dotychczasowe filtry godzin i dokumentów pozostają dostępne.
- Każdy wiersz zachowuje kursanta, kategorię i etap oraz prowadzi do istniejącego profilu z wybranym kursem.
- Odczyt używa jednego uchwyconego as_of UTC; granice porównania są instantami, nie czasem urządzenia ani osobnymi odczytami zegara.

## Semantyka

- „Następna jazda” oznacza wyłącznie rekord training_sessions typu practical, status planned, z starts_at >= as_of.
- „Niezakończona jazda z przeszłości” oznacza rekord typu practical, status planned, z ends_at <= as_of.
- Zajęcia teoretyczne, odwołane, zakończone oraz jazdy, których koniec jeszcze nie minął, nie są liczone jako niezakończone jazdy z przeszłości.
- Projekcja nie interpretuje braku przyszłej jazdy jako formalnego opóźnienia, nie wyznacza terminu ani priorytetu i nie zakłada, że kursant jest winny braku planu.
- Kurs może jednocześnie występować w obu filtrach.

## Bezpieczeństwo i granice

- Wyłącznie istniejące uprawnienia sales_leads.view, students.view, courses.view, training_sessions.view i formal_documents.view; zakresy widoczności kursanta są przecinane, nigdy sumowane.
- Tenant pochodzi z aktywnego członkostwa. Brak uprawnienia lub zmiana członkostwa nadal oznacza odmowę.
- Bez nowych tabel, migracji, endpointów, uprawnień, ról, grantów, auto-aktywacji CRM, zmian PKK/PWPW, automatycznego planowania, zapisów, SMS/e-mail/push, płatnych dostawców, płatności, produkcji lub demo.
- CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- PostgreSQL: brak przyszłej jazdy, przyszła zaplanowana jazda, przeszła zaplanowana jazda, zajęcia teoretyczne, odwołane/zakończone sesje, granice as_of, izolacja tenant i assigned-student scope.
- Chromium: oba nowe filtry wysyłają właściwy parametr kind, wyświetlają konkretne powody i zachowują przejście do kanonicznego kursu.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
