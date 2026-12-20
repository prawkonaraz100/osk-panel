# Operacyjna ewidencja czasu pracy personelu

## Zakres

Moduł służy biuru OSK do ewidencjonowania zakończonych przedziałów pracy personelu. Pracownik lub uprawnione biuro ręcznie zapisuje przedział po jego zakończeniu. Moduł nie jest zegarem czasu rzeczywistego.

- Przedział zawiera początek, koniec i łączny czas przerw.
- System wylicza czas netto oraz podsumowania tygodniowe.
- Korekta wymaga uprawnienia zarządzania, aktualnej wersji (If-Match) i kodu przyczyny.
- Unieważnienie jest terminalne; wpis nie jest fizycznie usuwany.
- Historia zmian jest append-only i zapisywana przez istniejący AtomicAuditOutbox.

## Dostęp i bezpieczeństwo

- Globalny przełącznik `CALENDAR_WORKTIME_ENABLED` i przełącznik per-OSK są domyślnie wyłączone.
- Nie przyznaje się automatycznie żadnych uprawnień. Dostęp jest default-deny.
- `worktime.view.own` ogranicza widok do własnego profilu personelu powiązanego z aktywnym członkostwem.
- `worktime.view.organization` udostępnia widok organizacji; `worktime.manage` pozwala tworzyć, korygować i unieważniać wpisy.
- Każde zapytanie jest ograniczone do tenant/organizacji. Nakładające się aktywne przedziały tego samego pracownika są blokowane przez bazę danych.
- Daty i godziny listy, historii oraz formularzy są prezentowane i wprowadzane w IANA timezone organizacji, niezależnie od strefy urządzenia. Access projection zwraca tę strefę.
- Nieistniejące i powtórzone lokalne minuty podczas zmiany DST są odrzucane przed wysłaniem zapisu; operator musi wybrać jednoznaczną godzinę.
- Korekty są optymistycznie blokowane wersją rekordu; nieaktualna wersja jest odrzucana.

## Jawnie poza zakresem

Brak clock-in/out, startu i zatrzymania pracy na żywo, automatycznego śledzenia, GPS, płac, nadgodzin i rozliczeń ustawowych, eksportów payroll, powiadomień SMS/e-mail/push, płatnych dostawców oraz automatycznego włączania funkcji dla OSK. Dokumentacja nie stanowi deklaracji zgodności z przepisami prawa pracy.
