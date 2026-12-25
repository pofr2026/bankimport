---
execution_tier: deep
---

# Obrona stron modułu

Kto może otworzyć strony modułu, co z repozytorium trafia na serwer i jak strony obchodzą się z niezaufanym plikiem. Podstawa: zlecenie właściciela z 2026-12-24 (poprawki po przeglądach w osobnych sesjach).

## 1. Zakres i zasady wspólne

- bez zmiany schematu, klucza importu, istniejących linii, wydania, wersji i tagu; bez nowej zależności;
- praw już nadanych moduł nie odbiera;
- komunikat dla użytkownika mówi, co zrobić, i nie cytuje treści pliku ani bazy.

| Przyrost | Treść | Status |
| --- | --- | --- |
| 1 | dostęp do stron (§2), skrypty poza wierszem poleceń (§3), paczka wydania i zależności (§4) | zrobiony 2026-12-25 |

## 2. Dostęp do stron

| Id | Kryterium | Dowód |
| --- | --- | --- |
| OS-1 | nowy użytkownik nie dostaje żadnego prawa modułu | `PageAccessTest::test_a_new_user_gets_no_right_of_the_module` |
| OS-2 | prawo otwiera stronę użytkownikowi firmy, a kontu powiązanemu z kontrahentem nie (`import.php`, `reconcile.php`) | `::test_the_right_opens_the_page_only_for_a_user_of_the_company` |
| OS-3 | to samo dla strony ustawień i konta z flagą administratora | `::test_an_external_administrator_does_not_open_the_setup_page` |
| OS-4 | aktualizacja nie odbiera praw nadanych wcześniej, a po ponownej aktywacji nowy użytkownik nie dostaje żadnego | `UpgradeTest` (`v0.0.18`, `a29e490`) |
| OS-5 | `build/module_descriptor.json` powtarza wartość domyślną deskryptora | `DescriptorTest::test_release_descriptor_matches_the_descriptor` |

- **OS-a: jedna klasa `PageAccess`** dla trzech stron. Konto powiązane z kontrahentem jest odrzucane także wtedy, gdy ma prawo: dane bankowe dotyczą całej firmy.
- **OS-b: wartość domyślna prawa zmienia się dopiero przy ponownej aktywacji**, bo Dolibarr zapisuje ją wtedy w `llx_rights_def`. Opis i zapytanie tylko do odczytu, które pokazuje posiadaczy prawa: `PERMISSIONS.md`.
- **OS-c: fasada `ReconcileReadApi` bez zmian**: użytkownika sprawdza strona modułu, który ją woła; `INSTALL.md` nazywa ten obowiązek.

## 3. Skrypty tylko dla wiersza poleceń

Moduł leży w katalogu WWW Dolibarra, więc przy instalacji z klonu przeglądarka może wywołać każdy plik.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| OS-6 | każdy skrypt w `tests/` i `docs/spikes/` kończy się poza CLI kodem 403, zanim cokolwiek zrobi; plik z samą klasą nie potrzebuje odmowy | `CommandLineScriptsTest` (przegląda wszystkie pliki, więc obejmie też nowe), `PageAccessTest::test_a_script_for_the_command_line_does_nothing_over_http` |

`INSTALL.md` zaleca paczkę ZIP i odradza klon na serwerze produkcyjnym.

## 4. Paczka wydania i zależności

| Id | Kryterium | Dowód |
| --- | --- | --- |
| OS-7 | paczka zawiera dokładnie to, czego potrzebuje instalacja: kod, SQL, teksty, obraz, licencję i instrukcje | `ReleasePackageTest::test_it_holds_exactly_what_an_installation_needs` |
| OS-8 | każdy plik wczytywany ze ścieżki modułu jest w paczce | `::test_every_file_it_loads_is_inside` |
| OS-9 | wersja z paczki jest wersją modułu; bez niej wartość z deskryptora; uszkodzony plik nie psuje strony modułów | `BankImportHelperTest`, `::test_the_module_reads_its_version_from_the_package` |

- **OS-d: lista tego, co wchodzi (`build/package.sh`)**, a nie lista wykluczeń: nowy plik roboczy nie trafi do paczki sam. Skrypt da się uruchomić i sprawdzić bez wydania.
- **OS-e: `vlucas/phpdotenv` usunięte.** Służyło tylko do odczytu wersji z `.env`, a tę samą wersję ma `module_descriptor.json` z paczki. Moduł nie ma już zależności w działaniu, więc paczka jest bez `vendor/`; Composer potrzebny jest tylko do testów. Odrzucone: aktualizacja biblioteki, bo zostawiałaby pięć pakietów dla jednego napisu.
- Zmienna środowiskowa `VERSION` serwera nie zmienia już wersji modułu.

## 5. Kontrole i bramki

### 5.1 Przyrost 1

Red (przed poprawką, harness 24.0.4): nowy użytkownik otwierał `import.php`; konto powiązane z kontrahentem otwierało strony, do których miało prawo; skrypt aktywacji harnessu wykonywał się przez HTTP; `BankImportHelper::releasedVersion()` i `build/package.sh` nie istniały.

| Kontrola | Wynik |
| --- | --- |
| testy | po scaleniu main: jednostkowe 874 (9 pomijanych bez schematów ISO 20022), integracyjne 177 na 24.0.4; `upgrade.sh` z `v0.0.18` i `a29e490` |
| paczka | rozpakowana na czystym Dolibarrze 24.0.4 (bez `vendor/`): moduł się aktywuje, trzy strony się otwierają |
| składnia, zależności | `php -l` na PHP 8.0 i `composer audit` bez uwag |
| bramka 2 | jeden recenzent Opus: 0 wysokich, 0 średnich, 6 niskich, 4 informacje |

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2OS1-1 | niskie | administrator powiązany z kontrahentem to w Dolibarrze zwykły stan, a przewodnik nie wyjaśniał odmowy | poprawione: `SETUP_GUIDE.md`, `PERMISSIONS.md`, ChangeLog |
| G2OS1-2 | niskie | nieaktualny komentarz w `ci.yml` | poprawione |
| G2OS1-3 | niskie | przy Multicompany moduł trzeba aktywować ponownie w każdej jednostce | poprawione w dokumentach |
| G2OS1-4 | niskie | paczka brała także pliki spoza Git i mieszała się ze starszą | poprawione: tylko pliki znane Git, odmowa przy istniejącym katalogu, testy |
| G2OS1-5 | niskie | paczka nie była uruchomiona na Dolibarrze | sprawdzone ręcznie jak wyżej |
| G2OS1-6 | niskie | fasada nie odrzuca kont powiązanych z kontrahentem | zostaje (OS-c); `INSTALL.md` nazywa obowiązek modułu wołającego |
| G2OS1-7…10 | info | `upgrade.sh` bez Composera, opis przykładów w README, powtarzana nazwa prawa, stan dokumentów | poprawione |
