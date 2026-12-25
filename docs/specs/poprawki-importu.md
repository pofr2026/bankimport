---
execution_tier: deep
---

# Poprawki importu (tryb `import`)

Poprawki błędów ścieżki importu plików camt.053 i CSV. Podstawa: zgoda właściciela z 2026-12-24 (`AGENTS.md`, „Decyzje właściciela”).

## 1. Zakres i zasady wspólne

Granice każdej poprawki:

- bez zmiany schematu i bez zmiany znaczenia klucza importu: ta sama poprawna treść pliku daje ten sam klucz co wcześniej, więc ponowny import nie tworzy drugiej linii;
- bez zmiany linii już zapisanych; bez wydania, wersji, tagu i nowej zależności;
- tryb `reconcile` i fasada `ReconcileReadApi` bez zmiany zachowania;
- podgląd pokazuje to samo, co zrobi zatwierdzenie;
- czego nie da się odczytać na pewno, tego import nie zapisuje i mówi dlaczego (nigdy inna kwota, inny znak, inny dzień); komunikat nie cytuje wartości z pliku.

| Przyrost | Treść | Status |
| --- | --- | --- |
| 1 | odczyt kwot i dat według zapisu pliku (§2) | zrobiony 2026-12-25 |
| 2 | jeden zapis wpisu przy równoczesnym imporcie i błędzie bazy (§3) | zrobiony 2026-12-25 |

## 2. Kwoty i daty według zapisu pliku

Czysta klasa `core/class/StatementValue.php` czyta kwoty i daty pliku dla importu, podglądu, podziału opłat i kontroli po imporcie. Wcześniej kwotę CSV czytała funkcja `price2num()`, która bierze separatory z języka użytkownika, a kwotę i kierunek CAMT rzutowanie na liczbę.

### 2.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-1 | kwota CSV nie zależy od języka użytkownika (en_US, de_DE, de_CH, fr_FR) | `ImportReadsFileNotationTest::test_csv_amounts_do_not_depend_on_the_users_language` |
| PI-2 | poprawna kwota CSV ma tę samą wartość co dotąd u użytkownika niemieckiego, więc ten sam klucz | `::test_valid_amounts_keep_the_value_…`, `::test_the_same_file_in_another_language_…`, klucze wzorcowe `KEYS`; plany wzorcowe `golden-plan-*.json` bez zmian |
| PI-3 | kwota, znak albo data CSV nie do odczytania to błąd wiersza w podglądzie i imporcie; na ekranie taki plik nie ma przycisku zatwierdzenia, więc nic z niego nie jest zapisane | `::test_an_unreadable_csv_row_…`, `::test_the_page_refuses_a_file_…`, `StatementValueTest` |
| PI-4 | pusta data waluty CSV nadal oznacza dzień księgowania | `::test_an_empty_value_date_…` |
| PI-5 | kwota, kierunek albo data CAMT nie do odczytania to błąd wpisu | `::test_an_unreadable_camt_entry_…`, `StatementValueTest` |
| PI-6 | nieczytelna opłata nie tworzy linii opłaty; nieczytelne saldo to „nie podano”, nie zero | `FeeSplitterTest`, `StatementSummaryParseTest` |

Red (przed poprawką, harness 24.0.4): en_US `-12,50` → -1250 i `1.234,56` → 1,23456; `1.234` → 1,234; `n/a` → 0; `12,50-` i `−12,50` → 12,50; `05.01.2026`, `31.02.26`, `heute` i data waluty `00.00.00` przyjęte; CAMT `12,50` → 12, `abc` i brak `Amt` → 0, brak albo nieznany `CdtDbtInd` → uznanie, `2026-02-31` → 3 marca, zła data waluty → dzień księgowania.

### 2.2 Decyzje

