# Runbook CRM OSK — wyłącznie środowiska testowe i odbiór

**Status: NIE WYDAWAĆ.** Runbook nie jest instrukcją wdrożenia produkcyjnego ani uruchomienia demo. Wszystkie kroki wykonuj wyłącznie na izolowanym środowisku testowym z danymi syntetycznymi.

> Pełna, rozszerzona procedura A42 dla operatora, obserwatora i DBA znajduje się w [runbooku odbioru i odzyskiwania](../499-crm-a42-operator-acceptance-runbook.md). Niniejszy dokument zachowuje krótką checklistę operacyjną oraz kartę A21; nie zastępuje niezależnej próby człowieka.

## 1. Przed rozpoczęciem próby

- Zapisz repozytorium, branch, finalny SHA, numer PR, Implementation CI i API Contract Gate.
- Potwierdź, że oba workflow zakończyły się SUCCESS na tym samym SHA.
- Użyj osobnego konta właściciela OSK testowego i oddzielnych kont pracowników o minimalnych uprawnieniach.
- Nie używaj rzeczywistych danych kursantów, PESEL, PKK, danych zdrowotnych ani dokumentów tożsamości.
- Potwierdź brak aktywnych połączeń z PKK/PWPW i dostawcami wiadomości/płatności.
- Nie nadawaj grantów przez fixture w środowisku innym niż testowe.

## 2. Próba ścieżki kursanta

1. Utwórz syntetycznego kursanta i sprawdź, czy wymagane dane są kompletne.
2. Dodaj kurs kat. B i sprawdź przypisanie instruktora oraz oddziału.
3. Zweryfikuj wymagania teorii i praktyki, statusy i historię zmian.
4. Zaplanuj szkolenie, zapisz obecność, zakończ sesję i sprawdź dokładny kredyt minut.
5. Przejdź egzamin T i P: utwórz próbę, uruchom, zapisz wynik, sprawdź niezdanie i kolejne podejście.
6. Potwierdź, że ukończenie kursu jest zablokowane bez obu wymaganych zdanych egzaminów i godzin.
7. Wygeneruj dokument formalny z aktualnej rewizji, pobierz PDF i sprawdź historię zdarzeń.
8. Dodaj należność i częściową wpłatę; sprawdź saldo, historię wpłat i raport.
9. Porównaj profil kursanta, kurs, postępy, szkolenie, egzaminy, dokumenty i finanse po odświeżeniu.

## 3. Próba lead → kursant

- Utwórz lead z minimalnym zakresem kontaktowym.
- Sprawdź tenant-local duplikaty; nie łącz automatycznie rekordów.
- Przypisz opiekuna i zadanie; wykonaj dozwoloną zmianę etapu.
- Przed konwersją sprawdź uprawnienie, wersję, status i kandydata.
- Konwertuj wyłącznie jawnie wybraną operacją. Sprawdź, że kurs, licencja, egzamin i płatność nie powstały bez osobnej komendy.
- Ponów identyczne żądanie z tym samym kluczem idempotencji i porównaj wynik; nie ponawiaj operacji po konflikcie bez odświeżenia rekordu.

## 4. Uprawnienia i izolacja

- Sprawdź brak dostępu przy braku grantu, cofniętym grancie i nieaktywnej przynależności.
- Sprawdź, że obcy identyfikator i nieistniejący identyfikator dają równoważną bezpieczną odpowiedź.
- Sprawdź brak wycieku list, liczników, szczegółów, plików, zadań i raportów między OSK.
- Nie zmieniaj szablonów ról ani uprawnień istniejących szkół.
- Nie włączaj CRM automatycznie dla żadnej organizacji.

## 5. Błąd, incydent i bezpieczne zatrzymanie

Zatrzymaj próbę i zapisy, jeżeli wystąpi:
- widoczność rekordu innej organizacji;
- brak lub duplikacja audytu, outbox, wpłaty, jednostki egzaminacyjnej albo kredytu szkolenia;
- niespójny status kursu, egzaminu lub dokumentu;
- utrata powiązania dokumentu z rewizją źródłową;
- nieautoryzowana zmiana uprawnień;
- nieoczekiwane żądanie do PKK/PWPW, dostawcy wiadomości lub płatności.

