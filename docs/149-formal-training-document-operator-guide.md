# Instrukcja operatora — dokumentacja szkolenia

Status: `TRAINING-DOC-OPS-001`

## Cel i zakres

Instrukcja opisuje obsługę dokumentów formalnych kursu w profilu kursanta. Dostępne dokumenty to:

- **Karta przebiegu szkolenia** (`training_record_card`) — podsumowanie wymagań oraz zarejestrowanych godzin teorii i praktyki.
- **Dziennik zajęć teoretycznych** (`theory_delivery_journal`) — zapis pozycji teorii wynikających z kanonicznej ewidencji.

Dokumenty są przypisane do konkretnego kursu, a nie wyłącznie do osoby. Jeżeli kursant ma kilka kursów, przed rozpoczęciem pracy wybierz właściwy kurs.

## Uprawnienia i bezpieczeństwo

Panel korzysta z uprawnień nadawanych przez system:

- `formal_documents.view` — podgląd, lista i historia,
- `formal_documents.approve` — zatwierdzenie i wystawienie rewizji,
- `formal_documents.download` — pobieranie PDF,
- `formal_documents.deliver` — rejestrowanie wydania/udostępnienia.

Brak uprawnienia oznacza odmowę operacji. Serwer ponownie sprawdza uprawnienia, przypisanie kursanta i tenant przy każdym poleceniu. Widoczność przycisku w przeglądarce nie zastępuje autoryzacji serwerowej.

## Wystawienie dokumentu

1. Otwórz **Kursanci → Profil kursanta**.
2. W sekcji dokumentacji wybierz konkretny kurs.
3. Otwórz podgląd żądanego typu dokumentu.
4. Sprawdź tryb dokumentu, sumy godzin, wymagania, numer rewizji oraz status aktualności.
5. Jeżeli podgląd jest prawidłowy, użyj zatwierdzenia wystawienia.
6. System zapisuje niezmienną rewizję PDF i zdarzenia `generated` oraz `approved`.

Zatwierdzenie jest związane z dokładną wersją kursu, rewizją wymagań, skrótem dowodów i wersją szablonu zwróconymi przez serwer. Jeśli dane zmienią się pomiędzy podglądem a zatwierdzeniem, operacja zostanie odrzucona. Odśwież wtedy podgląd i sprawdź nowe wartości.

Ponowienie tego samego polecenia z tym samym kluczem idempotencji nie tworzy drugiego dokumentu. Także zatwierdzenie identycznego zestawu dowodów i szablonu z nowym kluczem zwraca istniejącą rewizję, zamiast tworzyć pozorną kopię.

## Rewizje i korekty

Wystawiona rewizja jest niezmienna. Nie edytuj PDF ani poprzedniego wpisu dokumentu.

Jeżeli wykryjesz błąd:

1. popraw dane w ich właściwym module źródłowym, używając dostępnej operacji z audytem;
2. wróć do dokumentacji kursu i odśwież podgląd;
3. sprawdź, czy status wskazuje potrzebę regeneracji;
4. zatwierdź nową rewizję.

Poprzednia rewizja pozostaje w historii i nadal można ją pobrać. Nowa rewizja nie zastępuje ani nie usuwa starej. Nie zmieniaj bezpośrednio danych dokumentu w bazie.

## Historia dokumentów

Lista dokumentów pokazuje rewizje danego typu. Otwórz historię konkretnej rewizji, aby sprawdzić zdarzenia, między innymi:

- `generated` — PDF został wygenerowany,
- `approved` — dokument został zatwierdzony,
- `printed` — wydruk papierowy został odnotowany,
- `signed_scan_attached` — do tej rewizji dołączono skan podpisanego dokumentu,
- `electronic_presented` — odnotowano przedstawienie dokumentu elektronicznego,
- `downloaded` — odnotowano pobranie PDF.

Historia jest dopisywana; nie poprawiaj jej przez nadpisywanie wcześniejszych zdarzeń.

## Pobieranie i kontrola PDF

Pobierz PDF z poziomu konkretnej rewizji. Każdy historyczny PDF należy do własnej rewizji. Serwer weryfikuje tenant, uprawnienie, gotowość pliku, rozmiar i SHA-256 przed zwróceniem zawartości.

Jeśli pobranie zostanie odrzucone z powodu braku lub niezgodności pliku, nie twórz ręcznie pliku zastępczego i nie podmieniaj go. Zgłoś problem administratorowi z identyfikatorem kursu, dokumentu i rewizji.

## Potwierdzenie wydania — papier i elektronika

Dla dokumentu w trybie papierowym można odnotować wydruk. Skan podpisanego dokumentu jest osobnym załącznikiem do konkretnej niezmiennej rewizji; nie zastępuje kanonicznego PDF. Jeśli przesłanie skanu zakończyło się powodzeniem, ale zapis zdarzenia nie, użyj ponowienia podpięcia dostępnego w panelu. Nie przesyłaj pliku ponownie.

Dla trybu elektronicznego można odnotować przedstawienie dokumentu. Zdarzenie potwierdza wyłącznie przedstawienie konkretnej rewizji. Nie oznacza podpisu kwalifikowanego ani nie deklaruje zgodności z XAdES.

