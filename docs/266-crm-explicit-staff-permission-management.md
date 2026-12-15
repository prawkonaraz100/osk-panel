# CRM — jawne uprawnienia pracownika

## Zakres

Rozszerza istniejący panel „Pracownicy → Konto i uprawnienia” o indywidualne decyzje uprawnień Sales CRM. Administrator OSK posiadający już `staff.permissions.manage` może jawnie nadać lub odebrać istniejące uprawnienia leadów i zadań konkretnemu kontu pracownika.

## Dostępne decyzje

- `sales_leads.view`, `sales_leads.create`, `sales_leads.edit`
- `sales_leads.assign`, `sales_leads.transition`, `sales_leads.convert`, `sales_leads.archive`
- `sales_leads.privacy.manage`, `sales_leads.consent.manage`
- `sales_lead_tasks.view`, `sales_lead_tasks.manage`

Każde uprawnienie pozostaje osobnym checkboxem. Brak zaznaczenia oznacza odmowę. Samo prawo odczytu leadów nie nadaje prawa tworzenia, edycji, konwersji, archiwizacji ani obsługi zadań.

## Granice

- Bez nowych uprawnień, ról, szablonów, migracji i endpointów.
- Bez automatycznego grantowania; domyślne decyzje i istniejące konta pozostają bez zmian.
- Bez zmiany przełącznika aktywacji CRM dla OSK. Ten pakiet nie aktywuje CRM żadnej szkole.
- Backend egzekwuje `staff.permissions.manage`, tenant scope, członkostwo i `MembershipGovernance`. Aktywny właściciel może jawnie delegować istniejące uprawnienie z katalogu w jego zarejestrowanym zakresie (także grupę opcjonalną wyłączoną z rejestracji, np. CRM); nie jest to grant automatyczny ani samodzielne podniesienie uprawnień. Nie-właściciele pozostają ograniczeni własnym zakresem delegowania. Zapis zachowuje audyt i wersjonowanie.
- Brak komunikacji zewnętrznej, dostawców, kosztów, wdrożeń, demo i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A02 nie jest zamknięte operacyjnie. Pierwsze dopuszczenie właściciela, niezależna próba operatora i pełny odbiór A02 nadal wymagają osobnego dowodu.

## Test akceptacyjny

Chromium na syntetycznej OSK potwierdza, że nowe uprawnienia są początkowo niezaznaczone, właściciel jawnie nadaje tylko `sales_leads.view`, pracownik może odczytać listę, ale bez `sales_leads.create` otrzymuje 403. Właściciel jawnie odbiera odczyt, pracownik loguje się ponownie i ponownie otrzymuje 403. Istniejące testy PostgreSQL sprawdzają tenant scope, audyt i default-deny oraz potwierdzają, że właściciel może delegować opcjonalny grant CRM bez posiadania go samemu, podczas gdy nie-właściciel nie może przekroczyć własnego zakresu.