Zachowaj SHA, runy CI, identyfikator żądania, godzinę, nazwę scenariusza i zanonimizowany ślad. Nie kopiuj danych kontaktowych ani treści dokumentów do zgłoszenia. Powiadom właściciela systemu i osobę odpowiedzialną za incydent. Nie usuwaj rekordów, historii, audytu, outbox ani plików w celu „naprawienia” wyniku.

## 6. Odtworzenie i odwrót — plan testowy

- Odtwarzaj wyłącznie na odizolowanej kopii zgodnie z zatwierdzonym planem disaster recovery.
- Przed odtworzeniem porównaj zakres backupu, identyfikatory, punkt odtworzenia i dziennik.
- Po odtworzeniu zweryfikuj powiązania kursant–kurs, kredyty szkolenia, próby egzaminacyjne, dokumenty, należności, wpłaty, audyt i outbox.
- Nie usuwaj addytywnych tabel ani powiązanych rekordów. Nie wykonuj ręcznych korekt bez audytu i zatwierdzonej komendy.
- Zapisz wynik odtworzenia i SHA użytego artefaktu.

## 7. Zamknięcie próby

- Zapisz wyniki każdego scenariusza i dowody na dokładnym SHA.
- Usuń wyłącznie syntetyczne dane przez zatwierdzony mechanizm testowy.
- Sprawdź, że nie pozostały zadania, pliki, tokeny ani wiadomości testowe.
- Zgłoś otwarte blokady A/B w rejestrze CRM.
- Nie zmieniaj statusu NIE WYDAWAĆ bez osobnej zgody właściciela, wyboru OSK i pełnego odbioru programu.

## 8. A21 — karta niezależnego odbioru i odtworzenia (wymagane, nie wykonano)

A21 nie jest zamykane przez zielone CI, test napisany przez autora ani samo istnienie tego runbooka. Próbę przeprowadza operator, który nie implementował badanego pakietu, a drugi człowiek obserwuje i potwierdza dowody. Wyłącznie izolowane środowisko testowe, syntetyczna szkoła i syntetyczne rekordy.

Przed próbą:
- potwierdź zgodę właściciela na samą próbę testową, zakres organizacji i role uczestników;
- zapisz dokładny branch, SHA, PR, Implementation CI, API Contract Gate i skrót artefaktu;
- potwierdź, że granty istnieją wyłącznie w syntetycznej organizacji i są default-deny dla drugiej szkoły;
- zapisz identyfikator backupu, punkt odtworzenia, lokalizację kopii i zatwierdzenie DBA;
- wyklucz produkcję, demo, PKK/PWPW, wiadomości, płatnych dostawców i rzeczywiste dane osób.

Karta dowodowa (wypełnia operator i obserwator):
- Data i strefa czasu:
- Operator (nie autor PR) / obserwator:
- Repozytorium / branch / PR / SHA:
- Implementation CI / API Contract Gate / wynik obu na tym samym SHA:
- Syntetyczna organizacja A / kontrolna organizacja B:
- Konta i granty przed próbą / po próbie:
- Scenariusze wykonane i wynik każdego:
- Backup ID / punkt odtworzenia / artefakt:
- Czas rozpoczęcia i zakończenia odtworzenia:
- Porównanie liczników, powiązań, sald, audytu, outbox i skrótów dokumentów:
- Wynik odmowy dostępu dla organizacji B i cofnięcia grantu w aktywnej sesji:
- Odwrót: poprzedni zatwierdzony SHA/artefakt, zmienione konfiguracje i kontrola po odwróceniu:
- Otwarte rozbieżności / incydenty / decyzja o ponownym otwarciu:
- Podpis operatora / podpis obserwatora / decyzja właściciela:

Przerwij próbę przy jakimkolwiek wycieku, duplikacji zapisu, rozbieżności audytu/outbox, niezgodnym saldzie lub braku możliwości potwierdzenia punktu odtworzenia. Nie wykonuj ręcznych napraw w bazie. Nie oznaczaj A21 jako zakończonego bez wypełnionej i zatwierdzonej karty dowodowej.
