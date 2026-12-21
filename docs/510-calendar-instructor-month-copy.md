# 510. Kopiowanie miesiąca instruktora z podglądem konfliktów

## Zakres

Dodano kopiowanie zaplanowanych jazd praktycznych jednego instruktora z wybranego miesiąca OSK do odpowiadającego miesiąca następnego. Zachowane są dzień miesiąca, lokalna godzina, czas trwania, kursant, kurs, instruktor, pojazd i lokalizacja. Operacja obsługuje maksymalnie 50 jazd na jedno kopiowanie.

## Przepływ

1. Operator wybiera miesiąc źródłowy i aktywnego instruktora.
2. System pobiera zaplanowane jazdy praktyczne z pełnego miesiąca według strefy IANA OSK.
3. Każda jazda jest mapowana na ten sam numer dnia następnego miesiąca. Jeśli dzień nie istnieje, operacja blokuje podgląd — nie przesuwa terminu automatycznie.
4. Serwerowy preflight istniejącego endpointu sprawdza kursanta, instruktora, pojazd, lokalizację, nieobecności i dokumenty.
5. Każdy konflikt wymaga jawnej decyzji operatora o pominięciu. Bezkonfliktowe pozycje są zapisywane jednym jawnym, atomowym poleceniem przez istniejący bulk-copy.
6. Backend ponownie weryfikuje uprawnienia, tenant, kurs i claims oraz zapisuje kanoniczny audyt.

## Granice

Brak nowych endpointów, migracji, uprawnień, grantów, automatycznego umawiania, automatycznego pomijania konfliktów, SMS/e-mail/push, płatnych dostawców, płatności, wdrożeń lub aktywacji funkcji dla OSK. CRM NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE.

## Testy

PostgreSQL feature i Chromium E2E obejmują kopiowanie do następnego miesiąca, zachowanie zasobów, konflikt docelowy, domyślną blokadę zapisu, jawne pominięcie i zachowanie miesiąca źródłowego.
