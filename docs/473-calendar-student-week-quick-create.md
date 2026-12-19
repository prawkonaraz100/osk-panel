# 473. Kalendarz — szybkie dodawanie jazdy z tygodniowego planu kursanta

## Cel biura

Dyspozytor, który przegląda tygodniowy plan konkretnego kursanta, może rozpocząć planowanie jazdy bez powrotu do ogólnego przycisku „Dodaj wydarzenie” i ponownego wyszukiwania kursanta.

## Zachowanie

- Każdy dzień tygodnia wybranego kursanta ma jawny przycisk „Dodaj jazdę”.
- Podpowiedź wyszukuje pierwsze 60-minutowe okno od 08:00 do 19:00, co 30 minut, z wykluczeniem aktywnych zobowiązań tego kursanta (scheduled, planned, booked, booked_unformalized).
- Formularz otwiera się z rodzajem „Jazda”, wybranym kursantem, datą dnia OSK i sugerowaną godziną.
- Jeśli nie ma wolnego okna, przycisk jest nieaktywny i wyjaśnia przyczynę.
- Przy jednym aktywnym kursie formularz zachowuje istniejące automatyczne przypisanie; przy wielu kursach wybór pozostaje jawny.
- Instruktor, pojazd i lokalizacja nadal wymagają wyboru przez biuro. Istniejący serwerowy preflight i transakcyjna walidacja zasobów pozostają jedynym autorytetem; sugestia czasu nie rezerwuje zasobów.

## Granice

Bez nowych endpointów, migracji, uprawnień, grantów ani dostawców. Istniejące karty wydarzeń w planie kursanta pozostają tylko do odczytu. Zapis używa istniejącego `training_sessions.create`, idempotencji, kursu i walidacji zasobów. Bez automatycznego planowania, publikowania terminów ani powiadomień. CRM **NIE WYDAWAĆ**; A21 `BLOCKED_EXTERNAL_EVIDENCE`; A17 pozostaje do niezależnego odbioru operatora.
