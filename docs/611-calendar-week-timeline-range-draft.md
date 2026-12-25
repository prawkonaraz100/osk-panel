# 611. Kalendarz — tworzenie szkicu jazdy przez zaznaczenie zakresu w tygodniowej osi czasu

## Luka operacyjna

Tygodniowa oś czasu pozwala kliknąć pojedynczy slot i otworzyć formularz z godziną początkową, ale długość trzeba potem ręcznie przepisać. Przy planowaniu wielu jazd operator powtarza edycję pola czasu trwania, mimo że widoczny zakres siatki już reprezentuje rzeczywisty przedział.

## Zachowanie

- W widoku „Tydzień · oś” operator może przeciągnąć wskaźnik po slotach 30-minutowych, aby zaznaczyć początek i długość nowej jazdy.
- Zakres działa w obu kierunkach: wcześniejszy slot staje się początkiem, a różnica rzeczywistych minut osi jest długością jazdy.
- Obsługiwany zakres wynosi 30 minut–4 godziny. Zakres poza limitem nie otwiera formularza i nie wykonuje zapisu.
- Zaznaczenie otwiera istniejący formularz z typem „Jazda”, lokalną datą OSK, godziną początku i wstępnie ustawionym czasem trwania. Kursant i zasoby pozostają do jawnego wyboru operatora.
- Pojedyncze kliknięcie nadal otwiera dotychczasowy formularz z domyślną długością; klawiaturowa ścieżka nie zależy od przeciągania.
- Godziny startowe muszą być jednoznaczne w strefie IANA OSK. Niejednoznaczny slot DST pozostaje wyłączony. Długość jest liczona z elapsed minutes osi, a nie z różnicy tekstowych etykiet zegara.
- Otwarcie szkicu nie wykonuje POST/PATCH, nie tworzy rezerwacji, claimu ani jazdy. Zapis pozostaje w istniejącym, jawnym formularzu i używa istniejącej walidacji serwerowej.

## Integralność i granice

- Wyłącznie istniejąca projekcja GET /api/v1/calendar/events i formularz utworzenia jazdy.
- Bez nowych endpointów, tabel, migracji, uprawnień, grantów, ról, claims lub trwałej persystencji.
- Bez automatycznego planowania, przydziału, rezerwacji, auto-save lub powiadomień.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznej aktywacji OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE; default-deny bez zmian.

## Testy akceptacyjne

- Chromium: przeciągnięcie 10:00→11:30 otwiera formularz jazdy 10:00 o długości 01:30.
- Chromium: przeciągnięcie wstecz 11:00→10:00 normalizuje początek do 10:00 i ustawia 01:00.
- Chromium: pojedyncze kliknięcie slotu zachowuje dotychczasową ścieżkę klawiaturową i domyślną długość.
- Chromium: otwarcie szkicu nie wykonuje mutacji; jawny submit pozostaje jedynym zapisem.
- Chromium: zakresy krótsze niż 30 minut i dłuższe niż 4 godziny są odrzucane bez otwierania formularza.
- Chromium i testy osi czasu zachowują semantykę strefy OSK, w tym rzeczywisty elapsed time przy zmianach DST.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed Ready/merge.

## Status

IN_PROGRESS — oczekuje na pełne testy Chromium, traceability i obie bramki CI.


## Klasyfikacja regresji CI i korekta

