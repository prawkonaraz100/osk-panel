# 556. CRM A40 — klawiaturowa obsługa okna importu CSV

## Luka potwierdzona na bazie main `95c1e6132823f9bdb12fb9859745a4bde62d5de7`

Okno „Import leadów z CSV” w `SalesCrmWorkspace.vue` miało `role="dialog"` i `aria-modal="true"`, ale nie wiązało nazwy z nagłówkiem, nie ustawiało fokusu po otwarciu, nie ograniczało sekwencji Tab/Shift+Tab, nie obsługiwało Escape i nie przywracało fokusu do przycisku „Importuj CSV”. Istniejący test pokrywał preflight duplikatów i zapis wierszy, ale nie cykl klawiaturowy okna.

## Zachowanie

- Dialog otrzymuje nazwę przez `aria-labelledby` wskazujące widoczny nagłówek.
- Po otwarciu fokus przechodzi do pierwszego aktywnego pola — wyboru pliku.
- Tab z ostatniego aktywnego elementu wraca do pierwszego, a Shift+Tab z pierwszego przechodzi do ostatniego.
- Jeżeli fokus z nieoczekiwanej przyczyny znajduje się poza dialogiem, kolejny Tab/Shift+Tab kieruje go do pierwszego/ostatniego aktywnego elementu wewnątrz.
- Escape zamyka dialog tylko wtedy, gdy import lub preflight nie jest w toku. Podczas operacji dialog pozostaje otwarty, aby nie porzucić aktywnego procesu.
- Po zamknięciu fokus wraca do dokładnego przycisku, który otworzył dialog.
- Wyłączone kontrolki nie są częścią sekwencji fokusu. Istniejące etykiety, statusy, alerty, walidacja, preflight, wybór wierszy i zapis pozostają bez zmian.

## Integralność i granice

- Wyłącznie lokalny cykl interakcji Vue; bez endpointów, migracji, uprawnień, grantów, feature flags, persystencji lub zmian tenant scope.
- Nie zmienia się format CSV, limit 50 rekordów, serwerowy preflight duplikatów, domyślne pomijanie duplikatów, jawny override, idempotencja, częściowy wynik ani audyt.
- Nie ma automatycznego importu, scalania, konwersji do kursanta ani zgody marketingowej.
- Bez SMS/e-mail/push, płatnych dostawców, płatności, produkcji/demo, aktywacji CRM dla OSK i zmian PKK/PWPW.
- CRM pozostaje **NIE WYDAWAĆ**; A17 **OPEN**; A21 **BLOCKED_EXTERNAL_EVIDENCE**; default-deny bez zmian.

## Testy akceptacyjne

- Chromium otwiera dialog przyciskiem, potwierdza fokus pola pliku, cykl Shift+Tab/Tab, Escape, zniknięcie dialogu i przywrócenie fokusu do przycisku otwierającego.
- Istniejący Chromium test importu nadal weryfikuje preflight, duplikaty, jawny wybór, Idempotency-Key i zapis tylko wybranych wierszy.
- Pełne Implementation CI oraz API Contract Gate muszą zakończyć się SUCCESS na identycznym finalnym SHA przed squash-merge.

## Reverse-engineering traceability

- `specs/screens/sales-crm-leads.yml#csv_import`: uzupełniono kontrakt klawiaturowego cyklu dialogu.
- `resources/js/modules/SalesCrm/SalesCrmWorkspace.vue`: semantyczna nazwa dialogu, wejście fokusu, trap Tab/Shift+Tab, Escape z ochroną aktywnego importu i przywrócenie fokusu.
- `tests/Browser/specs/sales-crm.spec.js`: regresja klawiaturowa dialogu.
- Wymaganie jest prezentacyjne i nie rozszerza żadnej domenowej zdolności ani uprawnienia.
