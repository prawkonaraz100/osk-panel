# 528. Kalendarz — liczniki zasobów w mobilnej dyspozytorni tygodnia

## Luka w aktualnym main przed zmianą

Tygodniowy warsztat dyspozytorski ma już mobilny przełącznik perspektywy instruktorów i pojazdów, ale przyciski nie informują, ile zasobów zawiera każda przefiltrowana lista. Dzienna dyspozytornia pokazuje takie liczniki, więc zachowanie obu widoków było niespójne. Test Chromium tygodniowej dyspozytorni sprawdzał jedynie `aria-controls`, nie sprawdzał faktycznej zmiany widoczności ani stanu `aria-pressed`.

## Zmiana

- Przyciski mobilne pokazują liczbę zasobów z bieżącej projekcji po zastosowaniu istniejących filtrów.
- Stabilne identyfikatory testowe pozwalają sprawdzić każdą perspektywę.
- Fokus klawiatury otrzymuje widoczny obrys.
- Przełączenie zmienia wyłącznie prezentację. Nie wykonuje żądań API, nie modyfikuje filtrów ani danych.
- Kolejka „Wymaga przydziału” pozostaje widoczna niezależnie od wybranej perspektywy.
- Na desktopie obie perspektywy nadal są widoczne równocześnie.

## Testy

Chromium przy szerokości 390 px sprawdza liczniki, domyślną perspektywę instruktorów, fokus klawiatury, przełączenie na pojazdy i z powrotem, synchronizację `aria-pressed`, ukrywanie nieaktywnej grupy oraz stałą widoczność kolejki braków. Po powrocie do desktopu sprawdzana jest równoczesna widoczność obu perspektyw.

## Granice i bezpieczeństwo

Tylko prezentacja istniejących danych. Bez endpointów, migracji, uprawnień, grantów, nowych danych, auto-przydziału, zapisów, rezerwacji i zmian tenant scope. Bez SMS/e-mail/push, płatnych dostawców, PKK/PWPW, wdrożeń produkcyjnych/demo i automatycznej aktywacji funkcji dla OSK.

CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

Pełne Implementation CI oraz API Contract Gate muszą zakończyć się sukcesem na identycznym finalnym SHA przed merge.
