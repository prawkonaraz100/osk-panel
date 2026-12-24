# 606. Waitlista — granice autoryzacji legal hold

## Luka

Endpointy nakładania i zdejmowania legal hold wymagały jednocześnie uprawnień `calendar.manage.organization` oraz `students.view`, a serwis wiązał wpis z organizacją aktora. Brakowało jednak bezpośredniego testu regresyjnego, który sprawdzałby osobno oba wymagane uprawnienia dla obu operacji oraz próbę przekroczenia granicy organizacji na poziomie serwisu.

## Zmiana

- Test tworzy wpis waitlisty w organizacji A, następnie niezależnie odbiera aktorowi `calendar.manage.organization` i `students.view`.
- Dla braku każdego z uprawnień osobno zarówno POST, jak i DELETE legal hold muszą zwrócić 403.
- Test przywraca grant po każdej próbie, aby sprawdzenia były niezależne.
- Bezpośrednie wywołanie serwisu z membership i organization z organizacji B dla wpisu organizacji A musi zakończyć się odmową.
- Test potwierdza, że po wszystkich odmowach wpis zachowuje notatkę, legal hold pozostaje wyłączony i nie powstaje żadne zdarzenie hold.

## Granice

Bez zmian endpointów, schematu, migracji, uprawnień, grantów produkcyjnych, retencji, harmonogramu ani zachowania UI. Nie uruchamiamy executora retencji. CRM pozostaje NIE WYDAWAĆ; A17 OPEN; A21 BLOCKED_EXTERNAL_EVIDENCE. Brak SMS/e-mail/push, płatności, płatnych dostawców, produkcji i demo.

## Test akceptacyjny

`CalendarInternalWaitlistTest::test_waitlist_legal_hold_requires_both_scoped_grants_and_cannot_cross_tenant` sprawdza brak każdego z dwóch wymaganych grantów dla POST/DELETE oraz odmowę między organizacjami, a także brak mutacji danych i audytu po odmowie.
