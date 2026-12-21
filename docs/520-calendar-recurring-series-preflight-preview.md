# 520. Podgląd konfliktów przed zapisem serii jazd

## Luka

Edytor serii cyklicznej wysyłał od razu polecenie utworzenia całej serii. Backend atomowo odrzucał wszystkie wpisy przy konflikcie dowolnego tygodnia, ale operator nie widział wcześniej dat ani przyczyny blokady.

## Zmiana

- Akcja „Sprawdź terminy” wywołuje istniejący read-only preflight osobno dla każdego tygodniowego wystąpienia.
- Podgląd pokazuje wszystkie daty, dostępność, konflikty zasobów oraz blokady i ostrzeżenia dokumentów.
- Każda zmiana kursanta, kursu, daty, godziny, czasu, liczby tygodni lub zasobów unieważnia podgląd.
- „Utwórz całą serię” pozostaje niedostępne, dopóki wszystkie wystąpienia nie mają aktualnego, dostępnego wyniku.
- Zapis nadal używa istniejącego polecenia idempotentnego; serwer ponownie sprawdza konflikty i tworzy serię atomowo. Podgląd nie rezerwuje zasobów.

## Bezpieczeństwo i zakres

Brak nowych endpointów, tabel, uprawnień, grantów i aktywacji funkcji. Istniejące training_sessions.create, tenant scope, audyt, claims i transakcja pozostają autorytatywne. Bez automatycznych rezerwacji, SMS/e-mail/push, płatnych dostawców, wdrożeń produkcyjnych/demo i zmian PKK/PWPW.

## Akceptacja

Chromium przechodzi pełną ścieżkę: wybór kursu i zasobów, sprawdzenie trzech tygodni, potwierdzenie wszystkich dat jako dostępnych, a dopiero potem jawny zapis całej serii.