- **PI-a: dwa zapisy kwoty CSV.** Niemiecki (przecinek przed jednym lub dwoma miejscami, kropki tylko między grupami trzech cyfr) i zwykły z kropką dziesiętną (`1234.56`, przyjmowany dotąd w każdym języku). Liczba całkowita (`25`) też, bo nie ma w niej separatora.
- **PI-b: `1.234` jest odrzucane.** Może znaczyć 1234 albo 1,234, a w pliku nic tego nie rozstrzyga: eksport zawsze pisze dwa miejsca, więc taki zapis nie pochodzi z niezmienionego eksportu. To samo dotyczy każdego zapisu z trzema cyframi po ostatnim separatorze i grup bez części dziesiętnej.
- **PI-c: rok czterocyfrowy w CSV jest odrzucany, nie przyjmowany.** Dotąd taki plik dostawał rok 2020. Gdyby teraz był czytany poprawnie, ponowny import dopisałby po cichu drugą linię obok błędnej, bo dzień wchodzi do klucza.
- **PI-d: kwota CAMT to nieujemny `xs:decimal`.** Kierunek niesie wyłącznie `CdtDbtInd`, więc minus w `Amt` jest sprzeczny i odrzucany.
- **PI-e: błąd jednego wiersza wstrzymuje cały plik na ekranie**, jak dotąd przy każdym błędzie podglądu (ekran mówi teraz wprost, że nic nie zaimportowano). Odrzucone: zatwierdzanie reszty pliku, bo wyciąg zapisany w części łatwo uznać za kompletny.
- **PI-f: nieczytelna opłata nie wstrzymuje wpisu.** Kwota wpisu już ją zawiera, więc księgowanie jest pełne; brakuje tylko osobnej linii opłaty.

### 2.3 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 852 testy (9 pomijanych bez schematów ISO 20022); harness 24.0.4 156 zielonych; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat i tryb `reconcile` nietknięte, komunikaty bez wartości z pliku. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 3 średnie, 6 niskich, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI1-1 | średnie | na ekranie błąd wiersza wstrzymuje cały plik, a kryterium mówiło inaczej | zachowanie zostaje (PI-e), kryterium i dziennik poprawione, komunikat i test strony dodane |
| G2PI1-2 | średnie | po dacie ISO mógł stać dowolny tekst rozumiany przez `strtotime()` | poprawione (`CalendarDate::datePart()`), test |
| G2PI1-3 | średnie | sumy i liczności `TxsSummry` nadal rzutowane | poprawione, test |
| G2PI1-4 | niskie | nieczytelna opłata znika bez komunikatu | decyzja PI-f |
| G2PI1-5 | niskie | dziennik zmian mówił tylko o języku angielskim i pomijał odrzucane zapisy | poprawione |
| G2PI1-6 | niskie | nieaktualne komentarze w `ImportKey` i `EntryPlan` | poprawione |
| G2PI1-7 | niskie | klucz nie był sprawdzony przez zapis | klucze wzorcowe i ponowny import w innym języku |
| G2PI1-8 | niskie | README i INSTALL bez wymaganego zapisu | dopisane |
| G2PI1-9 | niskie | dokumenty stanu | uzupełnione |
| G2PI1-10 | info | dzień z czasu ze strefą zależy od strefy serwera, jak dotąd | wchodzi do klucza; poza tym przyrostem |
| G2PI1-11 | info | nieczytelny wpis ma w kontroli po imporcie kwotę 0 | nieosiągalne z ekranu (PI-e) |
| G2PI1-12 | info | wielkość pierwszej litery komunikatów | poprawione |
| G2PI1-13 | info | kody `CRDT` i `DBIT` także w innych klasach | zostaje: kody normy |

## 3. Jeden zapis wpisu: równoczesny import i błędy bazy

Kontrola duplikatu stała przed transakcją zapisu, więc dwa równoczesne zatwierdzenia tego samego pliku mogły obie strony przepuścić, a błąd zapytania znaczył „nie ma”. Teraz `writePlan()` zaczyna transakcję, blokuje wiersz rachunku (`SELECT … FOR UPDATE`), dopiero potem pyta o klucz i zapisuje. Odczyt i blokada: `core/class/ImportedEntries.php`, ze wspólnym `RegisterSql::lockAccount()`.

