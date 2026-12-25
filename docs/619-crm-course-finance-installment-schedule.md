# Finanse kursu — harmonogram rat, zaległości i podsumowanie

**Status:** implementacja w toku · CRM NIE WYDAWAĆ

## Cel
Zapewnić biuru OSK czytelne rozliczenie konkretnego zapisu na kurs: należności i raty z terminami, częściowe wpłaty, zaległe saldo oraz podsumowanie kursanta z rozbiciem na kursy.

## Model i zachowanie
- Harmonogram jest materializowany jako 2–24 osobnych należności Student Finance; każda rata zachowuje dokładny course_enrollment_id, studenta i organizację.
- Kwoty rat muszą sumować się dokładnie do należności źródłowej; terminy są prawidłowe i ściśle rosnące.
- Rozłożenie na raty anuluje należność źródłową z zachowaniem historii; nie jest dozwolone po zapisaniu jakiejkolwiek historii wpłat.
- Status opłacenia wynika z ważnych wpłat, a zaległość jest projekcją pozostałej kwoty po terminie według strefy czasowej organizacji.
- Podsumowanie kursanta pokazuje należności, wpłaty, saldo i zaległości łącznie oraz osobno dla każdego zapisu na kurs.

## Alerty biura
- Pozostaje wyłącznie istniejący mechanizm powiadomień wewnątrz panelu.
- Przypomnienia są jawnie opt-in i domyślnie wyłączone; odbiorcy muszą mieć aktywne student_finance.view z zakresem organizacji.
- Bez SMS, e-mail, push, zewnętrznego dostawcy ani automatycznego włączenia ustawienia.

## Odbiór
- Feature test sprawdza harmonogram związany z konkretnym zapisem, częściową wpłatę, zaległość i projekcję per kurs.
- Chromium E2E przechodzi przez rzeczywisty panel kursanta, tworzy należność dla kursu, rozkłada ją na raty, rejestruje wpłatę i sprawdza saldo oraz zaległości po odświeżeniu.
- API Contract Gate i pełne Implementation CI muszą zakończyć się sukcesem na identycznym finalnym SHA.

## Granice
CRM pozostaje NIE WYDAWAĆ. A17 pozostaje OPEN, A21 pozostaje BLOCKED_EXTERNAL_EVIDENCE. Bez produkcji/demo, bez auto-enable OSK, bez auto-grantów i bez osłabiania default-deny. Bez płatności online, SMS/e-mail/push lub płatnego dostawcy.
