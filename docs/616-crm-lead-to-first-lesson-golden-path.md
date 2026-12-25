# 616. CRM — kompletna ścieżka lead → kursant → kurs → pierwsza jazda

## Luka operacyjna

Repozytorium ma osobne testy CRM lead lifecycle, konwersji do kursanta, tworzenia kursu, kolejki spraw kursantów i planowania kolejnej jazdy. Brakuje jednego browser golden path, który przechodzi przez te granice jako rzeczywisty proces biura i sprawdza zachowanie danych po każdym handoffie. Rozdzielone testy nie wykrywają regresji utraty kontekstu pomiędzy CRM, profilem kursanta i kalendarzem.

## Zakres tej pozycji

- Zbudować jeden pełny scenariusz Chromium od utworzenia i kwalifikacji leada, przez konwersję do kursanta, jawne utworzenie aktywnego kursu, aż do planowania pierwszej praktycznej jazdy.
- Używać rzeczywistych formularzy, endpointów, PostgreSQL i istniejących uprawnień; bez mockowania domenowego backendu.
- Weryfikować trwałość relacji lead–kursant–kurs, poprawny handoff do planera oraz zachowanie wybranego kursanta i kursu po nawigacji/odświeżeniu.
- Sprawdzić, że propozycja terminu jest tylko odczytem, a zapis jazdy następuje dopiero po osobnym, świadomym potwierdzeniu operatora.
- Po zapisie potwierdzić w API i kolejce spraw kursantów, że kurs ma przyszłą jazdę praktyczną; ponowny odczyt nie może tworzyć duplikatów.
- Utrzymać tenant isolation, default-deny i istniejące scope'y; bez nowych grantów, ról lub auto-grantów.

## Poza zakresem

Bez auto-umawiania, self-bookingu kursanta, automatycznego tworzenia kursów/jazd, SMS/e-mail/push, płatności, płatnych dostawców, PKK/PWPW, produkcji/demo i aktywacji CRM dla szkół. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Akceptacja

- Chromium: cały proces lead → kwalifikacja → konwersja → kurs → planowanie → jawny zapis pierwszej jazdy.
- PostgreSQL/API: identyfikatory i relacje pozostają spójne, zapis jest idempotentny względem ponownego odczytu, zakres organizacji nie wycieka.
- Negatywna kontrola: brak aktywnego kursu, brak uprawnień lub niedostępny preflight nie mogą prowadzić do zapisu.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.
