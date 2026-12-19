# 483. Kalendarz — mobilne przełączanie perspektywy zasobów dyspozytorni

## Luka operacyjna

Dyspozytornia dnia łączy już widok instruktorski i pojazdowy, pokazuje braki przydziału i obsługuje jawne edytowanie oraz atomowe zakończenie jazd. Na telefonie obie listy zasobów były jednak renderowane jedna pod drugą. Przy większej flocie i liczbie instruktorów operator musiał przewijać długi ekran, aby przejść między dwiema perspektywami tej samej dyspozycji.

Istniejące mobilne agendy instruktora i pojazdu (#285, #397) są widokami jednego zasobu. Nie rozwiązują przełączania dwóch zsynchronizowanych grup w dyspozytorni, więc ta zmiana nie dubluje ich funkcji.

## Zachowanie

- Na szerokości do 760 CSS px dyspozytornia pokazuje przełącznik „Instruktorzy” / „Pojazdy”.
- Domyślną perspektywą mobilną są instruktorzy; wybór drugiej perspektywy jest natychmiastowy i nie wykonuje żądania API.
- Aktywna perspektywa ma aria-pressed=true, a przyciski wskazują właściwą grupę przez aria-controls.
- Nieaktywna grupa jest ukryta wyłącznie na wąskim ekranie. Na desktopie obie grupy pozostają równocześnie widoczne, bez zmiany dotychczasowego układu.
- Podsumowanie dyspozytorni, sekcja „Wymaga przydziału”, zbiorcze zakończenie i wszystkie akcje pozostają dostępne niezależnie od wybranej perspektywy.
- Przełączenie nie zmienia filtrów, zakresu tenant/resource, danych, kolejności, edycji ani zapisów.
- Cele dotykowe mają minimum 44 px, a stan aktywny jest oznaczony tekstowo i semantycznie, nie tylko kolorem.

## Bezpieczeństwo i granice

Wyłącznie prezentacja istniejącej projekcji GET /api/v1/calendar/events. Bez nowego endpointu, migracji, uprawnienia, grantu, roli, feature flag, auto-przydziału, zapisu, rezerwacji lub poszerzenia zakresu danych. Edycja nadal korzysta z istniejącego wersjonowanego edytora, a operacje zbiorcze z dotychczasowych autoryzowanych poleceń.

Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium 390 px: domyślnie widoczna grupa instruktorów, grupa pojazdów ukryta.
- Chromium: wybór „Pojazdy” przełącza widoczną grupę i aktualizuje aria-pressed; grupa instruktorów zostaje ukryta.
- Chromium: kolejka „Wymaga przydziału” pozostaje widoczna i zachowuje tę samą jazdę po przełączeniu.
- Chromium: brak poziomego overflow całej strony.
- Istniejący test desktopowy nadal dowodzi równoczesnej widoczności obu grup i poprawności projekcji.
- Pełne Implementation CI oraz API Contract Gate muszą przejść na identycznym finalnym SHA przed merge.