## Dołączanie podpisanego skanu i odzyskiwanie po błędzie

Skan podpisanego dokumentu jest osobnym, prywatnym załącznikiem do jednej konkretnej rewizji karty szkolenia lub innego obsługiwanego dokumentu. Nie zastępuje wygenerowanego PDF, nie zmienia jego treści i nie przenosi się automatycznie na kolejną rewizję.

### Przed przesłaniem

1. Otwórz dokumentację właściwego kursu i sprawdź, czy wybrana rewizja jest aktualna (**Wydruk / dodanie skanu** jest dostępne tylko dla aktualnej rewizji).
2. Upewnij się, że skan zawiera wszystkie strony podpisanego dokumentu, jest czytelny i zapisany jako PDF.
3. Plik musi być niepusty i mieć maksymalnie **25 MB**. Panel odrzuci plik o innym typie MIME niż `application/pdf`.
4. Przy właściwej rewizji wybierz **Dodaj podpisany skan** i wskaż plik. Nie wybieraj dokumentu z innego kursu ani innej rewizji.

Panel oblicza SHA-256 pliku, przesyła go do prywatnego magazynu i dopiero potem zleca zapis zdarzenia `signed_scan_attached` dla identyfikatora tej rewizji. Po powodzeniu otwórz historię rewizji i sprawdź zdarzenie **Dołączono podpisany skan**.

### Gdy przesłanie lub podpięcie się nie powiedzie

Rozróżnij dwa przypadki widoczne w panelu:

- **Błąd przesłania do magazynu** — panel nie potwierdził zakończenia uploadu. Sprawdź plik i po usunięciu przyczyny ponów przesłanie. Nie zakładaj, że skan został dołączony; potwierdzeniem jest dopiero zdarzenie w historii.
- **Skan jest już zweryfikowany, ale nie został jeszcze podpięty** — upload zakończył się, plik ma status gotowy, lecz zapis zdarzenia do historii nie powiódł się. Użyj przycisku **Ponów podpięcie**. Ta operacja ponawia wyłącznie zapis zdarzenia dla tego samego gotowego pliku i tej samej rewizji; nie wybieraj pliku ponownie i nie wykonuj ponownego uploadu.

Jeżeli ponowienie nadal się nie powiedzie, pozostaw komunikat w panelu, zanotuj identyfikator kursu i rewizji oraz zgłoś problem administratorowi. Nie próbuj obchodzić błędu przez ręczne dodawanie zdarzeń ani przesyłanie kopii pliku.

### Kontrola po operacji

1. Otwórz historię dokładnie tej rewizji.
2. Potwierdź obecność zdarzenia `signed_scan_attached`. Brak zdarzenia oznacza, że nie należy traktować skanu jako dołączonego.
3. Pobierz kanoniczny PDF tej rewizji, jeśli potrzebujesz potwierdzić dokument źródłowy. Skan jest załącznikiem historycznym, a nie zamiennikiem PDF.
4. Po wystawieniu kolejnej rewizji wróć do historii poprzedniej i nowej rewizji osobno. Załącznik pozostaje związany z rewizją, do której został pierwotnie podpięty.

## Nieaktualny dokument

Status **Wymaga regeneracji** oznacza, że aktualne dane kursu różnią się od danych użytych przy wystawieniu ostatniej rewizji. Nie oznacza to, że historyczny PDF jest uszkodzony. Zachowaj go w historii, popraw źródłowe dane, wystaw kolejną rewizję i dopiero ją wydaj.

Nie wykonuj zdarzeń wydania dla nieaktualnej rewizji — panel blokuje takie działania, a serwer pozostaje rozstrzygającym autorytetem.

## Kurs archiwalny lub anulowany

Historia i istniejące pliki pozostają dostępne zgodnie z uprawnieniami. Nowe wystawianie i zdarzenia wydania są blokowane dla kursu archiwalnego lub anulowanego.

## Granice funkcji

- Dokumenty nie są edytorem PDF.
- Tryb papier/elektroniczny jest prezentowany z zatwierdzonego źródła; ta instrukcja nie ustanawia operacji zmiany trybu.
- Rejestracja przedstawienia elektronicznego nie jest podpisem elektronicznym.
- Moduł nie wywołuje PKK/PWPW.
- Nie wpisuj ręcznie danych dowodowych do dokumentu; dokument jest budowany po stronie serwera z zatwierdzonych źródeł.

## Powiązane operacje API

Interfejs korzysta z istniejących operacji:

- `GET /api/v1/course-enrollments/{courseId}/formal-documents/preview?document_type=...`
- `GET /api/v1/course-enrollments/{courseId}/formal-documents`
- `GET /api/v1/course-enrollments/{courseId}/formal-documents/freshness`
- `POST /api/v1/course-enrollments/{courseId}/formal-documents`
- `GET /api/v1/formal-training-documents/{documentId}/file`
- `GET /api/v1/formal-training-documents/{documentId}/events`
- `POST /api/v1/formal-training-documents/{documentId}/delivery-events`

Operatorzy powinni korzystać z panelu. Powyższa lista jest materiałem diagnostycznym, nie instrukcją ręcznego wywoływania API.