- Regresja drag-select: zakończenie gestu było nasłuchiwane na lokalnej osi, mimo że setPointerCapture retargetuje pointerup do elementu przechwytującego. Końcowy handler jest teraz rejestrowany na document w fazie capture, a sekwencja jest wiązana z pointerId i dniem zapisanym w anchorze. pointercancel czyści wyłącznie pasującą sekwencję. Nie zmieniono progów ani asercji testu.
- Regresja dropu na okno instruktora: źródłem prawdy jest instant starts_at opublikowanego slotu, nie ponownie złożona para lokalna data/godzina. Ten sam instant trafia do edytora, który prezentuje go w strefie IANA OSK i zachowuje elapsed duration przenoszonej jazdy. Zwykłe dropy na dzień/slot nadal używają dotychczasowej ścieżki daty i godziny.
- Test regresyjny dropu nadal wymaga dokładnego 2026-09-15T09:00 i 2026-09-15T10:00 w edytorze przy przeglądarce Auckland oraz OSK Europe/Warsaw; zapis nadal jest blokowany do jawnego potwierdzenia.
- Walidacja pozostaje wymagana na jednym finalnym SHA: Implementation CI i API Contract Gate muszą mieć SUCCESS. Brak rerunów maskujących, skipów i osłabiania asercji.


## Korekta po regresji na SHA fce044e

- Drag-select: usunięto pointer capture z przycisku źródłowego. Pointer capture retargetuje zdarzenie pointerup do początku gestu, podczas gdy resolver zakresu musi otrzymać rzeczywiste współrzędne zwolnienia nad slotem końcowym. Dokument obsługuje pointerup oraz mouseup w fazie capture; pierwszy handler zużywa anchor, więc nie ma podwójnego otwarcia. pointercancel nadal czyści anchor. Zakres i istniejące asercje pozostają bez zmian.
- Drop na okno instruktora: dokładny instant startsAt jest teraz jawnie zachowywany w typie i kopiowany do stanu lessonDropTarget; edytor formatuje go na civil minute strefy OSK przez localMinute, a nie strefę przeglądarki. Koniec jazdy jest liczony jako elapsed duration od tego instant i również formatowany w strefie OSK. Test pozostaje uruchamiany z przeglądarką Auckland i OSK Europe/Warsaw, z wymaganiem 09:00–10:00 przed potwierdzeniem oraz kontrolą braku PATCH przed zapisem.
- Obie ścieżki pozostają szkicem do jawnej interakcji. Nie zmieniono endpointów, uprawnień, walidacji serwerowej, testowych oczekiwań ani bramek CI.


## Korekta po Implementation CI na SHA 7640e8c

- TypeScript: `CalendarView` musi zawierać wszystkie rzeczywiście obsługiwane widoki (w tym `instructors`, `vehicles`, `student`, `unassigned`, `worktime`, `utilization`). `LessonDropTarget` jest odrębnym typem obiektu celu dropu i nie może zawierać wartości widoków; obiekt zachowuje `startsAt` oraz opcjonalne identyfikatory zasobów. To usuwa źródło kaskady TS2367/TS2345/TS2339 i zapobiega przekazywaniu tekstowych widoków do edytora jazdy.
- Drag-select: zwolnienie wskaźnika rozwiązuje najbliższy rzeczywisty wiersz osi czasu w obrębie dnia, zamiast wymagać, aby współrzędna mieściła się w prostokącie slotu-przycisku. Nadal odrzucane są punkty poza płótnem, nad kartą wydarzenia oraz wyłączone sloty; granice czasu i brak zapisu pozostają niezmienione.
- Natywny drag karty: test wybiera punkt na powierzchni karty, odrzucając zagnieżdżone przyciski/elementy interaktywne jako źródło gestu. Gdy sama karta jest przyciskiem, pozostaje prawidłowym źródłem. Próg ruchu nie jest asercją biznesową i został zwiększony, aby gest Chromium jednoznacznie przekroczył próg natywnego drag.
- Kolejka nieprzypisanych jazd: test przechodzi przez dwa niezależne dropy (zmiana instruktora, następnie pojazdu), wymaga otwarcia edytora, zachowania wersji i jawnego PATCH dopiero po kliknięciu zapisu. Nie zmieniono asercji integralności ani nie dodano automatycznego zapisu.
- Ta korekta jest niezweryfikowana do czasu zakończenia pełnego Implementation CI i API Contract Gate na tym samym SHA.


## Korekta po Implementation CI na SHA b41aa6f

