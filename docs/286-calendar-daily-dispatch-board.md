# 286. Kalendarz — dyspozytornia dnia dla instruktorów i pojazdów

## Problem operacyjny

Biuro planuje tę samą jazdę z perspektywy instruktora i pojazdu. Osobne tygodniowe widoki wymagają przełączania ekranów, aby sprawdzić, czy jazda ma komplet zasobów. Brak przypisania instruktora lub pojazdu łatwo przeoczyć w codziennej pracy.

## Zachowanie

- Nowy widok „Dyspozytornia dnia” prezentuje wszystkie jazdy wybranego dnia w dwóch zsynchronizowanych grupach: instruktorzy oraz pojazdy.
- Podsumowanie wskazuje liczbę jazd, w pełni przydzielone jazdy oraz braki instruktora i pojazdu.
- Osobna sekcja „Wymaga przydziału” pokazuje każdą jazdę bez instruktora lub pojazdu i udostępnia istniejące szczegóły oraz edycję/przydział.
- Ta sama jazda pojawia się w odpowiednich obu zasobowych listach; jazda bez pojazdu nie jest sztucznie przypisywana do żadnego pojazdu.
- Widok respektuje istniejące filtry daty, statusu, rodzaju wydarzenia, instruktora, pojazdu, lokalizacji i wyszukiwania. Nawigacja dnia pozostaje wspólna z kalendarzem.
- Widok jest responsywny: dwie grupy na szerokim ekranie, jedna pod drugą na telefonie.

## Granice bezpieczeństwa

- Wyłącznie projekcja istniejących, tenant-scoped wydarzeń kalendarza; bez nowych endpointów, uprawnień, grantów ani persystencji.
- Otwieranie szczegółów i edycja używają istniejących komponentów i autoryzacji treningu.
- Brak automatycznego przydzielania, zapisu, powiadomień i integracji zewnętrznych.
- Bez SMS/e-mail/push, płatności, płatnych dostawców, produkcji/demo, automatycznego włączania CRM/OSK i zmian PKK/PWPW.
- CRM pozostaje NIE WYDAWAĆ; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Testy akceptacyjne

- Chromium tworzy jazdę kompletnie przypisaną oraz jazdę bez pojazdu, sprawdza liczniki, sekcję braków, poprawne odzwierciedlenie w obu grupach zasobów i otwieranie szczegółów.
- Dotychczasowe widoki miesiąca, tygodnia, instruktorów, pojazdów, kursanta i nieprzydzielonych jazd pozostają bez zmian.
- Pełne Implementation CI oraz API Contract Gate muszą być zielone na identycznym finalnym SHA przed merge.

## A40 — semantyka czytników ekranu

Dyspozytornia dnia udostępnia podsumowanie jako nazwane podsumowanie grupowe z uprzejmym ogłaszaniem zmian liczników. Każdy pas instruktora i pojazdu jest osobną grupą nazwaną pełną tożsamością zasobu oraz liczbą jazd. Przycisk otwierający jazdę otrzymuje pełną nazwę zawierającą typ, nazwę, datę i czas OSK, status oraz dostępny kontekst zasobów. Braki przydziału są tekstowe i nie zależą wyłącznie od koloru.

Chromium sprawdza role i nazwy grup zasobów, nazwę dostępnościową wydarzenia oraz semantykę live region podsumowania. Przeciąganie pozostaje opcjonalne; jawny przycisk edycji/przydziału pozostaje ścieżką klawiaturową. Zmiana jest wyłącznie prezentacyjna i nie zmienia projekcji, autoryzacji, API, claims ani zapisów.

CRM pozostaje **NIE WYDAWAĆ**; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE. Nie dodano integracji, powiadomień, płatności ani wdrożeń.

## Zbiorcze zakończenie jazd z dyspozytorni

Biuro może wybrać od 2 do 20 zaplanowanych jazd praktycznych z wybranego dnia. Dla każdej pozycji trzeba jawnie wskazać „Obecny” albo „Nieobecny”; wybór nie jest domyślny. Przed zapisem operator widzi podsumowanie i wykonuje drugie, osobne potwierdzenie.

Serwer sprawdza tenant, uprawnienie do każdej jazdy, typ praktyczny, status zaplanowany i wersję każdej pozycji. W jednej transakcji zapisuje potwierdzenie obecności, kończy jazdy, nalicza formalne minuty wyłącznie dla obecnych kursantów, zapisuje audyt i zwalnia zajęte zasoby. Błąd lub nieaktualna wersja dowolnej pozycji wycofuje całą grupę. Idempotency-Key chroni przed powieleniem skutków po ponowieniu żądania.

Zaznaczenie jest lokalne dla bieżącego dnia i czyści się po zmianie daty lub udanym zapisie. Nie zmieniono istniejących zasad indywidualnego potwierdzania obecności ani zakończenia sesji. CRM pozostaje **NIE WYDAWAĆ**, A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE; brak produkcji/demo, automatycznej aktywacji OSK, integracji SMS/e-mail/push, płatności i płatnych dostawców.
