# A17 — spójność projekcji kursanta w strefie OSK

## Cel

Samodzielny widok kursanta nie może zależeć od strefy urządzenia. Jedna strefa IANA aktywnego OSK steruje datami w dostępnych terminach, formalnych jazdach, wnioskach o termin i historii rezerwacji. API zachowuje instants; interfejs prezentuje je jako czas lokalny organizacji.

## Zakres regresji Chromium

`tests/Browser/learner-booking-fixture.php` tworzy w izolowanej bazie syntetycznej:
- OSK `America/Los_Angeles`;
- aktywny kurs i konto kursanta;
- jedną formalną jazdę praktyczną w przyszłości;
- jeden opublikowany termin jazdy w późniejszym dniu.

`tests/Browser/specs/learner-booking.spec.js` działa w Chromium `Pacific/Auckland` i sprawdza:
- projekcję formalnej jazdy przez `/upcoming` oraz etykietę w sekcji „Zaplanowane jazdy”;
- lokalną etykietę opublikowanej oferty;
- etykietę wniosku przed i po odświeżeniu;
- etykietę historii rezerwacji po jawnej akceptacji przez biuro;
- zgodność API i widoku z `organizations.timezone`, mimo innej strefy przeglądarki.

Przepływ wniosku i akceptacji pozostaje ręczny. Wniosek nie blokuje terminu, akceptacja jest osobną czynnością biura, a fixture działa wyłącznie na syntetycznej szkole w runtime CI.

## Granice i dowód

Nie zmienia się logika rezerwacji, publikacji, uprawnień, ustawień organizacji ani danych produkcyjnych. Nie włącza się funkcji dla żadnej szkoły. Bez SMS/e-mail/push, płatnych dostawców, płatności online, produkcji/demo i zmian PKK/PWPW.

Ten PR zamyka wyłącznie kodowy dowód projekcji kursanta. A17 pozostaje otwarte dla pozostałych projekcji, ręcznego odbioru operatora i prób operacyjnych. CRM pozostaje **NIE WYDAWAĆ**, a A21 `BLOCKED_EXTERNAL_EVIDENCE`.


## Wynik CI PR #451

Na head `371f88ed2f1d85bd3205f7c9851c94a0f206ed7f` Implementation CI `50235584783` i API Contract Gate `50235584795` zakończyły się SUCCESS. Chromium: 141/141, w tym testy `learner-booking.spec.js` dla projekcji formalnych jazd, ofert, wniosków i historii rezerwacji w OSK America/Los_Angeles przy przeglądarce Pacific/Auckland. To dowód CI, nie niezależny odbiór operatora.
