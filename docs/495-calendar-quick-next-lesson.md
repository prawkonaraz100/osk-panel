# 495. Szybkie umawianie kolejnej jazdy z kontekstu kursanta

## Cel

Po zakończonej albo odwołanej jeździe biuro może uruchomić planowanie następnej jazdy bez ponownego wyszukiwania kursanta. Funkcja korzysta z istniejącego generatora propozycji grafiku i istniejącego formularza tworzenia jazdy.

## Przebieg

1. W szczegółach zakończonej lub odwołanej jazdy operator wybiera „Umów kolejną jazdę”.
2. Panel pobiera aktywne kursy wskazanego kursanta i wymaga jawnego wyboru, jeżeli jest ich więcej niż jeden.
3. Dla par instruktor–pojazd generowany jest read-only preview w istniejącym endpointzie propozycji, w zakresie maksymalnie 14 dni i z czasem jazdy 45/60/90/120 minut.
4. Wynik pokazuje najbliższe wolne propozycje dla każdej sprawdzonej pary. Kandydat pochodzi z tygodniowego szablonu instruktora; backend sprawdza istniejące claims, nieobecności i opublikowane sloty.
5. Wybór terminu zamyka podgląd i otwiera istniejący formularz jazdy z kursem, kursantem, instruktorem, pojazdem, datą, godziną i czasem wstępnie wypełnionymi.
6. Formularz wykonuje ponowny preflight. Nie ma automatycznego zapisu; jazda powstaje dopiero po jawnym kliknięciu „Zapisz”.

## Integralność i bezpieczeństwo

- Preview nie tworzy jazdy, rezerwacji, slotu ani resource claim.
- Wykorzystywane jest istniejące uprawnienie `training_sessions.create` i istniejący tenant/scope authorization; brak nowych uprawnień i auto-grantów.
- Backend generatora pozostaje źródłem prawdy dla konfliktów. Istniejący formularz ponownie wykonuje preflight, a zapis ponownie waliduje wszystkie zasoby.
- Bez automatycznego przydzielania, automatycznego zapisu, SMS/e-mail/push, nowych płatnych dostawców, produkcji/demo, aktywacji funkcji OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 pozostaje **OPEN**; A21 pozostaje **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

- Feature/PostgreSQL: zachowane autoryzacja tenant/scope, aktywny kurs, konflikty zasobów i nieobecności są weryfikowane przez istniejący generator; preview nie tworzy jazd ani claims.
- Chromium: zakończona jazda → „Umów kolejną jazdę” → wybór kursu i wolnej pary instruktor–pojazd → wybór terminu → istniejący formularz z kompletnym prefill.
- Chromium: przed jawnym zapisem liczba jazd i claims pozostaje bez zmian; anulowanie formularza nie tworzy jazdy.
- Chromium: zapis po jawnym potwierdzeniu tworzy dokładnie jedną jazdę z wybranym kursem, instruktorem, pojazdem i terminem.
- Pełne Implementation CI i API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed merge.