### 3.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-7 | dwa równoczesne zatwierdzenia tego samego pliku (camt.053, CSV) zapisują każdy wpis raz; drugie mówi „już zaimportowane” | `ConcurrentImportTest::test_two_simultaneous_imports_…` (dwie sesje HTTP, wyścig wymuszony blokadą) |
| PI-8 | brak odpowiedzi bazy na początek i koniec transakcji, blokadę, kontrolę duplikatu, zapis linii albo jej klucza to błąd wpisu i brak linii, także przy wpisie z osobną linią opłaty | `::test_an_entry_is_written_completely_or_not_at_all` (sześć awarii), `::test_a_split_entry_is_not_written_in_part` |
| PI-9 | import wywołany w otwartej transakcji odmawia raz dla całego pliku i nie zapisuje też sald wyciągu | `::test_an_import_inside_an_open_transaction_is_refused` |

Red (przed poprawką): w obu formatach każda linia zapisana dwa razy; przy błędzie kontroli duplikatu linia zapisana; w otwartej transakcji import przyjęty.

### 3.2 Blokady i transakcje

- **Kolejność blokad:** rejestry trybu `reconcile` i zmiana trybu rachunku też zaczynają od tego samego wiersza `llx_bank_account`, a import nie sięga po żadną ich tabelę przed blokadą, więc nie ma dwóch kolejności, które dałyby zakleszczenie.
- **MariaDB z `innodb_snapshot_isolation` (domyślnie od 11.6):** pierwszym poleceniem transakcji jest odczyt z blokadą, więc migawka powstaje po czekaniu i widzi zapis poprzednika; błąd 1020 nie ma z czego powstać. Pełny zestaw zielony na 11.8. Gdyby silnik mimo to zakończył transakcję (1020, zakleszczenie), każdy następny krok sprawdza wynik i kończy wpis błędem, zanim powstanie linia bez klucza albo sama opłata.
- **Zagnieżdżenie:** w otwartej transakcji odczyt mógłby pochodzić ze starej migawki, a zagnieżdżony `rollback()` Dolibarra nie cofa linii. Odmowa jak w rejestrach `reconcile`.
- Blokada trwa tyle co zapis jednego wpisu; drugi import czeka, nie odmawia.
- **PI-g: tryb rachunku nadal jest czytany raz na żądanie (2A-8), nie ponownie pod blokadą.** Import, który już trwa, gdy ktoś przestawia rachunek na `reconcile`, dokończy plik, tak jak dotąd. Zmiana tej zatwierdzonej reguły nie należy do zgłoszeń tej zgody; zgłoszone właścicielowi.

### 3.3 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 852 testy (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 167 zielonych; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat i tryb `reconcile` nietknięte. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 9 niskich, 3 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI2-1 | średnie | błąd `BEGIN` omijał ochronę (każde polecenie osobno) | poprawione, test |
| G2PI2-2 | średnie | tryb rachunku nie jest sprawdzany ponownie pod blokadą | zostaje (PI-g), do decyzji właściciela |
| G2PI2-3 | niskie | zapis sald wyciągu mógł się zakleszczyć, `COMMIT` bez kontroli | poprawione: ta sama blokada i kontrola wyniku |
| G2PI2-4 | niskie | odmowa w otwartej transakcji dopiero przy wpisie, salda i tak zapisane | poprawione: raz przed plikiem, test także dla CAMT |
| G2PI2-5 | niskie | wyjątek wewnątrz rdzenia mógł zostawić otwartą transakcję | poprawione (`undoTransaction()`, `\Throwable`) |
| G2PI2-6 | niskie | błąd zapisu linii pokazywał tekst bazy | poprawione: tekst tylko w logu, test |
| G2PI2-7 | niskie | „popraw plik” także przy błędzie bazy | poprawione: neutralny komunikat |
| G2PI2-8…10 | niskie | luki w testach (drugi import „już zaimportowane”, wpis z opłatą, błąd HTTP) | poprawione |
| G2PI2-11…13 | niskie, info | opisy i dokumenty stanu | poprawione |
| G2PI2-14 | info | przekroczony czas blokady czeka przy każdym wpisie osobno | zostaje: wymaga wiersza rachunku trzymanego dłużej niż limit bazy |
