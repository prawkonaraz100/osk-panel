# 518. Zbiorcze anulowanie jazd praktycznych

## Problem operacyjny

Kalendarz obsługuje już zbiorcze przeplanowanie, zmianę przydziałów i zakończenie jazd. Anulowanie formalnej jazdy pozostaje komendą pojedynczej sesji: `POST /api/v1/training-sessions/{sessionId}/cancel`. W `routes/web.php` nie było zbiorczego endpointu, a `CalendarWorkspace.vue` nie udostępniało operatorowi zbiorczego przepływu anulowania. Przy nagłej niedostępności dnia biuro musiało powtarzać tę samą operację dla każdej jazdy.

## Zachowanie

- Operator wybiera od 2 do 20 zaplanowanych formalnych jazd praktycznych z aktualnie załadowanego okresu.
- Wymagany jest wspólny powód (1–1000 znaków), zapisywany w każdej anulowanej sesji i jej zdarzeniu audytowym.
- Przed zapisem operator widzi liczbę wybranych jazd i potwierdza destrukcyjną operację.
- Każda sesja musi być wciąż praktyczna, zaplanowana, mieć aktualną wersję, uprawnienie `training_sessions.cancel` i nie może mieć naliczonego kredytu godzinowego.
- Wszystkie wersje i uprawnienia są sprawdzane przed pierwszą zmianą. Zapis odbywa się w jednej transakcji; błąd lub konflikt dowolnej sesji wycofuje całą operację.
- Każda jazda przechodzi przez kanoniczną komendę anulowania: zasoby zostają zwolnione, powód i historia zachowane, audyt zapisany.
- Wymagany jest `Idempotency-Key`. Powtórzenie żądania nie anuluje ponownie sesji ani nie zwiększa wersji.
- Operacja nie tworzy automatycznych ofert kolejki i nie uruchamia powiadomień harmonogramu, SMS, e-mail ani push.

## Granice

Brak nowych uprawnień, tabel, automatycznej aktywacji funkcji dla OSK i integracji z zewnętrznymi dostawcami. Anulowanie nie usuwa jazdy ani historii kursanta.

## Akceptacja

- PostgreSQL feature tests: pełny sukces, zwolnienie claims, zapis powodu, atomowy rollback po nieaktualnej wersji, idempotentne ponowienie.
- Chromium E2E: wybór dwóch jazd, podanie powodu, jawne potwierdzenie, wynik w kalendarzu.
- API Contract Gate: operacja obecna w OpenAPI i wymaganym rejestrze operacji.
