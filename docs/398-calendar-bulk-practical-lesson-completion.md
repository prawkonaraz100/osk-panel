# 398. Kalendarz — atomowe zbiorcze zakończenie jazd praktycznych

## Problem operacyjny

Po zakończeniu dnia pracy biuro musi otwierać każdą jazdę osobno, potwierdzać obecność i kończyć sesję. Przy kilku lub kilkunastu jazdach powtarza to te same kroki i zwiększa ryzyko pominięcia wpisu albo niespójnego rozliczenia godzin.

## Zakres

- Dyspozytornia dnia pozwala wybrać od 2 do 20 zaplanowanych formalnych jazd praktycznych.
- Dla każdej jazdy operator jawnie wybiera `present` albo `absent`; nic nie jest zaznaczone domyślnie.
- Przed zapisem UI pokazuje zakres skutków i wymaga osobnego, drugiego potwierdzenia.
- Jedno żądanie z `Idempotency-Key` kończy całą grupę atomowo.
- Każda pozycja jest sprawdzana względem aktualnej wersji, tenant scope, `training_sessions.edit`, aktywności kursu, typu `practical` i statusu `planned`.
- Obecność nalicza formalne minuty praktyczne dokładnie raz; nieobecność zapisuje potwierdzoną nieobecność, ale nie nalicza godzin.
- Wszystkie jazdy otrzymują wpisy audytowe i zwalniają claims zasobów. Błąd jednej pozycji wycofuje obecność, kredyty, statusy, audyt i zwolnienia całej grupy.
- Zaznaczenie jest ograniczone do wybranego dnia OSK i znika przy zmianie daty lub po udanym zapisie.

## Granice bezpieczeństwa

- Wykorzystuje istniejące rekordy treningu, kursy, attendance, ledger, claims i audyt; nie dodaje tabel ani nowych uprawnień.
- Każda jazda przechodzi istniejące autoryzatory target-scope; API nie omija reguł indywidualnego zakończenia.
- Nie wykonuje operacji dla teorii, sesji anulowanych/zakończonych, obcych tenantów ani nieaktualnych wersji.
- Brak automatycznego domyślania obecności, automatycznego zakończenia bez potwierdzenia i automatycznych korekt.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Testy akceptacyjne

- Feature: present/absent, kredyt tylko dla obecnych, zwolnienie claims, atomowy rollback przy nieaktualnej wersji, idempotentny replay, odrzucenie sesji teorii.
- Chromium: wybór kilku jazd w dyspozytorni, wymagany wybór obecności dla każdej, osobne potwierdzenie, zapis i odświeżenie projekcji.
- Pełne Implementation CI oraz API Contract Gate muszą być zielone na identycznym finalnym SHA.