# 284. Kalendarz — dyspozytornia jazd z indywidualnym przydziałem zasobów

## Problem operacyjny

Kolejka jazd bez pełnego przydziału (#417) oraz atomowy zapis wspólnego zasobu (#419) ograniczały liczbę ręcznych edycji, ale przy zróżnicowanym grafiku biuro nadal nie mogło rozdzielić zaznaczonych jazd pomiędzy różnych instruktorów i pojazdy w jednym przebiegu. Wspólny wybór zasobu nie odzwierciedla realnego planowania dyspozytora.

## Zakres

- Każdy wiersz kolejki otrzymuje niezależny wybór instruktora i pojazdu.
- Kontrolki przydziału aktywują się dla zaznaczonych jazd; bieżące zasoby są pokazane jako kontekst i domyślna wartość.
- Operator może zaznaczyć od 2 do 20 jazd i rozdzielić je pomiędzy różne zasoby.
- Jedno jawne zatwierdzenie wysyła wszystkie przydziały do istniejącego POST /calendar/driving-lessons/bulk-assign.
- Backend zachowuje niezależne wartości dla każdej pozycji, sortuje rekordy dla blokad, weryfikuje tenant, status, typ, wersje i istniejące uprawnienia.
- Zapis pozostaje jedną transakcją. Konflikt dowolnego kursanta, instruktora, pojazdu lub lokalizacji wycofuje całą paczkę.
- Po sukcesie kolejka i kalendarz są odświeżane. Żaden termin, kurs, kursant, status ani naliczenie godzin nie jest zmieniane.

## Granice bezpieczeństwa

- Bez nowych uprawnień, grantów, ról, flag lub automatycznego doboru zasobów.
- Bez rezerwacji dostępności, publikacji slotów, powiadomień i komunikacji z kursantem.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL: dwie zaznaczone jazdy dostają różne pary instruktora/pojazdu w jednym atomowym zapisie; claimy i wersje są spójne.
- PostgreSQL: nieaktualna wersja dowolnej pozycji wycofuje całą paczkę.
- PostgreSQL: konflikt zasobu w dowolnej pozycji wycofuje całą paczkę bez osieroconych claimów.
- Idempotency: replay nie zwiększa wersji ponownie.
- Chromium: dyspozytor zaznacza dwie pozycje, ustawia zasoby w osobnych wierszach, potwierdza jedną operację i widzi odświeżoną kolejkę.
- Pełne Implementation CI i API Contract Gate muszą być zielone na identycznym finalnym SHA przed merge.
