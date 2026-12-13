# 240. Dostępna klawiaturowo i dotykowo edycja/przesuwanie jazdy

## Luka
Przenoszenie jazdy metodą drag-and-drop nie jest wygodne ani dostępne dla osób korzystających wyłącznie z klawiatury lub ekranu dotykowego. Nie może być jedyną ścieżką zmiany terminu.

## Zmiana
- Każda zaplanowana formalna jazda w tygodniowym widoku instruktorów ma osobną akcję „Edytuj / przesuń”.
- Akcja ma jawny, unikalny accessible name z nazwą jazdy, jest natywnym przyciskiem i działa przez Enter/Space.
- Otwiera ten sam edytor wersjonowanej zmiany harmonogramu; użytkownik może zmienić datę, godzinę, instruktora, pojazd i lokalizację, a zapis nadal wymaga potwierdzenia.
- Minimalny target dotykowy ma 44px wysokości, a fokus klawiatury ma widoczny obrys.
- Drag-and-drop pozostaje skrótem dla myszy, nie wymaganą metodą interakcji.

## Granice
- Nie zmieniono endpointów, modelu danych, uprawnień, tenant scoping, wersjonowania If-Match, idempotencji ani serwerowej kontroli ScheduleClaimService/PostgreSQL.
- Nie umożliwiono edycji kursanta/kursu ani jazd zakończonych/anulowanych.
- Bez migracji, providerów, auto-grantów, kolejki oczekujących, powiadomień, produkcji/demo i aktywacji funkcji OSK.

## Testy
Chromium E2E ustawia fokus na dedykowanej akcji, uruchamia ją klawiszem Enter, weryfikuje otwarcie edytora, zmienia termin, a następnie sprawdza PATCH z If-Match: v1, odpowiedź ETag: v2 i zachowany status planned.
