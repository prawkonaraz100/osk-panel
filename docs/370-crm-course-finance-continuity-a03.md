# A03 — ciągłość kursant → wiele kursów → finanse i szkolenie

**Status: IMPLEMENTACJA W PR #370 · CRM NIE WYDAWAĆ**

## Cel

Potwierdzić, że konwersja jednego leada tworzy jednego kursanta, a dalsza praca biura może przypisać tej osobie wiele niezależnych kursów i kategorii. Należności, wpłaty, godziny szkolenia i dokumenty muszą pozostać przypisane do właściwego `course_enrollment_id`, a nie tylko do wspólnego `student_id`.

## Zakres odbioru

- Ten sam kursant ma dwa aktywne kursy: B i C, z jawnym przypisaniem instruktora.
- Każda należność wskazuje dokładny kurs; częściowa wpłata do B nie zmienia salda C.
- Suma sald osoby jest zgodna z osobnymi saldami kursów.
- Panel teorii wymaga jawnego wyboru kursu, gdy kursant ma więcej niż jeden aktywny zapis; sesja trafia wyłącznie do wskazanego enrollmentu.
- Formularz kalendarza dla formalnej jazdy pobiera aktywne kursy kursanta, automatycznie wybiera kurs wyłącznie przy jednym kandydacie, a przy wielu wymaga jawnego wskazania course_enrollment_id; brak aktywnego kursu blokuje zapis.
- Generator propozycji grafiku również wymaga jawnego wyboru aktywnego kursu przy wielu zapisach tej samej osoby.
- Zakończone zajęcia teorii i praktyki zasilają wyłącznie ledger wskazanego kursu.
- Karta szkolenia jest generowana dla wskazanego kursu; drugi kurs nie dziedziczy jego godzin ani dokumentów.
- Lista kursów udostępnia jawne `completed_at` i `interrupted_at`, aby kalendarz i generator grafiku mogły odfiltrować kursy nieaktywne bez zgadywania po dacie.
- Wszystkie operacje korzystają z istniejących endpointów, uprawnień, audytu i idempotencji. Bez nowych tabel, automatycznego tworzenia kursu, płatności online ani integracji zewnętrznych.

## Dowód

Chromium E2E w `tests/Browser/specs/sales-crm.spec.js` rozszerza rzeczywistą ścieżkę operatora: lead → konwersja → profil → kurs B i kurs C → należności → częściowa wpłata → obecność i zakończenie sesji dla B → ręczne utworzenie jazdy z jawnie wybranym kursem B → karta szkolenia PDF dla B. Test ponownie odczytuje oba kursy, oba salda i oba ledgery po odświeżeniu.

## Granice

Ten pakiet nie zamyka jeszcze pełnego A20: nie deklaruje ukończenia kursu przy niepełnych wymaganiach, nie zastępuje niezależnego odbioru egzaminów T/P, dokumentów R1/R2 ani prób operatora. CRM pozostaje NIE WYDAWAĆ; brak wdrożeń, demo, aktywacji OSK, wiadomości i dostawców płatności.
