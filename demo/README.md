# OSK Panel — demo lokalne Windows (WSL2)

To **osobny zestaw pomocniczy**, nie zmiana main ani kandydata wydania. Runtime pochodzi z archiwum RC d6990d161695204d52bbd92e588dd1494fc31129; do kopii roboczej dołączany jest dokładny harness deweloperski z tego SHA (Composer dev i Playwright). Nie przebudowujemy frontendu.

## Warunki
Windows z WSL2 (Ubuntu), działający lokalny Docker Desktop z włączoną integracją WSL2, Git, PHP 8.5 CLI z pdo_pgsql, redis, mbstring, intl i wymaganiami Composer, Composer, Node 24.20.0 (.nvmrc), Python 3, curl, Docker Compose >= 2.24.4 (!override). Korzystaj z istniejącej instalacji, nie z serwera produkcyjnego. Porty 15432, 16379, 15000, 8123, 8125, 2526 muszą być wolne. Nie zatrzymuj cudzych usług.

## Uruchomienie (terminal Ubuntu/WSL2)
```bash
git clone --branch demo/local-rc-d6990 --single-branch --depth 2 https://github.com/prawkonaraz100/osk-panel.git ~/osk-demo-tools
cd ~/osk-demo-tools
(cd tests/Browser && npm ci --omit=optional && npx --no-install playwright install --with-deps chromium)
bash demo/run-local-demo.sh "/mnt/c/Users/TWOJ_LOGIN/Downloads/osk-panel-d6990d161695204d52bbd92e588dd1494fc31129.zip" "$HOME/osk-demo-d6990" --keep
```
Zastąp ścieżkę ZIP rzeczywistą ścieżką. Użyj nowego, nieistniejącego katalogu. Po komunikacie Demo ready otwórz **http://127.0.0.1:8123/login** w Windows. Login: browser-student-initial-license@example.test. Losowe hasło wyłącznie w lokalnym pliku `~/osk-demo-d6990/credentials.txt` (np. `cat ~/osk-demo-d6990/credentials.txt`). Nie zamykaj terminala WSL. Jeśli Windows nie przekazuje localhost WSL, otwórz adres w przeglądarce WSL; nie zmieniaj bind na 0.0.0.0 ani nie wystawiaj tunelu.

## Dane i ścieżka
OSK student-initial-license (fikcyjna nazwa potrzebna istniejącemu stock-fixture), filia, instruktor, pojazd, dwoje syntetycznych kursantów z ręcznym fikcyjnym PKK. Maria Kalendarzowa: kurs B, dostęp do nauki przypisany na karcie kursanta, nieaktywowana licencja; jedna jednostka pozostaje w puli. Kalendarz: dzień wypisany w evidence/result.json (wczoraj wg Warszawy), jazda ukończona z 60 min i druga planowana. Karta szkolenia R1 pobrana jako realny PDF. Potwierdzenie wydruku w aplikacji nie oznacza fizycznego wydruku.

## Bezpieczeństwo i zatrzymanie
Nowy losowy projekt Compose, osobny wolumen, oddzielne porty loopback i odrębne lokalne klucze. Nie ma połączenia z produkcją. Testowy SMTP przyjmuje wyłącznie adres demo; zewnętrzni odbiorcy są odrzucani. Nie testuje dostarczania maila produkcyjnego. Ctrl+C zatrzymuje lokalny serwer, pocztę i usuwa **tylko** zasoby tego projektu demo (dane testowe są odtwarzalne, nie przeznaczone do przechowywania). PDF, zrzuty, result.json zostają w evidence/. Ponowne uruchomienie wymaga nowej ścieżki roboczej. Wariant --once wykonuje całą ścieżkę i zatrzymuje zasoby sam.

## Weryfikacja
Skrypt sprawdza SHA-256 tar.gz, manifest, checksum i brak .env, sprawdza PHP i lokalny Docker, uruchamia istniejący bootstrap oraz niezależny Playwright walkthrough. Wynik w evidence/result.json. Weryfikacja na GitHub-hosted Ubuntu nie stanowi testu natywnego Windows ani jego przekazywania localhost. Brak podglądu publicznego. Nie używaj prawdziwych danych.
