# 285. Kalendarz — mobilny plan dnia instruktora

## Problem operacyjny

Widok tygodniowy instruktorów jest wygodny do porównywania wielu grafik na komputerze, ale na telefonie wymaga poziomego przewijania kolumn i utrudnia szybkie sprawdzenie własnego dnia. Tomasz wskazał wygodę mobilną i obsługę dotykową/klawiaturą jako priorytet kalendarza.

## Zachowanie

- W widoku „Instruktorzy” ekran do 760 px pokazuje dedykowany plan jednego instruktora na wybrany dzień; desktopowy tygodniowy board pozostaje dostępny na większych ekranach.
- Operator wybiera instruktora z tej samej, już autoryzowanej listy co widok tygodniowy. Zmiana filtra zasobów nie może pozostawić wybranego instruktora spoza aktywnego zakresu.
- Plan dnia pokazuje chronologicznie jazdy i inne wpisy przypisane do instruktora, z lokalnymi godzinami, kursantem, pojazdem i statusem.
- Podsumowanie prezentuje liczbę jazd, zaplanowane, zakończone i łączny czas dnia.
- Dotykowe przyciski poprzedni/następny dzień i „Dzisiaj” zmieniają datę bez zmiany autoryzowanego zakresu danych.
- Otwieranie szczegółów jazdy i edycja zaplanowanej jazdy korzystają z istniejących drawerów i autoryzacji.
- Wszystkie cele dotykowe mają co najmniej 44 px; panel nie powoduje poziomego overflow całej strony.

## Granice bezpieczeństwa

- Widok korzysta z istniejącego tenant-scoped /calendar/events i bieżących filtrów/zakresów widoczności. Nie wprowadza nowego endpointu ani uprawnienia.
- Parametr URL i wybór UI nie rozszerzają zakresu instruktora; lista opcji pochodzi z istniejącej projekcji instructorWeekColumns.
- Brak nowych zapisów, automatycznych zmian, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium przy szerokości 390 px weryfikuje wybór instruktora, odfiltrowanie wpisów innego instruktora, nawigację dzień wstecz/naprzód, otwarcie szczegółów jazdy i brak overflow.
- Dotychczasowy tygodniowy board pozostaje dostępny na desktopie.
- Pełne frontend quality, PostgreSQL runtime, Chromium, Implementation CI i API Contract Gate na tym samym SHA przed merge.
