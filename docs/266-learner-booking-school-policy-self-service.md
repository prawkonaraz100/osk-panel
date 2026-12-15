# 266. Samoobsługowa rezerwacja jazd z polityką szkoły

## Cel
Kursant może samodzielnie zarezerwować opublikowany termin, przełożyć rezerwację lub ją anulować. Sposób obsługi i ograniczenia są jawnie konfigurowane przez OSK, a reguły są egzekwowane w transakcyjnych komendach backendu, nie tylko w interfejsie.

## Tryby
- `office_approval` (domyślny): kursant wysyła wniosek, a biuro OSK podejmuje decyzję; wniosek nie blokuje terminu.
- `instant`: kursant rezerwuje opublikowany termin natychmiast. Zapis nadal wymaga dokładnej wersji publikacji, aktualnego aktywnego kursu i atomowej kontroli wspólnych claims zasobów.
- Przełączenie trybu jest dostępne wyłącznie w zarządzaniu ustawieniami organizacji (`organization.settings.manage`), z optimistic concurrency i audytem.
- Globalny `LEARNER_BOOKING_ENABLED` pozostaje awaryjnym kill switchem, domyślnie TRUE; przełącznik per OSK nadal domyślnie FALSE. Żaden OSK nie jest automatycznie aktywowany.

## Polityka szkoły
Wartości początkowe są bezpiecznymi decyzjami produktu i mogą być zmieniane przez szkołę:
- maksymalnie 4 przyszłe rezerwacje kursanta,
- minimalne wyprzedzenie rezerwacji: 12 godzin,
- anulowanie możliwe do granicy 24 godzin przed jazdą,
- zmiana terminu możliwa do granicy 24 godzin przed jazdą.
Zakres konfiguracji: limit 1–12; okna 0–168 godzin. Tryb office approval pozostaje domyślny.

## Egzekwowanie
- Bezpośrednia rezerwacja jest dostępna tylko w trybie instant. W trybie office approval endpoint zwraca błąd reguły; klient musi użyć istniejącego workflow wniosku.
- Limit liczy wszystkie przyszłe rezerwacje kursanta w obrębie organizacji, niezależnie od kursu.
- Rezerwacja weryfikuje minimalne wyprzedzenie i limit w transakcji po uzyskaniu blokad organizacji/kursanta/kursu i przed utworzeniem claimów.
- Przełożenie sprawdza deadline starej rezerwacji, minimalne wyprzedzenie nowego terminu i limit z wyłączeniem rezerwacji, która jest przenoszona. Stary termin jest zwalniany dopiero po ponownej walidacji nowego.
- Anulowanie sprawdza cutoff szkoły przed zwolnieniem claimów.
- Konflikty, stale version, idempotency replay, tenant scope, audyt i atomowość pozostają w istniejących usługach. Bez SMS/e-mail/push i zewnętrznych dostawców.

## Testy
PostgreSQL Feature sprawdza limit przyszłych rezerwacji oraz blokady anulowania/przełożenia po deadline; Chromium E2E utrzymuje workflow office approval i UI zależny od trybu; API Contract Gate opisuje projekcję polityki i status 201 bezpośredniej rezerwacji.
