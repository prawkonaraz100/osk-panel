# Operacyjna ewidencja czasu pracy pracowników

## Zakres
Ewidencja operacyjna czasu obecności/pracy w OSK: rozpoczęcie i zakończenie przedziału, przerwy, tygodniowe zestawienia netto, korekty zatwierdzane przez HR/biuro i niezmienna historia zdarzeń. To nie jest moduł płacowy, rozliczenie wynagrodzeń, ewidencja zgodności z prawem pracy ani deklaracja zgodności ustawowej.

## Dostęp
- Pracownik z `worktime.view.own` widzi wyłącznie rekordy powiązane z aktywnym `staff_membership_links` jego członkostwa. Może rozpocząć pracę, rozpocząć/zakończyć przerwę i zakończyć własny przedział.
- HR/biuro z jawnym `worktime.view.organization` widzi tygodniowe zestawienia organizacji; jawne `worktime.manage` pozwala korygować zakończone przedziały.
- Brak uprawnienia lub scope oznacza odmowę. Brak automatycznych grantów i automatycznego aktywowania funkcji.
- Izolacja organizacji jest wymuszana w zapytaniach i kluczach obcych.

## Reguły
- Jeden otwarty przedział na pracownika; brak nakładających się aktywnych przerw.
- Nie można zakończyć pracy podczas aktywnej przerwy.
- Czas netto to czas przedziału pomniejszony o zamknięte przerwy.
- Korekta wymaga uzasadnienia, podnosi wersję rekordu i dopisuje zdarzenie before/after. Historia jest append-only na poziomie bazy.
- Nie ma zatwierdzania/odrzucania automatycznego, naliczania płac, eksportu do dostawców ani komunikacji zewnętrznej.

## Operacje
- `POST /api/v1/work-time/entries`: rozpoczęcie pracy.
- `POST /api/v1/work-time/entries/{entryId}/breaks`: rozpoczęcie przerwy.
- `POST /api/v1/work-time/entries/{entryId}/breaks/end`: zakończenie przerwy.
- `POST /api/v1/work-time/entries/{entryId}/stop`: zakończenie i wysłanie przedziału.
- `GET /api/v1/work-time/weekly?week_start=YYYY-MM-DD[&staff_id=UUID]`: zestawienie tygodniowe.
- `PATCH /api/v1/work-time/entries/{entryId}/correction`: korekta HR/biura.
- `GET /api/v1/work-time/entries/{entryId}/history`: historia zmian.

## Ograniczenia produktu
Nie deklaruje zgodności ustawowej ani nie zastępuje ewidencji wymaganej przez przepisy. Nie obsługuje płac, nadgodzin, delegacji, urlopów, harmonogramów zmianowych ani integracji z urządzeniami rejestrującymi.
