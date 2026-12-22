# 542. Kalendarz — wyszukiwanie i kontekst zasobów w zbiorczej zmianie przydziału

## Luka operacyjna

Panel zbiorczej zmiany instruktora, pojazdu lub lokalizacji prezentował chronologiczną listę zaplanowanych jazd, ale bez wyszukiwania i bez pełnego kontekstu aktualnych zasobów. Przy dłuższym okresie operator musiał ręcznie przeglądać pozycje, aby odnaleźć właściwe jazdy i odróżnić podobne nazwy lub godziny.

## Zachowanie

- Pole wyszukiwania zawęża widoczne jazdy po nazwie, dacie i godzinie OSK, identyfikatorze kursanta oraz bieżącej nazwie instruktora, rejestracji/modelu pojazdu i nazwie/mieście lokalizacji.
- Wyszukiwanie ignoruje wielkość liter i polskie znaki diakrytyczne.
- Każda pozycja pokazuje datę i godzinę OSK oraz bieżącego instruktora, pojazd i lokalizację; brak lub niedostępność zasobu są jawnie opisane.
- Licznik rozróżnia liczbę widocznych jazd, wszystkie jazdy w załadowanej projekcji i liczbę zaznaczonych jazd.
- Brak wyników wyszukiwania jest odrębny od braku zaplanowanych jazd w projekcji.
- Filtrowanie jest wyłącznie lokalne. Zaznaczenie pozostaje aktywne, gdy dana jazda zostaje tymczasowo ukryta przez wyszukiwanie; operator może ją odznaczyć po wyczyszczeniu filtra.
- Zmiana tekstu wyszukiwania nie uruchamia preflightu, zapisu, rezerwacji ani dodatkowego żądania.

## Integralność i granice

Nie zmienia się wybór 2–20 jazd, serwerowy per-lesson reschedule-preflight, jawna decyzja pominięcia konfliktu, idempotentny zapis bezkonfliktowej paczki, aktualne wersje, atomowość, tenant/resource authorization, claims ani audyt. Bez nowych endpointów, migracji, uprawnień, grantów i persystencji.

Bez produkcji/demo, automatycznej aktywacji funkcji dla OSK, płatności, płatnych dostawców, SMS/e-mail/push i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Chromium: wyszukanie fragmentu nazwy bez polskich znaków odnajduje jazdę z polskimi znakami.
- Chromium: pozycja pokazuje aktualnego instruktora i pojazd.
- Chromium: licznik wyników i zaznaczeń jest spójny.
- Chromium: zaznaczona jazda pozostaje zaznaczona po ukryciu i ponownym pokazaniu przez wyszukiwanie.
- Istniejące testy podglądu konfliktów, jawnego pominięcia, atomowego zapisu, tenant scope, wersjonowania i idempotencji pozostają aktywne.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
