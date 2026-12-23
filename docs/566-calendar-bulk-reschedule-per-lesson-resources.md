# 566. Kalendarz — indywidualne zasoby w zbiorczym przeplanowaniu jazd

## Luka operacyjna

Po #565 biuro może nadać 2–20 zaznaczonym jazdom różne terminy, ale wybór zastępczego instruktora, pojazdu i lokalizacji pozostaje wspólny dla całej paczki. W praktyce zmiana grafiku często wymaga jednoczesnego rozdzielenia jazd pomiędzy różne zasoby. Operator musi dziś wykonać osobną operację zbiorczej zmiany zasobów albo edytować każdą jazdę oddzielnie, tracąc jeden wspólny podgląd i zatwierdzenie.

## Kompletny przepływ operatora

- Operator wybiera 2–20 zaplanowanych jazd z aktualnej autoryzowanej projekcji kalendarza.
- Każda zaznaczona jazda ma własne pola terminu, instruktora, pojazdu i lokalizacji.
- Wspólne pola zasobów pozostają pomocniczym skrótem. Wartość w wierszu może dziedziczyć wspólny wybór, jawnie zachować bieżący zasób albo wskazać inny zasób dla konkretnej jazdy.
- Czas trwania każdej jazdy pozostaje niezmieniony. Terminy są rozwiązywane w strefie IANA OSK, a niejednoznaczna lub nieistniejąca lokalna godzina jest odrzucana.
- Podgląd wywołuje istniejący serwerowy `reschedule-preflight` osobno dla każdej jazdy z jej pełną docelową kombinacją czasu i zasobów.
- Konflikt, blokada dokumentów, błąd lub brak aktualnego wyniku choć jednej pozycji blokuje zapis całej paczki. Zmiana któregokolwiek terminu lub zasobu unieważnia poprzedni podgląd.
- Jedno jawne zatwierdzenie wysyła wszystkie aktualne cele do istniejącego idempotentnego `bulk-reschedule`. Backend ponownie waliduje wszystkie wersje, uprawnienia, tenant, zasoby i claims, a transakcja zapisuje całą paczkę albo wycofuje ją w całości.

## Integralność i granice

- Rozszerzenie wykorzystuje istniejące pola `instructor_id`, `vehicle_id`, `location_id` w każdym elemencie `updates`; bez nowego endpointu, tabel, migracji, uprawnień, grantów lub ról.
- Istniejące `training_sessions.edit`, tenant/scope authorization, optimistic concurrency, Idempotency-Key, transakcyjność, claims i audyt pozostają autorytatywne.
- Preflight pozostaje tylko odczytem i nie tworzy rezerwacji ani claims.
- Nie ma automatycznego doboru zasobów, automatycznego pomijania konfliktów ani zapisów przy zmianie wyboru.
- Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji funkcji dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: dwie jazdy otrzymują różne pary instruktora/pojazdu i lokalizację w jednej paczce; API zapisuje dokładnie indywidualne wartości.
- Chromium: konflikt wyłącznie pojazdu w jednym wierszu (blokada używa tego samego pojazdu w tym samym czasie, ale innej lokalizacji) blokuje cały zapis; lokalizacja nie jest przypadkowym drugim konfliktem. Po zmianie pojazdu podgląd jest czysty, a indywidualne lokalizacje obu jazd pozostają różne.
- Chromium: po poprawieniu konfliktowego zasobu cały podgląd jest wykonywany ponownie, jedna jawna operacja zapisuje wszystkie cele, a jazda blokująca pozostaje niezmieniona.
- Chromium: tygodniowa dyspozytornia przeciąga jazdę najpierw do neutralnej powierzchni dnia instruktora, a następnie dnia pojazdu; helper omija przyciski szybkiego tworzenia, fixture izoluje kursanta/instruktora/pojazd/lokalizację i potwierdza czas 10:00 Europe/Warsaw. Oba przesunięcia wymagają jawnych zapisów z kolejnymi wersjami ETag.
- Istniejące testy indywidualnych terminów, DST, atomowości, idempotencji, tenant scope, claims, audytu i dostępności pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.


## Domknięcie kontraktu i traceability — A31

A31 formalizuje precedencję wspólnych wartości i indywidualnych zasobów wiersza:

1. jawne „Zachowaj bieżący zasób” (__keep__) ma pierwszeństwo i zachowuje wartość jazdy sprzed operacji;
2. indywidualny identyfikator zasobu nadpisuje wspólny wybór;
3. pusty wybór wiersza dziedziczy wspólny wybór;
4. jeśli nie wybrano wartości wspólnej, zasób pozostaje bez zmian.

Zmiana dowolnej wartości wspólnej lub indywidualnej unieważnia wszystkie podglądy. Każdy podgląd otrzymuje pełną, już rozstrzygniętą kombinację czasu i zasobów konkretnej jazdy. Zapis nadal jest jednym jawnym, idempotentnym i atomowym poleceniem; backend ponownie waliduje całą paczkę.

Test Chromium rozszerzony w A31 łączy wspólne domyślne zasoby, indywidualne nadpisania i jawne zachowanie bieżących zasobów. Weryfikuje konflikt wynikający wyłącznie ze wspólnego pojazdu, blokadę całej paczki, ponowny podgląd po korekcie i dokładne wartości końcowe dla każdej jazdy. Bez zmian endpointów, schematu, migracji, uprawnień, grantów lub ról.
