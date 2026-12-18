# 410. Kalendarz — atomowe zbiorcze udostępnianie terminów kursantom

## Problem operacyjny

Po wygenerowaniu lub ręcznym utworzeniu kilku terminów biuro musi otwierać każdy termin osobno, sprawdzać kategorię, wykonywać preflight i publikować ofertę oddzielnie. Przy tygodniowym grafiku oznacza to powtarzanie tej samej pracy dla każdego slotu.

## Zakres

- Operator jawnie zaznacza od 1 do 25 aktualnie widocznych, wolnych i niezarezerwowanych terminów.
- Dla wybranego zestawu wskazuje jedną kategorię prawa jazdy; serwer sprawdza jej zgodność z każdym instruktorem i pojazdem oraz ważność w całym przedziale.
- Podgląd zbiorczy sprawdza każdy slot, jego dokładną wersję, tenant/scope, status, przyszły czas, kategorię i bieżące kolizje zasobów. Podgląd nie tworzy publikacji ani rezerwacji.
- Publikacja wymaga osobnego, jawnego potwierdzenia operatora.
- Jedno polecenie idempotentne publikuje cały zestaw w jednej transakcji. Każdy slot jest ponownie sprawdzany podczas zapisu; zmiana wersji, kolizja lub nieprawidłowy element wycofuje całą operację.
- Wynik zawiera publikacje wszystkich wybranych slotów. Ponowienie tego samego polecenia z tym samym kluczem idempotencji zwraca ten sam wynik bez duplikowania publikacji i audytu.
- Istniejąca publikacja pojedynczego terminu pozostaje dostępna; nowa funkcja nie zastępuje dotychczasowego przepływu.

## Granice bezpieczeństwa

- Wymagane pozostaje istniejące calendar.publish_student_slots i jego tenant/resource scope.
- Wymagane pozostają globalny kill switch oraz istniejący przełącznik per-OSK; domyślne wyłączenie per-OSK nie ulega zmianie.
- Brak nowych uprawnień, grantów, ról, flag, tabel lub automatycznej aktywacji OSK.
- Publikacja nie rezerwuje instruktora, pojazdu ani lokalizacji; rezerwacja nadal wykonuje własną transakcyjną walidację.
- Brak automatycznego udostępniania po generowaniu grafiku, wysyłania SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo oraz zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL: preflight nie zapisuje danych; poprawna partia tworzy wszystkie publikacje; nieaktualna wersja jednego elementu wycofuje całą partię; replay idempotency nie duplikuje publikacji; obcy tenant i wyłączony kill switch są odrzucane.
- Chromium: zaznaczenie dwóch terminów, wybór kategorii, zbiorczy preflight bez efektów ubocznych, osobne potwierdzenie i weryfikacja publikacji obu slotów.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
