# 603. Kalendarz — przekazanie wolnego okna do formularza jazdy

## Luka operacyjna

Wyszukiwarka wolnych okien (#601–#602) wylicza prawidłowe propozycje, ale operator musi ręcznie przepisać datę, godzinę, długość i zasoby do formularza jazdy. To tworzy dodatkową pracę i ryzyko pomyłki, szczególnie przy długich zakresach i kilku zasobach.

## Zachowanie

- Każdy wynik wyszukiwania ma jawną akcję „Utwórz jazdę z tej propozycji”.
- Akcja otwiera istniejący formularz formalnej jazdy; nie tworzy drugiego formularza ani drugiego silnika kalendarza.
- Wstępnie uzupełniane są data i godzina w strefie IANA OSK, długość jazdy, instruktor oraz wskazany pojazd i lokalizacja.
- Jeżeli operator wyszukiwał dla konkretnego kursanta, formularz wstępnie wybiera tego kursanta.
- Aktywne kursy są pobierane przez istniejący endpoint. Jedyny kwalifikujący się aktywny kurs może zostać wybrany zgodnie z dotychczasową regułą; przy wielu kursach wymagany jest jawny wybór operatora.
- Operator może zmienić wszystkie pola przed zapisem. Nie wolno automatycznie wybierać kursu spośród wielu.
- Po rozwiązaniu kursu i zasobów działa istniejący serwerowy podgląd preflight. Każdy błąd lub konflikt pozostaje widoczny w istniejącym formularzu.
- Zapis następuje wyłącznie po świadomym zatwierdzeniu istniejącego formularza. Zapis ponownie sprawdza aktualny kurs, tenant, uprawnienia, wersje i claims w istniejącej transakcyjnej granicy.

## Integralność i granice

- Wybór propozycji i otwarcie formularza nie wykonują POST/PUT/PATCH/DELETE ani nie tworzą rezerwacji, slotu, jazdy lub claimu.
- Wyszukiwanie jest tylko do odczytu i może się zdezaktualizować; propozycja nie jest blokadą zasobu ani gwarancją dostępności.
- Istniejący CalendarDrivingLessonService / ScheduleClaimService pozostaje jedynym źródłem prawdy dla zapisu i odrzuca konflikt, który powstał po wyszukaniu.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, auto-grantów i trwałej persystencji.
- Bez automatycznego planowania, przydziału, rezerwacji, publikacji, anulowania lub kontaktu z kursantem.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, PKK/PWPW i automatycznej aktywacji OSK. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Weryfikacja

- Chromium: wybór propozycji w strefie Europe/Warsaw otwiera istniejący formularz z poprawną datą, godziną, czasem i zasobami.
- Chromium: wybrany kursant jest wstępnie wybrany, a pojedynczy aktywny kurs rozwiązuje się według istniejącej reguły; wiele kursów nadal wymaga wyboru.
- Chromium: otwarcie i wstępne uzupełnienie nie wykonują mutacji harmonogramu.
- Istniejące testy PostgreSQL zapisu jazdy, preflightu, idempotencji, konfliktów i transakcyjnych claims pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready i squash-merge.