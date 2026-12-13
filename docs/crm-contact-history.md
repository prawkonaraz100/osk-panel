# A27 · Historia kontaktów

**NIE WYDAWAĆ.** Instrukcja dla biura i środowiska testowego.

W szczegółach zapytania otwórz „Historia kontaktów” i wybierz „Dodaj wpis kontaktu”. Wpisz czas w strefie urządzenia i rzeczywisty wynik. Otworzenie poczty, telefonu lub zamknięcie zadania nie dodaje wpisu. Kanał SMS lub e-mail opisuje zdarzenie, niczego nie wysyła. Nie zapisuj treści korespondencji.

Dalszy termin opisuje ustalenie. Aby zmienić termin zapytania, zaznacz osobną opcję. Wyczyszczenie daty w korekcie nie usuwa bieżącego przypomnienia. Bieżący termin można usunąć w edycji zapytania. Po konflikcie odśwież szczegóły i sprawdź wpisy przed ponowieniem. „Skoryguj wpis” wymaga powodu i zachowuje autora oraz czas poprzedniej wersji. Na osi osoby widać ostatnią wersję i operatora tej wersji.

## Migracja testowa

Po walidacji schematu sales-crm-leads uruchamiaj w izolowanej bazie PostgreSQL kolejno preflight, expand, validate. Dla każdej fazy użyj polecenia z właściwą wartością --phase.

```sh
php artisan migration:stage5:sales-crm-contacts:controlled --plan=2942afe79e1cfcb9d937bf0ded0aaa8c72f17895 --execution=sales-crm-contacts-v1-2026-12-13 --phase=preflight --force
```

Wymagaj powodzenia każdej fazy i sprawdź dziennik migracji. Po przerwaniu zatrzymaj wykonanie i sprawdź stan tabeli, indeksów, kluczy, wyzwalacza oraz dziennika przed ręczną decyzją o wznowieniu. Brak backfillu i grantów. Wycofanie aplikacji do wersji sprzed A27 pozostawia tabelę i historię bez zmian. Nie wykonuj automatycznego down. Retencja i anonimizacja wymagają decyzji Tomasza.
