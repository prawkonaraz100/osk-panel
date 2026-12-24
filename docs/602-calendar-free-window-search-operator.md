# 602. Kalendarz — wyszukiwanie wolnych okien jazd

## Obsługa biura

W kalendarzu wybierz **Znajdź wolne okna jazd**. Wskaż lokalny zakres dat OSK, długość jazdy oraz opcjonalnie instruktora, pojazd, lokalizację i kursanta. Zakres obejmuje maksymalnie 90 dni, a długości jazd to 30, 45, 60, 90 lub 120 minut.

Wyniki pokazują propozycje wygenerowane z tygodniowego grafiku instruktora. System odrzuca przedziały nachodzące na jego nieobecności oraz aktywne zajętości wybranych zasobów. Granice przedziałów są półotwarte: koniec jednej jazdy może pokrywać się z początkiem kolejnej.

## Ważne ograniczenia

- Wynik jest projekcją tylko do odczytu. Nie tworzy slotu dostępności, rezerwacji, jazdy, claimu ani oferty waitlisty.
- Propozycja może stać się nieaktualna natychmiast po wyszukaniu. Zapis jazdy ponownie sprawdza wszystkie konflikty w transakcji i pozostaje jedynym źródłem prawdy.
- Czas jest liczony według strefy IANA organizacji i zwracany jako UTC. Niejednoznaczne godziny przy zmianie czasu letniego/zimowego są pomijane, zamiast automatycznie przesuwać termin.
- Lista ma limit 100 pozycji; flaga `truncated` informuje, że istnieją dalsze propozycje.
- Bez wskazania pojazdu lub lokalizacji propozycja nie rezerwuje ani nie gwarantuje dostępności konkretnego zasobu.

## Bezpieczeństwo i prywatność

Endpoint używa istniejącego `calendar.view` i ograniczeń widoczności tenant/resource. Nie dodaje uprawnień, grantów ani nowych tabel. Wyszukiwanie nie wysyła wiadomości i nie komunikuje się z zewnętrznymi dostawcami. Nie zmienia statusów aktywacji funkcji OSK.

## Kontrakt techniczny

`GET /api/v1/calendar/free-driving-windows`

Parametry: `from`, `to`, `duration_minutes`, opcjonalnie `instructor_id`, `vehicle_id`, `location_id`, `student_id`.

OpenAPI: `specs/api/paths/calendar-free-windows.yaml`.
