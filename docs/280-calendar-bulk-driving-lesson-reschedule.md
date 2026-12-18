# 280. Zbiorcze przeplanowanie zaplanowanych jazd

## Problem biura

Przy zamknięciu dnia, zmianie dostępności albo nieobecności instruktora biuro musi dziś otwierać i edytować każdą jazdę osobno. Przy większej liczbie pozycji oznacza to powtarzalną pracę i zwiększa ryzyko pomyłek.

## Zachowanie

- W kalendarzu operator może otworzyć „Zbiorczo przeplanuj jazdy” dla aktualnie załadowanego okresu.
- Wybiera od 2 do 20 zaplanowanych jazd.
- Wybiera przesunięcie o 1–14 dni do przodu. System zachowuje godzinę rozpoczęcia i zakończenia w strefie IANA OSK oraz rzeczywisty czas trwania każdej jazdy.
- Opcjonalnie operator wskazuje wspólnego zastępczego instruktora, pojazd lub lokalizację. Puste pole zachowuje dotychczasowe przydziały każdej jazdy.
- Kursant, kurs, status, frekwencja i historia pozostają związane z tymi samymi TrainingSession.
- Zmiana jest wysyłana jako jedna komenda idempotentna. Backend sortuje ID dla deterministycznego porządku blokad, sprawdza każdą wersję i wszystkie kanoniczne konflikty zasobów, a następnie aktualizuje całą paczkę w jednej transakcji.
- Jeżeli choć jedna jazda jest nieaktualna, koliduje z innym zajęciem, trafia w niejednoznaczny czas lokalny albo nie spełnia istniejących reguł kursu/zasobów, cała paczka jest wycofywana.
- UI nie pozwala na przesunięcie, które zmieniłoby rzeczywisty czas trwania na granicy zmiany czasu. Taką pozycję należy przeplanować osobno.

## Granice i bezpieczeństwo

- To nie jest automatyczne przeplanowanie po zapisaniu nieobecności. Operator jawnie zaznacza pozycje i potwierdza wspólne przesunięcie.
- Bez automatycznego anulowania, zmiany kursanta/kursu, zmiany statusu, korekty godzin szkolenia, powiadomień ani rezerwowania zasobów.
- Używane jest istniejące uprawnienie `training_sessions.edit`; brak nowych uprawnień i auto-grantów.
- Maksymalnie 20 pozycji na komendę. Każda ma własną wersję TrainingSession; żądanie ma Idempotency-Key.
- Brak migracji i nowych dostawców. Waitlist pozostaje odrębnym zakresem wymagającym zatwierdzenia polityki właściciela. A21 pozostaje `BLOCKED_EXTERNAL_EVIDENCE`.

## Testy akceptacyjne

- Feature/PostgreSQL: dwie jazdy przenoszą się razem, wersje i claimy są aktualizowane, powiązanie z kursem pozostaje.
- Feature/PostgreSQL: konflikt jednej pozycji wycofuje całą paczkę bez częściowej zmiany.
- Feature: walidacja minimalnej liczby pozycji, unikalnych ID i Idempotency-Key oraz bezpieczny replay identycznego żądania bez ponownego zwiększenia wersji.
- Chromium: operator zaznacza dwie jazdy w kalendarzu, przesuwa je o jeden dzień w czasie OSK i widzi odświeżony grafik.
- Implementation CI i API Contract Gate muszą być zielone na identycznym finalnym SHA przed merge.


## A17 — weryfikacja niezależności od strefy urządzenia

Dodatkowy test Chromium w `tests/Browser/specs/resources-calendar.spec.js` uruchamia operatora w `Pacific/Auckland`, a organizację ustawia na `America/Los_Angeles`. Dwie syntetyczne jazdy z lokalnymi godzinami 10:00 i 12:00 są przesuwane o jeden dzień. Test porównuje UTC instants przed i po zapisie, lokalne etykiety OSK, odrębne daty urządzenia, czas trwania, wersje i powiązanie z tym samym kursem. Sprawdza też idempotency key oraz brak wywołań PKK/PWPW.

Dowód dotyczy istniejącej komendy i UI; nie dodaje endpointu, migracji, uprawnienia, automatycznego przeplanowania ani dostawcy.
