# 406. Kalendarz — macierz propozycji instruktor–pojazd w strefie OSK (A17)

## Luka i zakres

PR #452 sprawdził strefę OSK dla porównania już opublikowanych terminów kursanta. Odrębnym przepływem jest generator propozycji: wykonuje osobny preview dla każdej pary instruktor–pojazd, a następnie pozwala wybrać jedną parę i zaakceptować jej terminy. Testy macierzy #289 sprawdzały izolację czterech kombinacji, ale nie dowodziły jednocześnie, że ich daty i kandydaci pozostają w czasie OSK przy innej strefie przeglądarki.

## Dowód dodany w PR #453

Chromium działa w `Pacific/Auckland`, a syntetyczna organizacja ma `America/Los_Angeles`. Dla jednego lokalnego dnia OSK test:
- zapisuje identyczny tygodniowy przedział 09:00–11:00 dla dwóch instruktorów;
- porównuje dwie pary pojazdów, otrzymując cztery niezależne żądania preview;
- sprawdza, że każde żądanie używa lokalnego dnia `2026-09-15` i każda odpowiedź zwraca dwa wolne kandydaty bez konfliktów;
- sprawdza instants UTC `2026-09-15T16:00:00Z` i `2026-09-15T17:00:00Z`, odpowiadające 09:00 i 10:00 w Los Angeles;
- po wyborze jednej pary potwierdza etykiety 09:00 i 10:00 w UI, a nie godziny dnia następnego z Auckland;
- jawnie akceptuje wybraną parę i sprawdza, że zapisane jazdy mają wyłącznie wskazanego instruktora i pojazd.

## Granice

Test używa syntetycznych danych w CI. Nie dodaje endpointów, migracji, uprawnień, grantów ani aktywacji funkcji. Preview pozostaje bez zapisu; zapis następuje dopiero po jawnej akceptacji. Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo i zmian PKK/PWPW.

A17 pozostaje otwarte dla pozostałych projekcji, pełnego audytu i niezależnego odbioru operatora. CRM pozostaje **NIE WYDAWAĆ**, A21 `BLOCKED_EXTERNAL_EVIDENCE`.

## Pierwsza weryfikacja CI

Pierwszy Implementation CI (`50244023671`) wykrył wyłącznie błąd testu: asercja negatywna Playwright została wykonana na locatorze obejmującym dwa elementy, co uruchomiło strict-mode violation. 142 pozostałe testy Chromium przeszły, a wszystkie joby poza browser E2E zakończyły się sukcesem. Nie był to błąd logiki strefy czasu ani produktu. Asercje zostały poprawione tak, aby sprawdzały każdy wiersz kandydata osobno; testy nie zostały osłabione. API Contract Gate `50244023641` zakończył się SUCCESS na poprzednim SHA. Pełne bramki muszą zostać ponowione na poprawionym finalnym SHA.

## Finalny wynik weryfikacji

Po poprawce testu finalny SHA przed synchronizacją wyniku w dokumentacji: `9656c184b38d56580ed417fe1b3e6a9740bd077d`. Implementation CI `50245817954` zakończył się SUCCESS; API Contract Gate `50245817980` zakończył się SUCCESS na tym samym SHA. Chromium: **143/143 PASS**; nowy test `A17 proposal resource-combination matrix uses the OSK timezone` przeszedł w 6,8 s i wypisał `CALENDAR_A17_PROPOSAL_COMBINATION_TIMEZONE_PASS`. Wszystkie trzy PostgreSQL runtime shardy, runtime migrations/restore, backend/frontend quality, contracts/traceability i secret scan zakończyły się SUCCESS. Release artifact był pominięty zgodnie z trybem PR. Zmiana tej dokumentacji wymaga ponowienia pełnych bramek na nowym finalnym SHA przed merge.
