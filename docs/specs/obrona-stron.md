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
| 2 | plik wyciągu na stronie importu: komunikaty, odczyt XML, przechowanie, potwierdzenie, długości i kwoty (§5) | zrobiony 2026-12-25 |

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

## 5. Plik wyciągu na stronie importu

| Id | Kryterium | Dowód |
| --- | --- | --- |
| OS-10 | komunikat strony importu to tekst językowy z liczbami albo tekst zabezpieczony w jednym miejscu; nieczytelny XML daje powód i numer wiersza, nigdy tekst parsera | `ImportPageMessagesTest`, `ImportPageGuardTest::test_an_unreadable_xml_names_the_line_and_quotes_nothing` |
| OS-11 | oba czytniki odrzucają przed parsowaniem plik z deklaracją typu dokumentu, element z ponad 1000 atrybutów i kodowanie, które zapisuje znaczniki inaczej niż w ASCII | `StatementXmlTest`, `::test_the_import_refuses_the_documents_the_reconcile_mode_refuses` |
| OS-12 | plik czeka tylko między podglądem a potwierdzeniem; znika po potwierdzeniu, anulowaniu i podglądzie, którego nie można potwierdzić, a porzucony po godzinie przy następnym wejściu kogokolwiek na stronę; własne spóźnione potwierdzenie nie usuwa własnego pliku | `::test_the_parked_file_exists_only_between_preview_and_confirmation`, `::test_a_file_that_cannot_be_confirmed_is_not_kept`, `::test_every_visit_removes_files_of_abandoned_previews`, `::test_the_visit_that_confirms_does_not_remove_its_own_file` |
| OS-13 | plik potwierdza i anuluje tylko sesja, która go przesłała; akcja wymaga POST i tokenu niezależnie od ustawień Dolibarra | `::test_only_the_session_that_uploaded_the_file_confirms_or_cancels_it`, `::test_a_link_neither_confirms_nor_cancels`, `::test_a_confirmation_needs_the_token` |
| OS-14 | nowy wpis z wartością dłuższą niż kolumna `llx_bank` (referencja i numer wyciągu 50, bank 255 znaków; nazwę i tytuł skraca już planista, `poprawki-importu.md` §6) jest nazwany w podglądzie i imporcie i nie jest zapisany; reszta pliku wchodzi | `::test_an_entry_the_bank_line_cannot_hold_is_named_and_not_written`, `::test_a_value_of_the_full_length_is_stored`, `::test_spaces_around_the_bank_do_not_count` |
| OS-15 | kwota ma najwyżej 12 cyfr przed częścią dziesiętną (bez zer wiodących); zapis wykładniczy jest odrzucany | `StatementValueTest` |
| OS-16 | plik ponad limit serwera to komunikat o wielkości, nie o braku pliku lub tokenu; umlauty w komunikatach są czytelne | `::test_a_file_over_the_limit_of_the_server_is_called_too_large`, `::test_a_message_shows_umlauts` |

- **OS-f: limit atrybutów** (`StatementXml`), bo czas libxml rośnie co najmniej z kwadratem ich liczby w jednym elemencie. Element camt ma ich kilka. Kontrole porównują bajty ASCII, więc przechodzą tylko UTF-8, US-ASCII, ISO-8859 i Windows-125x; banki wysyłają UTF-8. Liczone są znaki `=` między kolejnymi `<`, więc także w tekście: ponad 1000 w jednym tekście to odmowa, której plik banku nie wywoła. Reguły obejmują też plik już zarchiwizowany w trybie „uzgadniaj”.
- **OS-g: długość sprawdzana po rozpoznaniu wpisu.** Wpis, który już jest na rachunku (także skrócony przez bazę bez trybu ścisłego), pozostaje „już zaimportowany” (`::test_an_entry_already_in_the_account_stays_imported_whatever_its_length`). Zbyt długa wartość nie blokuje całego pliku jak nieczytelna kwota, bo użytkownik nie poprawi jej w pliku banku: wpisuje operację ręcznie. Zapisywane wartości się nie zmieniają: baza ścisła odrzucała takie wpisy także dotąd, a nieścisła zapisywała je skrócone, teraz ich nie zapisuje.
- **OS-h: porzucony plik** usuwa następne wejście na stronę, bo moduł nie ma zadania okresowego. Bez wejścia plik zostaje w `documents/bankimport/temp`, poza katalogiem WWW.

## 6. Kontrole i bramki

### 6.1 Przyrost 1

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

### 6.2 Przyrost 2

Red (przed poprawką, harness 24.0.4): 15 z 18 przypadków `ImportPageGuardTest`, 6 przypadków `StatementValueTest`, `ImportPageMessagesTest`. Zapis `1e999` był odrzucany już wcześniej (`poprawki-importu.md` §2); nieskończoność dawała tylko kwota z setkami cyfr.

| Kontrola | Wynik |
| --- | --- |
| testy | po scaleniu main: jednostkowe 982 (9 pomijanych bez schematów ISO 20022), integracyjne 236 na 24.0.4; `upgrade.sh` z `v0.0.18` |
| składnia | `php -l` na PHP 8.0 bez błędów |
| bramka 2 | jeden recenzent Opus: 0 wysokich, 2 średnie, 7 niskich, 5 informacji |

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2OS2-1 | średnie | zbyt długa wartość blokowała cały plik, a radzony wpis ręczny tego nie rozwiązywał | poprawione: OS-14, OS-g |
| G2OS2-2 | średnie | zadeklarowane inne kodowanie omijało limit atrybutów | poprawione: OS-11 |
| G2OS2-3 | niskie | umlauty w komunikacie o konflikcie kodowane kilka razy | poprawione: OS-16 |
| G2OS2-4 | niskie | plik ponad limit serwera dawał komunikat o tokenie albo o braku pliku | poprawione dla strony importu: OS-16; strona uzgadniania bez zmian |
| G2OS2-5 | niskie | spóźnione potwierdzenie usuwało własny plik | poprawione: OS-12 |
| G2OS2-6 | niskie | README obiecywał POST także dla strony ustawień | poprawione w README |
| G2OS2-7 | niskie | długość banku liczona ze spacjami, które rdzeń obcina | poprawione: OS-14 |
| G2OS2-8 | niskie | kwota z 15 cyframi gubiła grosze | poprawione: OS-15 |
| G2OS2-9 | niskie | brak dowodu dla OS-g | test dodany |
| G2OS2-10…14 | info | znak `=` w tekście, dwuklik na potwierdzeniu, zakres testu OS-14, numer wiersza po usunięciu `xmlns`, miejsce na wynik bramki | opisane w OS-f; dwuklik bez zmian (drugie żądanie: podgląd wygasł, bez podwójnego zapisu); reszta poprawiona |
