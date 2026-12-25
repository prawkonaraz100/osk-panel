# 615. Pulpit właściciela — bezpośrednie koszty przypisane do kursów

## Luka operacyjna

Pulpit właściciela pokazuje łączne zarejestrowane wydatki oraz należności, ale nie rozdziela kosztów, które operator jawnie przypisał do konkretnego kursu, od kosztów wspólnych OSK. Istniejący rejestr wydatków przechowuje nullable `organization_expenses.course_enrollment_id`; formularz wydatku umożliwia jawny wybór kursu. To powiązanie jest źródłem przypisania, a nie algorytmiczną alokacją.

## Definicje

- Koszt bezpośrednio przypisany: aktywny wpis `organization_expenses` z niepustym `course_enrollment_id`, należący do tej samej organizacji.
- Koszt wspólny: aktywny wpis bez `course_enrollment_id`; pozostaje osobną pulą i nigdy nie jest dzielony pomiędzy kursy.
- Okres: inclusive OSK-local civil dates, identyczne dla raportu A22.1; filtrowanie według `incurred_on`.
- Kategorie szkolenia: kod z powiązanego aktywnego/nieanulowanego `course_enrollments.driving_category_id`. Brak kategorii lub brak poprawnego powiązania oznacza stan unavailable/integrity error, a nie zgadywanie.
- Kwoty: integer grosze, PLN only. Anulowane wydatki są wykluczone.
- Porównanie: poprzedni, bezpośrednio sąsiadujący okres o tej samej liczbie lokalnych dni. Zmiana kwoty jest pokazywana w groszach; procent tylko przy niezerowej podstawie porównania.

Raport pokazuje agregaty według kategorii szkolenia i kategorii wydatku oraz osobną sumę kosztów wspólnych. Nie zwraca nazwisk, nazw kursów, identyfikatorów kursantów/kursów ani opisów wydatków.

## Autoryzacja

- Nowa domena `owner_cockpit.course_costs.view` jest organization-scoped i default-deny.
- Nie dodawać jej do szablonu właściciela, rejestracji, presetów ról ani automatycznych grantów.
- Dostęp jest sprawdzany na każdym odczycie względem aktywnego członkostwa i organizacji.
- Brak dostępu ukrywa domenę i jej dane; inne domeny pulpitu pozostają niezależne.
- Używać istniejącego endpointu `GET /api/v1/owner-cockpit`, opcjonalnie `domain=course_costs` dla izolowanego ponowienia.

## Zachowanie UI

- Osobna sekcja „Koszty przypisane do kursów”.
- Bieżący i porównawczy okres, suma kosztów bezpośrednich, suma kosztów wspólnych oraz agregaty według kategorii szkolenia/wydatku.
- Widoczny opis: koszty wspólne nie są alokowane; zestawienie nie jest marżą, zyskiem ani sprawozdaniem księgowym.
- Loading, unavailable, empty i retry są niezależne od pozostałych domen.
- Odczyt tylko; nawigacja do istniejącej ewidencji wydatków, bez modyfikacji z pulpitu.

## Granice

Bez alokacji kosztów wspólnych, podziału według minut jazd/przychodów/liczby kursantów, marży, zysku, prognoz, celów, VAT/księgowości, eksportu, nowych tabel/migracji, endpointów, zewnętrznych dostawców, komunikacji lub płatności. Bez zmian PKK/PWPW, A17 lub A21. CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE. Bez produkcji/demo i aktywacji OSK.

## Akceptacja

1. PostgreSQL: agregaty okresów i kategorii, bezpośrednie przypisanie, koszty wspólne bez alokacji, anulowane wydatki, tenant isolation, integralność FK i PLN.
2. Autoryzacja: osobne default-deny, brak auto-grantu przy rejestracji, revocation i membership switch natychmiast ukrywają domenę.
3. Prywatność: odpowiedź nie zawiera student/course IDs, nazwisk, opisów ani identyfikatorów wydatków.
4. Chromium: widoczność po jawnym nadaniu uprawnienia, porównanie okresów, koszty wspólne, pusty okres, unavailable/retry i współistnienie pozostałych sekcji pulpitu.
5. API contract, permission catalogue, owner registration exclusions, screen spec i traceability są spójne.
6. Implementation CI i API Contract Gate muszą mieć SUCCESS na identycznym finalnym SHA przed Ready/merge.
