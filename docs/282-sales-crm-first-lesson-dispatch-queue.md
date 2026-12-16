# CRM — kolejka pierwszej jazdy po konwersji

## Luka operacyjna

Po konwersji leada do kursanta i utworzeniu aktywnego kursu biuro musi ręcznie przejść do kalendarza i pamiętać, czy kursant ma już jakąkolwiek jazdę praktyczną. Brak takiej kontroli opóźnia rozpoczęcie szkolenia i rozprasza pracę biura pomiędzy CRM i kalendarzem.

## Zakres

- Nowy segment kolejki CRM: `contact_queue=needs_schedule`.
- Zwraca wyłącznie ledy w stanie `enrolled`, z powiązanym aktywnym kursantem i aktywnym kursem, dla których nie istnieje zaplanowana ani zakończona formalna jazda praktyczna.
- Pozycja kolejki jest per aktywny kurs (kursant może mieć więcej niż jeden aktywny kurs).
- Widok pokazuje kategorię, etap szkolenia, datę rozpoczęcia, opiekuna i bezpośrednie przejście do planowania jazd w kalendarzu z wybranym kursantem.
- Filtr zakresu opiekuna obsługuje cały zespół, moje i bez przypisania oraz konkretnego opiekuna.
- Dane są tenant-scoped, paginowane i bez dodatkowych odczytów per wiersz.

## Autoryzacja

Wymaga jednocześnie `sales_leads.view` i `training_sessions.create`. Oba uprawnienia pozostają default-deny. Nie dodajemy uprawnień, grantów ani aktywacji funkcji dla szkół.

## Reguły

- Nie uwzględnia leadów bez poprawnej konwersji, zarchiwizowanych kursantów, kursów anulowanych, ukończonych lub przerwanych.
- Kurs z zaplanowaną lub ukończoną jazdą praktyczną nie trafia do kolejki.
- Jazdy odwołane nie blokują ponownego planowania pierwszej jazdy.
- Kolejka jest projekcją do pracy biura; nie tworzy kursów, jazd, rezerwacji ani zadań automatycznie.
- Przejście do kalendarza otwiera istniejący panel propozycji grafiku; zapis pozostaje jawną operacją z istniejącymi kontrolami konfliktów.

## Testy akceptacyjne

- PostgreSQL: po konwersji i utworzeniu aktywnego kursu pozycja pojawia się z poprawnym lead/student/course/category/stage; zakres „moje” respektuje opiekuna.
- Chromium: kursant bez jazdy praktycznej pojawia się w kolejce; link otwiera kalendarz z wybranym kursantem; samo otwarcie nie zapisuje propozycji ani jazdy.
- API Contract Gate i wszystkie bramki Implementation CI na finalnym SHA.

## Granice wydania

CRM pozostaje **NIE WYDAWAĆ**. A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`. Bez produkcji/demo, automatycznego włączania, SMS/e-mail/push, płatności, płatnych dostawców ani zmian PKK/PWPW.
