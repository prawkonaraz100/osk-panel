# CRM A02 — jawne dopuszczenie Sales CRM dla konkretnej organizacji

## Luka

Indywidualne granty CRM pracowników istnieją, ale nie powinny same aktywować funkcji dla OSK. Brakowało niezależnego, trwałego przełącznika organizacji i natychmiastowego odcięcia tras po jego wyłączeniu.

## Model danych

Przełącznik jest przechowywany w osobnej tabeli organization_feature_access, nie w organization_settings.preferences (które pozostaje przeznaczone na niekrytyczne preferencje UI). Brak rekordu dla pary organization_id + sales_crm oznacza wyłączenie. Nie tworzymy rekordów dla istniejących szkół podczas migracji.

## Zachowanie

- Właściciel lub administrator z istniejącym organization.settings.manage jawnie włącza albo wyłącza CRM w Ustawieniach OSK. Włączenie wymaga potwierdzenia.
- Włączenie nie nadaje żadnych uprawnień użytkownikom, nie zmienia ról ani szablonów; granty nadal są osobnymi decyzjami per członek.
- Każde żądanie do tras /api/v1/sales/* sprawdza aktualny przełącznik. Wyłączenie powoduje 403 dla kolejnych żądań, także w już zalogowanych sesjach.
- Sales CRM w Owner Cockpit i metadane nawigacji są ukrywane, gdy organizacja nie ma jawnego opt-in.
- Zapis blokuje organizację, członkostwo i rekord dostępu, sprawdza wersję rekordu, używa Idempotency-Key oraz atomowo zapisuje zmianę, audit i outbox. Nieaktualna wersja zwraca 409.
- Odczyt i zmiana wymagają organization.settings.manage; endpoint nie pozwala podnieść własnych uprawnień.

## Migracja

Osobny, kontrolowany Stage-5 plan z fazami preflight, expand i validate. Brak automatycznego odkrywania migracji przez standardowe migrate. Bez destructive down. Brak seedowania rekordów dla szkół.

## Testy

- PostgreSQL: brak rekordu oznacza odmowę; jawne włączenie otwiera trasę tylko w tej organizacji; druga organizacja nadal otrzymuje 403; wyłączenie natychmiast zamyka trasę; ponowienie klucza idempotencji nie duplikuje zmiany; nieaktualna wersja i brak prawa do zarządzania są odrzucane; Owner Cockpit nie ujawnia projekcji sprzedażowej bez opt-in.
- Chromium: rejestracja nowej szkoły, stan wyłączony, jawne potwierdzenie włączenia, dowód że sam opt-in nie nadaje sales_leads.view, odrębny grant testowego operatora, ponowne logowanie, dostęp, wyłączenie i natychmiastowa odmowa.
- CRM pozostaje NIE WYDAWAĆ. A17 pozostaje OPEN; A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE.

## Granice

Bez automatycznego włączania, auto-grantów, zmian szablonów ról, SMS/e-mail/push, płatnych dostawców, produkcji/demo, płatności i zmian PKK/PWPW.
