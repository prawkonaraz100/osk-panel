# 543. Kalendarz — wyszukiwanie i kontekst zbiorczego przeplanowania jazd

## Luka operacyjna

Panel zbiorczego przeplanowania pozwala wybrać 2–20 zaplanowanych jazd i przesunąć je o określoną liczbę dni, ale przy większej liczbie pozycji operator musi ręcznie przeglądać listę. Brakuje wyszukiwania po danych jazdy oraz wyraźnego licznika wyników i zachowania kontekstu zasobów.

## Zachowanie

- Lokalne wyszukiwanie po nazwie jazdy, dacie i godzinie OSK, identyfikatorze i nazwie kursanta, bieżącym instruktorze, pojeździe (rejestracja, marka, model) oraz lokalizacji i mieście.
- Wyszukiwanie ignoruje wielkość liter i polskie znaki diakrytyczne.
- Każdy wiersz pokazuje bieżącego instruktora, pojazd i lokalizację wraz z datą i godziną OSK.
- Licznik rozróżnia widoczne pozycje, wszystkie zaplanowane jazdy w załadowanej projekcji i zaznaczone jazdy.
- Zaznaczenie pozostaje aktywne, gdy jazda zostanie chwilowo ukryta przez wyszukiwanie; po wyczyszczeniu filtra można ją odznaczyć.
- Brak wyników wyszukiwania jest odrębny od braku zaplanowanych jazd w projekcji.
- Zmiana tekstu nie wywołuje preflightu, zapisu ani dodatkowego żądania.

## Integralność

- Bez zmian w komendzie POST /api/v1/calendar/driving-lessons/bulk-reschedule, jej Idempotency-Key, transakcyjności, wersjonowaniu, regułach DST, tenant scope i autoryzacji.
- Przesunięcie nadal wymaga jawnego zaznaczenia 2–20 pozycji i potwierdzenia operatora.
- Wyszukiwanie i filtrowanie są wyłącznie prezentacyjne; ukryte zaznaczenie nadal należy do komendy, dopóki operator go nie odznaczy.
- Bez nowych endpointów, migracji, uprawnień, grantów, auto-przeplanowania, powiadomień, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium: wyszukanie nazwy z polskimi znakami działa po wpisaniu wersji bez znaków diakrytycznych.
- Chromium: wiersz pokazuje instruktora, rejestrację/model pojazdu i lokalizację/miasto.
- Chromium: widoczny / łączny / zaznaczony licznik aktualizuje się po filtrowaniu.
- Chromium: zaznaczone pozycje pozostają zaznaczone po ukryciu, braku wyników i przywróceniu listy.
- Chromium: zapis przesuwa wyłącznie jawnie zaznaczone pozycje; wyszukiwanie nie zmienia zakresu operacji.
- Istniejące PostgreSQL/runtime, DST, atomowość, idempotencja, konflikt i If-Match pozostają bez zmian.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
