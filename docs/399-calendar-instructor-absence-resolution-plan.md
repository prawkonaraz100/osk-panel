# 399. Kalendarz — atomowy plan rozwiązania nieobecności instruktora

## Luka operacyjna

Podgląd kolizji nieobecności (#278) był tylko informacyjny. Operator widział zajęte terminy, ale musiał ręcznie odnaleźć każdą jazdę, zmienić jej termin lub zasoby, wrócić do edytora i ponownie zapisać nieobecność. Między tymi krokami stan grafiku mógł się zmienić.

## Zachowanie

- Operator edytuje jeden lub więcej przedziałów nieobecności w czasie lokalnym OSK i uruchamia wspólny podgląd kolizji dla wszystkich przedziałów.
- Podgląd nie ujawnia tożsamości kursanta. Dla formalnych jazd UI pobiera oddzielną projekcję przez istniejący tenant/scope-authorized endpoint kalendarza.
- Dla każdej kolidującej jazdy praktycznej operator jawnie wskazuje nowy początek, koniec, instruktora, pojazd i lokalizację. Zachowane są ten sam kursant, kurs, TrainingSession i historia.
- Jedna komenda zapisuje zmiany wszystkich jazd oraz przedziały nieobecności w jednej transakcji.
- Serwer ponownie sprawdza aktualny, dokładny zestaw kolizji, tenant, status `planned`, typ `practical`, przypisanie do instruktora, każdą wersję i wszystkie kanoniczne claims.
- Plan obejmuje maksymalnie 20 jazd. Każdy brakujący/obcy rekord, nieaktualna wersja, konflikt lub próba pominięcia kolidującej jazdy wycofuje całość.
- Wydarzenia kalendarza, zajęcia grupowe, rezerwacje i opublikowane sloty nie są automatycznie przenoszone. Blokują zatwierdzenie i wymagają osobnego rozwiązania.
- Idempotency-Key chroni przed podwójnym wykonaniem; każda zmiana jazdy i zapis nieobecności są audytowane.

## Granice bezpieczeństwa

- Wykorzystuje istniejące `calendar.publish_student_slots` dla nieobecności i `training_sessions.edit` w dotychczasowym target scope dla każdej jazdy.
- Brak nowych grantów, ról, zakresów, tabel, migracji i dostawców.
- Brak automatycznego przesuwania, anulowania, rezerwowania, publikowania, powiadamiania lub kontaktu z kursantem.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL: kolidująca jazda zostaje przypisana zastępczemu instruktorowi, claimy są przeniesione, a nieobecność zapisana.
- PostgreSQL: nieaktualna wersja wycofuje zmianę jazdy i zapis nieobecności; brak częściowego stanu.
- Idempotency: replay zwraca poprzedni wynik i nie zwiększa wersji ponownie.
- Chromium: biuro sprawdza kolizje, ustawia per-jazda nowego instruktora i jawnie zatwierdza jedną operację.
- API Contract Gate i pełne Implementation CI muszą przejść na identycznym finalnym SHA przed merge.
