# 530. Kalendarz — pełna pułapka fokusu dla wszystkich dialogów

## Luka potwierdzona w repozytorium

Kontrakt A40 w `docs/393-crm-a40-office-accessibility-contract.md` wymaga utrzymania fokusu wewnątrz otwartego dialogu. Specyfikacja edytora jazdy dodatkowo wymaga, aby wszystkie aktywne przyciski, pola, linki i kontrolki z `tabindex`, w tym przycisk zamknięcia, uczestniczyły w pętli Tab/Shift+Tab.

Przed tą zmianą `CalendarWorkspace.vue` obsługiwał zawijanie fokusu w `handleCalendarKeydown`, czyli przez zdarzenie bąbelkujące do elementu `main.calendar-workspace`. Nie obejmowało to przypadku, gdy fokus został przeniesiony poza ten element. Selektor pomijał też przyciski z nazwą „Zamknij” dla dialogów innych niż edytor jazdy. Test paneli sprawdzał wejście fokusu, Escape i jego przywrócenie, ale nie granice Tab/Shift+Tab.

## Zmiana

- Obsługa Tab działa na poziomie dokumentu w fazie capture, więc modal odzyskuje fokus także wtedy, gdy aktywny element jest poza kalendarzem.
- Lista elementów obejmuje wszystkie widoczne i aktywne przyciski, pola, linki oraz kontrolki z `tabindex`; przycisk zamknięcia nie jest pomijany.
- Tab z ostatniego elementu przenosi fokus na pierwszy, a Shift+Tab z pierwszego na ostatni.
- Elementy ukryte i znajdujące się w obszarze `aria-hidden` są wyłączone z kolejności fokusu.
- Dotychczasowa obsługa Escape i przywracanie fokusu do wyzwalacza pozostają bez zmian.

## Testy

Chromium sprawdza oba końce pętli fokusu dla wszystkich dziewięciu paneli zbiorczych i kopiowania, obecność przycisku „Zamknij” w dialogu oraz odzyskanie fokusu po przeniesieniu go poza `main.calendar-workspace`. Po teście nadal sprawdzane są Escape, usunięcie panelu i powrót fokusu do przycisku wywołującego.

Nie zmienia się API, uprawnienie, tenant scope, harmonogram, claims, zapis jazd ani audyt.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, feature flag, automatycznej aktywacji OSK, powiadomień, SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**. Automatyczny test klawiatury nie zastępuje niezależnego odbioru czytnika ekranu, kontrastu ani operatora.

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
