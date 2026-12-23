# A29 — prywatne segmenty CRM i bezpieczne operacje zbiorcze

## Zakres

A29 dodaje prywatne segmenty leadów CRM, niezmienne migawki wybranej grupy oraz kontrolowane operacje zbiorcze. Segment należy do aktywnego członkostwa OSK. Widoczność, zarządzanie i wykonywanie operacji w cudzych segmentach wymagają oddzielnych, jawnych uprawnień w tej samej organizacji.

Nie zmienia się stan aktywacji CRM. Każda szkoła nadal wymaga dotychczasowego, jawnego przełącznika sales_crm; nowe uprawnienia są domyślnie odmówione i nie są automatycznie nadawane przez role ani seeder.

## Segmenty

- Segment dynamiczny przechowuje nazwę i ścisłą listę kryteriów obsługiwanych przez backend: wyszukiwanie osoby, status, źródło, przypisany członek, zaległy follow-up, daty utworzenia, kategoria i preferowany kanał kontaktu.
- Kryteria są ponownie obliczane po stronie serwera na danych bieżącej organizacji. Nieznane pola i arbitralne wyrażenia są odrzucane.
- Migawka zawiera niezmienną listę maksymalnie 50 identyfikatorów leadów oraz ich wersji. Jest tworzona w jednej transakcji po ponownej weryfikacji dynamicznego segmentu i zablokowaniu źródła oraz leadów.
- Migawka nie przywraca dostępu do leadów zarchiwizowanych lub zanonimizowanych; takie pozycje są nieaktywne dla operacji.
- Zmiana nazwy używa ETag/If-Match. Archiwizacja dotyczy wyłącznie segmentu, nigdy leadów.

## Operacje zbiorcze

Dozwolone akcje:
1. przypisanie właściciela;
2. utworzenie zadania follow-up;
3. dodanie tagu;
4. usunięcie przypisania tagu (miękkie, audytowane);
5. dopisanie notatki;
6. przejście do dozwolonego etapu lejka.

**Nie ma bulk delete ani bulk send.** Nie ma wysyłki SMS, e-mail, push, integracji z dostawcami ani płatnych usług.

Każda paczka ma limit 50 leadów i wymaga:
1. jawnego wyboru rekordów;
2. podglądu dokładnej listy i kwalifikowalności;
3. potwierdzenia dokładnej liczby rekordów;
4. krótkotrwałego, szyfrowanego tokenu powiązanego z organizacją, aktorem, segmentem i jego wersją, kluczem idempotencji, akcją, payloadem oraz wersjami leadów;
5. ponownej autoryzacji i sprawdzenia członkostwa/wersji wszystkich rekordów przy zapisie;
6. jednej transakcji obejmującej wszystkie komendy domenowe, audyt per lead i niezmienny raport paczki.

Jeśli choć jeden rekord jest nieaktualny lub niekwalifikowalny, cała paczka jest odrzucana bez zapisów. Powtórzenie tego samego klucza idempotencji zwraca pierwotny raport, nie wykonuje akcji ponownie.

## Uprawnienia i izolacja

- sales_segments.view i sales_segments.manage — własne segmenty.
- sales_segments.view_all i sales_segments.manage_all — jawny dostęp organizacyjny.
- sales_segment_actions.execute — operacje na własnych segmentach.
- sales_segment_actions.execute_all — operacje na cudzych segmentach, przy jednoczesnym wymaganiu widoczności organizacyjnej.
- Każda akcja dodatkowo wymaga istniejącego uprawnienia domenowego (np. sales_leads.assign, sales_lead_tasks.manage, sales_lead_tags.manage, crm_notes.manage lub sales_leads.transition).
- Brak uprawnienia, zakresu albo aktywnego członkostwa oznacza odmowę. Tenant predicate jest niezależny od RBAC.

## Dane i migracje

Nowe tabele są dostarczane przez kontrolowany Stage-5 plan sales-crm-segments-v1-2026-12-23 z fazami preflight, expand i validate. Migracje nie są odkrywane przez domyślne migrate; nie mają automatycznego destrukcyjnego down. Migawki, raporty paczek i audytowe historie tagów są append-only.

## Dowody i ograniczenia wydania

- Kontrakt API: specs/api/paths/sales-crm-segments.yaml.
- Model danych: specs/database/sales-crm-segments.yml.
- Uprawnienia: specs/security/permissions.yml.
- Testy runtime: tests/Feature/SalesCrmSegmentsApiTest.php.
- Nie wdrażać na produkcję ani demo w ramach A29.
- Nie włączać funkcji automatycznie dla żadnej szkoły.
- CRM pozostaje NIE WYDAWAĆ. A17 pozostaje OPEN, A21 BLOCKED_EXTERNAL_EVIDENCE.
