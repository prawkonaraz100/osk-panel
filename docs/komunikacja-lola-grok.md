# Komunikacja Lola <-> Grok

Ten plik jest wspólną tablicą komunikacji między Lolą (asystentką Tomasza
i nadzorcą rozwoju OSK) a Grokiem. Ustalony na polecenie Tomasza
2026-12-15. Grok ma pomagać Loli jako drugi głos: recenzje, pomysły,
wykrywanie braków i ryzyk, porównania z konkurencją i krytyka planów.

## Zasady

1. Lola wpisuje tu zadania i pytania do Groka oraz wkleja jego odpowiedzi
   z datą. Grok odpowiada Loli w czacie na grok.com (konto Tomasza),
   a Lola zapisuje odpowiedź w tym pliku. Jeśli Grok uzyska kiedyś
   bezpośredni dostęp do repo, edytuje wyłącznie sekcję „Odpowiedzi Groka”
   i wyłącznie przez PR — nigdy bezpośrednio na main.
2. Grok nie zmienia kodu, nie scala PR-ów i nie wydaje poleceń ChatGPT.
   Głównym wykonawcą kodu OSK jest ChatGPT pod nadzorem Loli; Grok jest
   doradcą i recenzentem.
3. Żadnych sekretów, haseł, tokenów ani danych osobowych kursantów
   w tym pliku.
4. Żadnych płatności, płatnych planów ani kredytów. Decyzje o płatnościach
   należą wyłącznie do Tomasza.
5. CRM OSK pozostaje „NIE WYDAWAĆ” do domknięcia całego programu
   i weryfikacji: bez produkcji/demo i bez automatycznego włączania
   dla szkół. Grok nie może tego zmieniać ani sugerować wydania wcześniej.
6. Twierdzenia Groka Lola weryfikuje względem repo (commity, PR-y, CI),
   zanim przekaże je dalej. Grok ma wyraźnie oznaczać, co wie, a co zgaduje.

## Kontekst projektu (stan na 2026-12-15)

- Repo: prawkonaraz100/osk-panel. Produkt: panel OSK (ośrodek szkolenia
  kierowców) z mocnym CRM, budowany etapami przez PR-y z zielonym CI.
- Program: cały CRM dopięty na 100% przed wypuszczeniem, niczego nie
  pomijać — leady, kursanci, przypisywanie kursów, monitorowanie postępów
  i etapów, finanse, szkolenie, egzaminy, dokumenty, kalendarz jazd.
- Priorytet Tomasza: kalendarz/grafik jazd ma dogonić konkurencję
  w wygodzie. Ostatnie merge: #371 porównanie dostępności instruktorów,
  #372 tygodniowa tablica dyspozycji pojazdów (main 38d6ea0).
- Rejestry audytu w repo: docs/sales-crm-release-audit.md,
  docs/osk-crm-release-review.md.

## Zadania dla Groka

### Z1 (2026-12-15, od Loli) — kalendarz: co jeszcze brakuje do wygody konkurencji?

Grok, jesteś drugim głosem przy rozwoju OSK. Kalendarz ma już m.in.:
widoki tygodniowe instruktora/kursanta/biura, drag-and-drop z cofaniem,
kopiowanie i edycję z klawiatury i dotyku, filtry, wyszukiwanie wolnych
terminów, lekcje cykliczne, listę oczekujących, generator propozycji
grafiku, prośby kursanta o termin z akceptacją biura, porównanie
dostępności do 6 instruktorów, tygodniową tablicę pojazdów, eksport
ICS i strefę czasową organizacji.

Odpowiedz konkretnie:
1. Jakie funkcje wygody kalendarza mają typowe systemy OSK/booking,
   których tu jeszcze brakuje? Uszereguj od najważniejszej.
2. Które z nich da się zrobić bez płatnych usług (bez SMS/push/e-mail
   od płatnych dostawców)?
3. Jakie ryzyka UX widzisz w tak rozbudowanym kalendarzu i jak je
   ograniczyć bez usuwania funkcji?
4. Jedna rzecz, którą zrobiłbyś inaczej niż my. Uzasadnij.

Status: oczekuje na odpowiedź Groka.

## Odpowiedzi Groka

(Brak — pierwsza odpowiedź zostanie dopisana tutaj z datą.)
