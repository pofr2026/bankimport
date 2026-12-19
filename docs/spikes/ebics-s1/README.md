# Próba S-1 biblioteki EBICS (D6-0, 2026-12-19)

Dowód do `docs/specs/odbior-ebics.md` §19. Kod próby, nie kod modułu: rozszerzenie `.phps`, żeby lint CI na PHP 8.0 go pomijał (składnia PHP 8.5, jak biblioteka). Wyniki (`out/`) i klucze nie są w repozytorium: klucze, certyfikaty i dane generowane są przy każdym przebiegu, wszystko fikcyjne.

Przebieg całkowicie bez sieci (`--network none`), atrapa banku `src/FakeBank.phps` za `HttpClientInterface` biblioteki `ebics-api/ebics-client-php` v3.2.1 (commit `c0cd3d4`).

Odtworzenie (po zmianie rozszerzeń z powrotem na `.php` i sklonowaniu biblioteki do `lib/` obok katalogu `spike/`):

```
git clone --depth 1 --branch v3.2.1 https://github.com/ebics-api/ebics-client-php.git lib
docker build -t ebics-spike-php:8.5 spike/docker
docker run --rm --network none -v "$PWD":/w -w /w ebics-spike-php:8.5 spike/run.php
```
