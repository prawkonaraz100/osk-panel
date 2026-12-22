# 545. CRM — wyszukiwalne, stronicowane archiwum leadów

## Luka operacyjna

Archiwum leadów zwracało maksymalnie 100 rekordów, bez stronicowania i wyszukiwania. Interfejs nie pokazywał też całkowitej liczby wyników. W większej szkole starszy zarchiwizowany lead mógł być niewidoczny, a operator nie miał sposobu, by odnaleźć go i przywrócić z poziomu archiwum.

## Zmiana

- GET /api/v1/sales/archived-leads obsługuje q, page i per_page (10/25/50; domyślnie 25).
- Wyszukiwanie obejmuje imię, nazwisko, e-mail bez rozróżniania wielkości liter oraz cyfry znormalizowanego telefonu.
- Wyniki, licznik i granice stron są liczone po tenant-scoped filtrze archiwum; nie ma globalnego limitu 100.
- Interfejs pokazuje łączną liczbę, bieżącą stronę, stan ładowania, błąd, pusty wynik i brak dopasowań. Wyszukiwanie i zmiana rozmiaru strony wracają do strony 1.
- Przywrócenie nadal używa istniejącego polecenia z If-Match, kluczem idempotencji i audytem. Wyszukiwanie i nawigacja nie zapisują danych.
- Projekcja nie ujawnia PESEL, PKK, dokumentów, danych kursów ani płatności.

## Bezpieczeństwo i granice

Wyłącznie istniejące sales_leads.archive, aktywna organizacja i tenant-scoped query. Bez nowych uprawnień, grantów, migracji, endpointów mutujących, automatycznego przywracania, anonimizacji, wysyłek, dostawców, produkcji/demo lub aktywacji CRM. CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- PostgreSQL: 11 rekordów jednej organizacji dzieli się na strony 10+1; wyszukiwanie nazwiska zwraca jeden rekord; archiwum drugiej organizacji nie miesza się z wynikami.
- Chromium: tworzy i archiwizuje 11 syntetycznych leadów, sprawdza licznik, rozmiar strony, wyszukiwanie ostatniego rekordu, czyszczenie wyszukiwania i przejście na stronę 2.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.