- Zweryfikowany log runu 51676056495 / job 159739932995 nie zawierał opisanego w zgłoszeniu testu `drops an unassigned lesson on instructor availability in the school timezone`. Faktyczny jedyny failing test to `calendar week time grid drag-selects an exact lesson duration without saving` (83 passed / 1 failed, brak dialogu po drag 11:00→12:30). Dlatego nie wolno utożsamiać przekazanego opisu z dowodem z tego runu.
- Przyczyna w resolverze zakresu: wiersze osi `.day-timeline-row` mają CSS `height: 0`, a przycisk slotu ma wysokość 30 px. Liczenie najbliższego wiersza względem jego środka (który pokrywa się z górną krawędzią) nie odzwierciedla fizycznego hit-targetu slotu. Resolver korzysta teraz najpierw z fizycznego punktu `elementFromPoint`, następnie z event target tylko wtedy, gdy jego prostokąt zawiera współrzędne zwolnienia, a na końcu z prostokątów rzeczywistych przycisków slotów. Nadal odrzuca drop/zwolnienie na karcie wydarzenia, wyłączony slot i współrzędne poza płótnem.
- Dodano niezależny test Chromium pełnego scenariusza kolejki: nieprzypisana jazda z kolejki → opublikowane okno dostępności instruktora → edytor w strefie Europe/Warsaw przy przeglądarce Pacific/Auckland → brak PATCH przed jawne kliknięcie zapisu → wersjonowany PATCH i potwierdzona zmiana instruktora. To uzupełnia istniejące testy dropu planowanej jazdy i przydziału nieprzypisanej jazdy do dnia zasobu.
- Nie zmieniono timeoutów ani asercji. Korekta pozostaje niezweryfikowana do pełnego SUCCESS obu bramek na jednym finalnym SHA.


## Klasyfikacja po Implementation CI na SHA 269b869

- Drop na opublikowane okno zasobu jest zmianą jednego wymiaru przydziału: okno instruktora ustawia instruktora, a okno pojazdu ustawia pojazd. Drugi zasób pozostaje taki, jaki był w źródłowej jeździe; nie wolno go automatycznie czyścić ani podstawiać z fixture. Dlatego planowana jazda z przypisanym pojazdem zachowuje go po dropie na instruktora, a jazda z kolejki bez pojazdu nadal ma pusty pojazd po dropie na instruktora. Zapis nadal wymaga jawnego potwierdzenia w edytorze.
- Testy E2E miały sprzeczne oczekiwania pola „Pojazd” względem późniejszych asercji odpowiedzi PATCH. Oczekiwania ujednolicono do kontraktu zachowania niezmienionego zasobu: pojazd jest zachowany dla już przypisanej jazdy, ustawiany tylko po dropie na okno pojazdu, a dla jazdy bez pojazdu pozostaje pusty po dropie na instruktora.
- Natywny drag z kolejki: karta jest elementem draggable, ale zawiera zagnieżdżony przycisk edycji. Helper wybiera teraz najpierw fizyczny punkt na własnej powierzchni/borderze draggable, a dopiero w braku takiego hit-targetu nieinteraktywny punkt potomka. Nadal wymaga rzeczywistego uporządkowanego cyklu dragstart → dragenter → dragover → drop → dragend.
- Drag-select: dodano zgodny z natywnym wejściem mouse fallback dla sekwencji mousedown/mouseup, z tym samym anchor, geometrią slotów i walidacją co ścieżka Pointer Events. Jeśli przeglądarka dostarcza oba typy zdarzeń, sekwencja Pointer Events ma pierwszeństwo i anchor jest konsumowany tylko raz. Nie zmieniono długości zakresu, limitów ani asercji.
- Te korekty wymagają pełnego ponownego potwierdzenia w Implementation CI i API Contract Gate na identycznym finalnym SHA. Nie traktować wcześniejszych zielonych bramek z innych SHA jako dowodu.
