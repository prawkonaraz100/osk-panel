# A32 — atomowe zbiorcze kończenie zadań kontaktowych z kolejki CRM

## Luka operacyjna

Kolejka kontaktów prezentuje otwarte zadania z wielu leadów, ale operator musi otwierać każdy lead i kończyć każde zadanie osobno. Przy obsłudze większej liczby wykonanych kontaktów powoduje to powtarzalną nawigację i utrudnia rozliczenie wybranego zestawu zadań. Nie wolno jednak kończyć wszystkich zadań leada automatycznie ani utożsamiać terminu kontaktu z zadaniem.

## Zakres funkcjonalny

- Operator zaznacza od 2 do 20 konkretnych otwartych zadań widocznych na aktualnie załadowanej stronie kolejki kontaktów.
- Zaznaczenie dotyczy identyfikatorów zadań, nigdy samych leadów ani przypomnień daty kontaktu bez task_id.
- Przed zapisem UI pokazuje dokładną liczbę i listę wybranych zadań wraz z nazwą leada, tytułem zadania i terminem w strefie IANA OSK. Operator jawnie potwierdza zakończenie.
- Jedna komenda serwerowa kończy wszystkie wskazane zadania albo żadne. Nie ma częściowych sukcesów ani automatycznego retry.
- Żądanie zawiera wersję każdego zadania i jeden klucz idempotencji. Backend ponownie autoryzuje aktualne członkostwo i permission, blokuje rekordy w stabilnej kolejności, weryfikuje tenant, status open i wersję wszystkich pozycji, a następnie zapisuje status completed, completed_at, wersję, audyt i lifecycle w jednej transakcji.
- Jeżeli choć jedno zadanie jest zamknięte, zmienione, usunięte, nie należy do aktywnej organizacji lub nie jest dostępne w aktualnym zakresie, cała komenda jest odrzucana bez jakichkolwiek zapisów.
- Powtórzenie tego samego klucza idempotencji zwraca pierwotny wynik bez ponownego kończenia zadań.
- Po sukcesie kolejka odświeża się, a selekcja jest czyszczona. Po konflikcie pozostaje bez zmian i operator musi ponownie odczytać kolejkę.

## Autoryzacja i prywatność

- Wymagane są istniejące `sales_lead_tasks.view` i `sales_lead_tasks.manage`; bez nowych uprawnień, ról, grantów i auto-grantów.
- Każde zadanie musi należeć do niearchiwalnego leada w aktywnej organizacji. Identyfikatory z innych tenantów nie mogą ujawniać, czy rekord istnieje.
- Operacja nie zmienia statusu leada, opiekuna, daty follow-up ani innych zadań.
- Każde zadanie otrzymuje osobny niezmienny wpis audytu i lifecycle. Awaria dowolnego zapisu audytu/outbox wycofuje całą transakcję.
- Brak wysyłek i powiadomień zewnętrznych.

## Granice

Bez automatycznego kończenia wszystkich zadań leada, bulk cancel, tworzenia zadań, zmian etapów, nowych tabel/migracji, nowych uprawnień, SMS/e-mail/push, płatności i płatnych dostawców, produkcji/demo, aktywacji funkcji dla OSK oraz zmian PKK/PWPW. CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**.

## Testy akceptacyjne

1. PostgreSQL: dwie wybrane pozycje kończą się atomowo; trzecia pozostaje otwarta; wersje, completed_at, audit, lifecycle i outbox są spójne.
2. PostgreSQL: jedna pozycja z nieaktualną wersją, statusem innym niż open, zamkniętym/archiwizowanym leadem lub obcym tenantem odrzuca całość bez częściowych zapisów.
3. PostgreSQL: awaria audytu/outbox dla drugiej pozycji wycofuje również pierwszą; retry tego samego klucza nie duplikuje efektu.
4. RBAC: brak każdego z wymaganych uprawnień, cofnięcie grantu lub zmiana aktywnego członkostwa oznacza odmowę.
5. Chromium: zaznaczenie konkretnych zadań na stronie kolejki, podgląd dokładnej liczby i potwierdzenie; przypomnienie bez task_id nie może być zaznaczone; zadanie spoza bieżącej strony nie może zostać dodane.
6. Chromium: konflikt wersji po podglądzie blokuje całą operację, nie pokazuje sukcesu i wymaga odświeżenia.
7. API Contract, screen spec i traceability opisują ten sam limit, atomowość, wersjonowanie i uprawnienia. Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.

To rozszerzenie usprawnia ręczne rozliczenie wykonanej pracy. Nie jest automatyzacją kontaktu ani decyzją o wydaniu CRM.
