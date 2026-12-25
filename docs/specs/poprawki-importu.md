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
| 3 | rozpoznawanie wpisu, którego klucz już jest na rachunku (§4) | zrobiony 2026-12-25 |
| 4 | tylko wpisy zaksięgowane przez bank (§5) | zrobiony 2026-12-25 |
| 5 | teksty, kodowanie, dzień i opłaty (§6), rachunek i kontrole wyciągu (§7) | zrobiony 2026-12-25 |
| 6 | znane linie rachunku czytane raz (§8) | zrobiony 2026-12-25 |
| 7 | inny kontrahent pod tą samą referencją, zwrot opłaty (§9) | zrobiony 2026-12-25 |
| 8 | wpis z referencją zastępczą „0” przy innym ustawieniu podziału opłat (§10) | zrobiony 2026-12-25 |
| 9 | nazwa kontrahenta z plików camt .08 w nowych liniach (§11) | zrobiony 2026-12-25 |
| 10 | kontrola po imporcie dla wpisów z referencją zastępczą „0” (§12) | zrobiony 2026-12-25 |
| 11 | wpisy bez referencji i z „0”: drugi zapis i ciche pominięcia, nazwa w uwadze, kontrola przy wspólnej referencji (§13) | zrobiony 2026-12-25 |
| 12 | linia ręczna bez nazwy, linia dla każdego wpisu, kontrola kilku wyciągów w pliku (§14) | zrobiony 2026-12-25 |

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

## 4. Rozpoznawanie wpisu, którego klucz już jest

Klucz wpisu z `AcctSvcrRef` powstaje z samej referencji, a banki nadają jedną referencję kilku operacjom (płatność i jej storno, wpisy paczki). Dotąd każda następna znikała jako „już zaimportowane”. Klucz zostaje bez zmian; o tym, czym jest znaleziona linia, rozstrzyga czysta klasa `core/class/EntryRecognition.php` na liniach z `ImportedEntries::linesOf()`, tak samo w podglądzie (z liniami, które zapisze ten sam plik) i w zapisie. Zasada: **linia oznacza jedną operację, więc odpowiada jej najwyżej jeden wpis pliku**; co zostaje bez linii, jest nazwane, nigdy pominięte jako „już zaimportowane”.

| Wynik | Kiedy | Co widzi użytkownik |
| --- | --- | --- |
| `new` | brak linii z kluczem wpisu | zapis |
| `duplicate` | bez referencji: klucz się zgadza (dla „0” przy bieżącym ustawieniu podziału opłat, §13); z referencją: wolna linia z tą samą kwotą netto (linia z importu razem z jej linią opłaty albo linia wpisana ręcznie z referencją jako numerem) i tym samym dniem, której kontrahent nie jest wyraźnie inny (§9) | „już zaimportowane” |
| `repeated` | te same dane, także kontrahent, co wcześniejszy wpis pliku, a wolnej linii już nie ma | informacja z numerami wpisów |
| `other_setting` | wpis z „0” pasuje do linii tylko przy drugim ustawieniu podziału opłat (§13) | informacja z dniem, kwotą i numerem linii |
| `by_hand` | wpis z „0”: linia bez klucza importu ma ten sam dzień, kwotę i nazwę (§13) | jak wyżej, „możliwy wpis ręczny” |
| `other_party` | linia z tą samą referencją, kwotą i dniem ma wyraźnie innego kontrahenta (§9); bez referencji: wcześniejszy wpis pliku różni się tylko kontrahentem (§13) | informacja z danymi obu operacji |
| `changed` | wolna linia z importu ma inną kwotę w tym samym kierunku i dniu albo tę samą kwotę innego dnia | informacja z numerem linii, obie możliwości: zmiana ręczna albo inna operacja |
| `conflict` | pozostałe wpisy z tą referencją | błąd z numerem linii, reszta pliku importowana |
| `misread` | linia zapisana dla tego wpisu ma inną kwotę: wiersz CSV źle odczytany dawniej (§2) albo wpis podzielony bez swojej linii opłaty (§10) | błąd z numerem linii |

### 4.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-10 | storno z referencją płatności to błąd wpisu, w tym samym i w osobnym pliku; nic nie jest zapisane drugi raz | `ImportRecognizesEntriesTest::test_a_reversal_…`, `EntryRecognitionTest` |
| PI-11 | ponowny import tego samego pliku, inne ustawienie podziału opłat i linia zmieniona ręcznie nie dają błędu ani drugiego zapisu | `::test_the_same_file_with_the_other_fee_setting_…`, `::test_a_line_changed_by_hand_…`, `EntryRecognitionTest` |
| PI-12 | operacja wpisana ręcznie z referencją banku kończy konflikt | `::test_a_transaction_entered_by_hand_…` |
| PI-13 | powtórzenie w jednym pliku ma własny komunikat, w podglądzie i imporcie | `::test_identical_rows_of_one_file_…` |
| PI-14 | wiersz zapisany dawniej ze złą kwotą nie dostaje drugiej linii obok błędnej | `::test_a_row_imported_earlier_with_a_misread_amount_…` |
| PI-15 | ekran nazywa konflikt i powtórzenie i nadal importuje resztę pliku | `::test_the_page_names_the_conflict_…` |

Red (przed poprawką): storno i drugi wpis paczki w podglądzie i imporcie „duplicate”; powtórzenia bez odróżnienia; linia zmieniona ręcznie bez informacji.

### 4.2 Decyzje

- **PI-h: konfliktu import nie zapisuje.** Druga linia pod tym samym kluczem wymagałaby zmiany znaczenia klucza (poza zgodą). Operator wpisuje ją ręcznie z tym samym numerem.
- **PI-i: konflikt nie wstrzymuje pliku**, inaczej niż błąd odczytu (PI-e): plik jest czytelny, a banku nie da się poprosić o inną referencję, więc wstrzymany wyciąg nigdy nie dałby się zaimportować.
- **PI-j: możliwa zmiana ręczna to informacja, nie błąd.** Z samych danych nie widać, czy ktoś zmienił linię, czy bank użył referencji dwa razy; błąd przy każdym ponownym imporcie byłby fałszywym alarmem, a cisza ukrywałaby drugą możliwość.
- **PI-k: dzień musi się zgadzać dokładnie**, z dniem zapisanym przez bank albo z dniem tej samej chwili na tym serwerze (tak zapisywały wcześniejsze wersje). Tolerancja dnia ukrywałaby taką samą operację następnego dnia.
- **PI-l: rozpoznanie dawnej złej kwoty liczy też klucz, który zbudowała starsza wersja.** Bez tego poprawka z §2 dopisałaby przy ponownym imporcie drugą, poprawną linię obok błędnej.

### 4.3 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 890 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 175 zielonych; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat i tryb `reconcile` nietknięte. Bramka 2 (jeden recenzent Opus, tylko odczyt): 2 wysokie, 2 średnie, 5 niskich, 2 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI3-1 | wysokie | jedna linia ręczna albo przypadkowa suma linii kończyła konflikt kilku wpisów po cichu | poprawione: linia odpowiada jednemu wpisowi, kwota i dzień muszą się zgadzać, bez sum; testy |
| G2PI3-2 | wysokie | „powtórzone” liczone z samego klucza: płatność po stornie w odwrotnej kolejności wyglądała na powtórzenie | poprawione: porównanie danych wpisów; testy odwrotnej kolejności |
| G2PI3-3 | średnie | wpisanie ręczne nie kończyło konfliktu przy tej samej kwocie innego dnia | poprawione, test |
| G2PI3-4 | średnie | porównanie kwoty głównej bez opłaty myliło różne operacje | poprawione: tylko kwota netto; każdy przypadek testowany z podziałem i bez |
| G2PI3-5 | niskie | `misread` mógł wskazać poprawną linię innego wiersza | poprawione: linia zajęta przez inny wiersz się nie liczy; tekst nazywa tę możliwość |
| G2PI3-6…7 | niskie | teksty `changed` i `repeated` bez drugiej możliwości | poprawione |
| G2PI3-8…9 | niskie | nieaktualne komentarze, słabsze testy | poprawione |
| G2PI3-10 | info | osobny błąd na każdy wpis przy banku ze stałą referencją | poprawione: jeden tekst z listą wpisów |
| G2PI3-11 | info | brak wczytania języka | poprawione |

## 5. Tylko wpisy zaksięgowane przez bank

Import zapisywał jako linię także wpisy, których bank jeszcze nie zaksięgował. Regułę R7 trybu `reconcile` (`tryb-uzgadniaj.md` §7) stosuje teraz też import: status czyta wspólna klasa `core/class/Reconcile/EntryStatus.php`, wydzielona z `CamtParser` bez zmiany zachowania; wiersz CSV rozpoznaje `CsvRow::isNotBooked()`.

### 5.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-16 | wpis CAMT o statusie innym niż `BOOK` (tekst `Sts` w .04, `Sts/Cd` albo `Sts/Prtry` w .08) nie jest zapisywany; podgląd i import podają liczbę i numery | `ImportOnlyBookedEntriesTest`, `EntryStatusTest` |
| PI-17 | wpis bez `Sts` albo z pustym jest importowany jak dotąd | oba testy |
| PI-18 | wiersz CSV z „vorgemerkt” w kolumnie `Info` jest pomijany z komunikatem, także gdy nie ma dnia księgowania; bez tej kolumny jak dotąd | `ImportOnlyBookedEntriesTest`, także wiersz bez kolumny |
| PI-19 | kontrola po imporcie nie oczekuje pominiętych wpisów; sumy `TxsSummry` wyciągu z takimi wpisami są „nie do sprawdzenia” | `EntryStatusTest::test_the_summary_…`, `ImportOnlyBookedEntriesTest` |
| PI-20 | ten sam wpis w późniejszym wyciągu jako `BOOK` jest zapisywany raz | `::test_the_entry_is_imported_once_it_is_booked` |

Red (przed poprawką, 4 z 4 czerwone): .04, .08 i CSV zapisywały niezaksięgowane wpisy jako linie.

### 5.2 Decyzje

- **PI-m: każdy podany status inny niż `BOOK` znaczy „niezaksięgowany”**, także `FUTR` i kod własny banku, jak w R7. `Sts` bez czytelnej treści (niezgodny ze schematem) liczy się jak brak statusu. Pominięcie jest widoczne, więc nieznany kod nie znika po cichu.
- **PI-n: linie zapisane wcześniej zostają, ale są nazwane.** Przy ponownym wczytaniu pliku komunikat podaje numer linii, która już stoi za niezaksięgowanym wpisem (`noteNotBooked()`); samo `llx_bank` nie przechowuje statusu, więc bez pliku nie da się ich znaleźć. Gdy bank księguje taki wpis z innym dniem lub kwotą, teksty `changed` i `conflict` wymieniają też tę przyczynę, żeby operacja nie została wpisana drugi raz.
- **PI-o: sumy `TxsSummry` nie są przeliczane.** Plik nie mówi, czy bank wliczył do nich wpisy niezaksięgowane; porównanie dawałoby fałszywą niezgodność albo fałszywą zgodność.

### 5.3 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 915 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 184 zielone; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat i wynik `CamtParser` nietknięte. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 5 niskich, 2 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI4-1 | średnie | dawne linie z wpisów niezaksięgowanych w większości przypadków nie były nigdzie pokazane | poprawione: komunikat podaje numer linii, także w podglądzie i dla CSV; test |
| G2PI4-2 | średnie | teksty `changed` i `conflict` mogły skłonić do drugiego wpisania takiej operacji | poprawione: wymieniają tę przyczynę |
| G2PI4-3…4 | niskie | dwa teksty strony podawały nieprawdziwą przyczynę | poprawione |
| G2PI4-5 | niskie | README bez statusu i kolumny `Info` | poprawione |
| G2PI4-6 | niskie | testy słabsze niż opis (brak kolumny, ponowny import, dokładne wyniki kontroli) | poprawione |
| G2PI4-7 | niskie | nieaktualne komentarze | poprawione |
| G2PI4-8 | info | `Sts` bez czytelnej treści | bez zmiany, opisane w PI-m |
| G2PI4-9 | info | rada dla wpisów tylko informacyjnych | poprawione |

## 6. Teksty, kodowanie, dzień i opłaty

### 6.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-21 | tekst dłuższy niż kolumna jest cięty między znakami; każdy tekst, który dało się zapisać wcześniej, i jego klucz są bez zmian | `EntryPlanLongTextTest` (porównanie z dawnym cięciem dla znaków 1-, 2-, 3- i 4-bajtowych wokół granicy), `ImportTextsAndDaysTest` |
| PI-22 | plik CSV w UTF-8 jest czytany jako UTF-8 niezależnie od wyboru; plik, który nim nie jest, przy wyborze UTF-8 to błąd pliku | `CsvRowTest`, `ImportTextsAndDaysTest` |
| PI-23 | wiersz zapisany dawniej z tekstem źle odczytanym (także powtórzony w pliku, z drugiego kodowania eksportu, z dawnym cięciem) nie dostaje drugiej linii; razem ze źle odczytaną kwotą (§2) jest nazwany (`misread`) | `::test_a_row_imported_garbled_before_…`, `::test_a_garbled_row_with_a_misread_amount_…`, `::test_a_row_stored_with_its_text_cut_…`, `EntryRecognitionTest` |
| PI-24 | wpis z referencją ma dzień zapisany przez bank w każdej strefie serwera; linia zapisana dawniej z dniem serwera jest rozpoznana | `::test_the_day_of_an_entry_with_a_reference_…` |
| PI-25 | wpis bez referencji (także z zastępczym „0”, z którego klucz nie powstaje) zachowuje dzień serwera i klucz | `::test_the_day_of_an_entry_without_a_reference_…`, `::test_a_placeholder_reference_…` |
| PI-26 | opłaty w kilku walutach, w kilku blokach, ze zwrotem albo niewliczone w kwotę (`ChrgInclInd` = `false`) nie są dzielone, wpis z referencją zostaje cały (zastępcze „0”: §9.3) | `FeeSplitterTest::test_extract_splits_only_charges_that_are_one_cost` |

Red (przed poprawką): długi tekst odrzucony przez bazę, UTF-8 zapisany jako „MÃ¼ller”, plik ISO bez błędu, inny dzień w 3 z 4 stref, cztery złe podziały opłat.

### 6.2 Decyzje

- **PI-p: `former_keys` zamiast ostrzeżenia.** Dawny klucz wiersza da się policzyć z pliku (każde kodowanie z wyboru, każda dawna kwota, dawne cięcie), więc druga linia jest wykluczona bez zmiany klucza.
- **PI-q: dzień wpisu bez referencji zostaje taki jak dotąd**, bo wchodzi do klucza; zmiana dałaby drugą linię. Wymaga osobnej zgody.
- **PI-r: bez `mbstring`.** Ścieżka importu nie używa tego rozszerzenia; niepełny znak na końcu usuwa wyrażenie regularne.
- **PI-s: wpis z opłatą niejednoznaczną albo niewliczoną zostaje cały.** Zapisana kwota jest zawsze pełną kwotą wpisu, więc brak podziału nie zmienia salda.

## 7. Rachunek i kontrole wyciągu

### 7.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-27 | podgląd ostrzega, gdy wpisy są z innego rachunku albo w innej walucie niż wybrany rachunek (CAMT i CSV); nic nie blokuje, komunikat nie cytuje numeru | `StatementAccountTest`, `ImportChecksTest` |
| PI-28 | wpis zaimportowany z innym, nakładającym się wyciągiem albo uzgodniony potem w Dolibarrze nie jest „brakiem” w kontroli; wpis niezaimportowany (konflikt) nadal nim jest, także gdy z wyciągu nie ma żadnej linii | `ImportChecksTest` |
| PI-29 | import mówi, ilu wyciągów nie da się sprawdzić pod kątem ciągłości | `::test_a_statement_that_cannot_be_checked_…` |
| PI-30 | do rachunku zamkniętego w Dolibarrze nic nie jest zapisywane | `::test_nothing_is_imported_into_a_closed_account` |

Red (przed poprawką): brak ostrzeżeń, „mismatch” przy nakładających się wyciągach, zapis na zamknięty rachunek.

### 7.2 Decyzje

- **PI-t: ta sama reguła co w trybie `reconcile` (`AccountMatch`), ale jako ostrzeżenie.** Dolibarr często nie ma IBAN, a zapis numeru bywa różny; blokada zatrzymałaby poprawne pliki. Gdy numeru nie da się porównać, decyduje sama waluta, bez osobnego komunikatu.
- **PI-u: kontrola czyta linie wyciągu i linie rozpoznane jako jego wpisy** (`duplicate`). Linie `changed` i `conflict` nie wchodzą, bo zamieniłyby prawdziwy brak w fałszywą zgodność.
- **PI-w: ten sam wpis w dwóch `Stmt` jednego pliku** jest „powtórzony”, więc kontrola drugiego wyciągu pokazuje brak. Uznanie powtórzeń za zgodne ukryłoby prawdziwe drugie operacje.
- **PI-v: stan „zamknięty” należy do `importRefusal()`**, więc działa we wszystkich trzech miejscach blokady (`tryb-uzgadniaj.md` §4.2); tryb `reconcile` go nie czyta.

### 7.3 Kontrole i bramki przyrostu 5

Kontrole: `vendor/bin/phpunit` 950 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 214 zielonych; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu danych, które dało się zapisać, i schemat bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 1 wysokie, 4 średnie, 8 niskich, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI5-1 | wysokie | wiersz powtórzony w pliku, zapisany dawniej z popsutym tekstem, dostawał drugą linię | poprawione, testy |
| G2PI5-2 | średnie | zmieniony klucz przy referencji zastępczej „0” | poprawione: jedna reguła `ImportKey::isReference()`, test |
| G2PI5-3 | średnie | kontrola „zaliczona”, gdy z wyciągu nie ma żadnej linii | poprawione: reguła zera linii usunięta, test |
| G2PI5-4 | średnie | data zastępcza (1900, niemożliwa godzina) przestała być błędem | poprawione, test |
| G2PI5-5 | średnie | rada przy uszkodzonym pliku UTF-8 prowadziła do popsutych tekstów | poprawiony komunikat |
| G2PI5-6 | niskie | opłaty w układzie .02 (kierunek w `Chrgs`, kilka bloków) | poprawione, test |
| G2PI5-7 | niskie | dawny popsuty wiersz a eksport w drugim kodowaniu | poprawione, test |
| G2PI5-8 | niskie | fałszywe ostrzeżenie dla IBAN kraju spoza tabeli | poprawione, test |
| G2PI5-9 | niskie | dzień zależny od `MAIN_TZUSERINPUTKEY` | poprawione dla wpisów z referencją |
| G2PI5-10 | niskie | brakujące testy PI-23 | dopisane |
| G2PI5-11 | niskie | ten sam wpis w dwóch wyciągach jednego pliku | bez zmiany, PI-w |
| G2PI5-12 | niskie | nazwa w CSV nie była cięta | poprawione, klucz z pełnej nazwy jak dotąd, test |
| G2PI5-13…16 | niskie, info | komentarze, zbędny plan, nieudany odczyt pliku, stała rdzenia | poprawione |
| G2PI5-17 | info | opłata z `ChrgInclInd` = `false` jest dzielona jak wliczona | poprawione osobno 2026-12-25: `Amt` jej nie zawiera, więc wpis zostaje cały; kwota i klucz wpisu bez zmian; test Red. Wpis z referencją zastępczą „0” jest dzielony jak dotąd, bo jego klucz powstaje z kwoty linii głównej (z tego samego powodu przełączenie podziału opłat daje mu inny klucz: poprawione w §10). Linie już podzielone zostają, ponowny import je rozpoznaje |

## 8. Znane linie rachunku czytane raz

`import_key` i `num_chq` w `llx_bank` nie mają indeksu, więc pytanie „czy ta pozycja już jest?” czytało wszystkie linie rachunku przy każdej pozycji pliku. Zgoda właściciela: `AGENTS.md`, 2026-12-25.

`ImportedEntries` czyta klucze i numery linii rachunku raz, porcjami po `rowid`, a przed każdą odpowiedzią doczytuje tylko linie o wyższym `rowid`. Same linie, na które wskazuje klucz, czyta za każdym razem po `rowid`. Odczyty pod blokadą rachunku (zapis pozycji) mają osobny obiekt niż odczyty bez niej (podgląd, wpis niezaksięgowany).

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-31 | praca bazy nie rośnie jak pozycje × linie: podgląd, import i ponowny import 40 pozycji przy 10 000 linii (pełna porcja odczytu) czytają mniej niż pięć razy liczbę linii | `ImportReadsLinesOnceTest::test_the_work_does_not_grow_…` (przed poprawką przy 3000 linii 266 729 odczytanych wierszy) |
| PI-32 | linia zapisana przez inny import, usunięta albo ze zmienioną kwotą lub dniem między pozycjami liczy się dla następnej | `::test_lines_written_changed_or_deleted_…` |
| PI-33 | import nie polega na odczytach bez blokady (podgląd, wpis niezaksięgowany): te mogą pominąć linię jeszcze niezatwierdzoną | `::test_the_import_finds_a_line_that_…` |
| PI-34 | dwa równoczesne importy zapisują każdą pozycję raz; błąd bazy przy sprawdzaniu nie jest odpowiedzią „nie ma” | `ConcurrentImportTest`, w tym `::test_a_known_entry_whose_line_cannot_be_read_…` |

Pomiar (5000 pozycji, 50 000 linii na rachunku, harness 24.0.4, MariaDB 11.4):

| Przebieg | Przed | Po |
| --- | --- | --- |
| podgląd | 105,5 s | 5,2 s |
| import | 156,4 s | 15,2 s |
| ponowny import | 140,6 s | 9,3 s |
| pamięć PHP (szczyt) | 26 MB | 39 MB |

Decyzje:

- **PI-x: bez nowej blokady.** Zostaje blokada wiersza rachunku i osobna transakcja na pozycję (§3): przerwany import zostawia kompletne pozycje, a inne pisanie na rachunku czeka najwyżej na jedną. Linie importów powstają tylko pod tą blokadą, więc przy odczytach wyłącznie pod nią każda linia innego importu jest zatwierdzona i ma `rowid` wyższy niż przeczytane wcześniej. Blokada nazwana (`GET_LOCK`) i transakcje porcjami są zbędne; pierwsza nie istnieje w PostgreSQL, drugie wycofywałyby poprawne pozycje razem z błędną.
- **PI-y: ręczna zmiana w trakcie importu**, której przebieg nie zauważy do swojego końca (dawniej liczyła się od następnej pozycji):
  - linia wpisana ręcznie w transakcji zatwierdzonej później niż linia o wyższym `rowid` albo numer dopisany do linii już przeczytanej: linia bez klucza importu i tak nie zatrzymuje zapisu, zmienia się tylko komunikat;
  - linia importu przeniesiona w tym czasie z innego rachunku na ten: jej pozycja zostanie zapisana. Wymaga przeniesienia linii w ciągu kilku sekund importu tej samej pozycji.
- **PI-z: pamięć** rośnie z liczbą linii rachunku. Zmierzono 50 000 linii (39 MB); większych rachunków nie mierzono.

### 8.1 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 982 testy (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 241 zielonych; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): schemat, klucz importu, zapisywane dane i `EntryRecognition` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 5 niskich, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI6-1 | średnie | odczyt bez blokady przy wpisie niezaksięgowanym mógł przeskoczyć linię równoczesnego importu (podwójny zapis) | poprawione: osobny obiekt, test Red |
| G2PI6-2 | średnie | test PI-33 nie dowodził rozdzielenia podglądu i importu | nowy test, Red przy wspólnym obiekcie |
| G2PI6-3, 4 | niskie | nieścisłe zdania o zmianach ręcznych | poprawione, PI-32, PI-y |
| G2PI6-5 | niskie | brak testu awarii odczytu znanej linii | dopisany |
| G2PI6-6 | niskie | druga porcja odczytu bez testu | test PI-31 ma pełną porcję linii |
| G2PI6-7 | niskie | linie testu zostawały w bazie harnessu | usuwane po teście |
| G2PI6-8 | info | pamięć przy bardzo dużych rachunkach | dwie porcje naraz usunięte, PI-z |
| G2PI6-9 | info | jedna referencja na bardzo wielu liniach: bez przyspieszenia | bez zmiany, powtórzone `rowid` usunięte |
| G2PI6-10 | info | kontrola po imporcie pyta raz na wyciąg | bez zmiany |

## 9. Inny kontrahent pod tą samą referencją, zwrot opłaty

Zlecenie sesji głównej po niezależnym przeglądzie `a81f02e`, w granicach zgody właściciela z 2026-12-24. Fałszywy stan „nie do sprawdzenia” w trybie `reconcile` z tego samego zlecenia: `tryb-uzgadniaj.md` §40.

### 9.1 Kryteria

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-35 | wpis z referencją, kwotą i dniem zapisanej linii, w której stoi nazwa innego kontrahenta, nie jest zapisywany i nie znika: podgląd i import podają dzień, kwotę, referencję i nazwę z pliku oraz numer i nazwę linii | `ImportRecognizesEntriesTest::test_a_transaction_with_another_party_…`, `EntryRecognitionTest` |
| PI-36 | w jednym pliku taki wpis nie jest nazwany powtórzeniem „tych samych danych” | `::test_another_party_in_the_same_file_…`, `EntryRecognitionTest` |
| PI-36a | w pliku .08, gdzie nazwa stoi w `Pty/Nm`, to samo w obrębie jednego pliku, a od §11 także w osobnym; ponowny import nie daje uwagi | `::test_another_party_in_a_file_of_version_08_is_named`, `EntryRecognitionTest` |
| PI-37 | nazwa ucięta, bez znaków usuwanych przy zapisie (`BankLineText`), inna tylko wielkością liter, odstępami lub znakami przestankowymi albo brakująca nie daje uwagi | `::test_a_line_renamed_by_hand_…`, `::test_a_name_with_markup_…`, `EntryRecognitionTest` (`names()`) |
| PI-38 | operacja wpisana ręcznie z tym samym numerem i swoim kontrahentem kończy uwagę | `::test_a_transaction_with_another_party_…` |
| PI-39 | zwrot opłaty (`CdtDbtInd` = `CRDT`) zostawia wpis cały niezależnie od zapisu domyślnej przestrzeni nazw (`xmlns="…"`, `xmlns='…'`, odstępy przy `=`) | `::test_a_refunded_charge_…`, `FeeSplitterTest::test_a_refund_is_recognized_…` |
| PI-40 | plik zapisany przez `v0.0.18` z podziałem opłat (zwrot, kilka bloków, kilka walut, opłata niewliczona; z referencją i z zastępczym „0”) po aktualizacji daje same pominięcia | `UpgradeTest` z `tests/fixtures/upgrade/camt053_charges.xml` |

PI-40 sprawdza `tests/harness/upgrade.sh`, który uruchamia się ręcznie; w CI klucza „0” pilnuje `FeeSplitterTest`.

Red (przed poprawką): wpis innego kontrahenta z osobnego pliku „już zaimportowane” bez uwagi, w tym samym pliku „te same dane”; zwrot przy `xmlns='…'` zapisany jako −998 i −2 zamiast −1000; `upgrade.sh v0.0.18` na kodzie `a81f02e`: 2 wpisy zapisane drugi raz.

### 9.2 Inny kontrahent

- **PI-aa (decyzja sesji głównej, do wglądu właściciela): uwaga zamiast zapisu.** Klucz wpisu z referencją powstaje z samej referencji, więc druga linia wymagałaby zmiany jego znaczenia (poza zgodą). Osoba dostaje dane obu operacji i wpisuje brakującą ręcznie.
- **PI-ab: porównanie nazw myli się w stronę ciszy.** Liczą się tylko litery i cyfry, bez wielkości liter. Jedna nazwa może być początkiem drugiej: na granicy słowa zawsze, w środku słowa od 27 znaków, bo tyle ma najkrótsze pole, w którym banki tną nazwy (DTAUS). Dwie różne operacje do „Muster” i „Muster AG” pozostają więc „już zaimportowane”.
- **PI-ad: najpierw najlepiej pasująca linia.** Wpis bierze linię z tą samą nazwą przed uciętą, a uciętą przed linią bez nazwy; inaczej linia bez nazwy trafiała do niewłaściwego wpisu, a właściwy dostawał fałszywą uwagę.
- **Linia ręczna z inną pisownią nazwy daje uwagę** („Müller” zamiast „Mueller”), bo jej pominięcie bez śladu byłoby gorsze. Teksty `changed`, `conflict` i `other_party` proszą więc o nazwę jak w pliku; pusta też wystarcza.
- **PI-ac: linia o zmienionej ręcznie nazwie daje uwagę przy każdym ponownym imporcie**, jak zmieniona kwota (PI-j). Tekst mówi, że wtedy nie ma nic do zrobienia.
- Linia innego kontrahenta nie jest zajęta przez wpis i nie wchodzi do kontroli po imporcie (jak PI-u), więc kontrola pokazuje brak. Nie pokaże go, gdy niezapisane wpisy znoszą się do zera (zapłata i zwrot pod tą samą referencją): kontrola zna tylko sumę pod referencją. Uwaga jest zawsze. Przy wpisie niezaksięgowanym (PI-n) nie jest wymieniana.
- Teksty uwag cytują nazwy z pliku jako zwykły tekst; strona koduje je raz (w postaci, w jakiej zapisuje je import; test strony z `&` i znacznikiem).

### 9.3 Opłaty i pliki już zapisane

Zmiana podziału nie może zmienić klucza wpisu, który już jest zapisany:

- **Wpis z referencją:** klucz nie zależy od podziału, a rozpoznanie porównuje kwotę netto linii razem z jej linią opłaty. Dawne −998 i −2 to −1000, więc ponowny import daje „już zaimportowane”.
- **Wpis z zastępczym „0”:** klucz powstaje z kwoty linii głównej, więc wpis jest dzielony dokładnie tak jak w `v0.0.18`, także przy zwrocie, kilku blokach i kilku walutach. Dotyczy to opłat zapisanych zgodnie ze schematem. Dotąd (od przyrostu 5, niewydane) takie wpisy zostawały całe i po aktualizacji byłyby zapisane drugi raz; PI-26 dotyczy odtąd tylko wpisów z referencją. Linię zapisaną w całości przez wersję niewydaną rozpoznaje `former_keys`. Skutek: przy „0” zwrot nadal jest dzielony na −998 i −2; suma jest poprawna, podział nie. Poprawienie tego wymaga zmiany klucza.

### 9.4 Znane ograniczenie: numeracja wyciągów od 1 co rok (tryb `import`)

Tabela `llx_bankimport_statement` przechowuje salda pod kluczem rachunek, waluta i numer wyciągu, bez daty. Gdy bank co rok numeruje od 1, wyciąg nowego roku zastępuje wiersz o tym samym numerze z poprzedniego, a sprawdzenie po numerze łączy wyciągi z różnych lat: import ostrzega o brakującym wyciągu, choć żadnego nie brakuje. Zapisane linie są poprawne. Poprawka wymaga daty w tabeli, czyli zmiany schematu (poza zgodą). Tryb `reconcile` sprawdza po okresie i tego problemu nie ma (`odbior-ebics.md` §23).

### 9.5 Kontrole i bramki

Kontrole na scalonym drzewie (`7aeba2c` i ta zmiana): `vendor/bin/phpunit` 1103 testy (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 284 zielone, w tym równoczesne importy i strony; `upgrade.sh` z `v0.0.18` i `7aeba2c` zielony; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat, zapisywane dane i kontrakt `read-1` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt, przed scaleniem z `7aeba2c`): 0 krytycznych, 1 wysokie, 3 średnie, 5 niskich, 2 informacyjne. Poprawki po bramce sprawdziła sesja testami Red.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI7-1 | wysokie | nazwa kontrahenta w wersji .08 nie była czytana do rozpoznania | poprawione w obrębie pliku (`EntryText::partyOf()`), testy; zapisywana nazwa: przyrost 9, §11 |
| G2PI7-2 | średnie | linia wpisana ręcznie z inną pisownią nazwy daje uwagę, a teksty nie mówiły o nazwie | teksty i dziennik zmian proszą o nazwę jak w pliku, §9.2 |
| G2PI7-3 | średnie | linia bez nazwy trafiała do niewłaściwego wpisu, właściwy dostawał fałszywą uwagę | poprawione, PI-ad, testy |
| G2PI7-4 | średnie | wpis z zastępczym „0” przy zmianie ustawienia podziału opłat | poprawione w przyroście 8, §10 |
| G2PI7-5 | niskie | próg ucięcia liczony bez znaków przestankowych | poprawione, test |
| G2PI7-6 | niskie | „tak jak w `v0.0.18`” za mocne dla opłat niezgodnych ze schematem | brak waluty w pierwszym rekordzie poprawiony, zdanie w §9.3 zawężone |
| G2PI7-7 | niskie | nieścisłe komentarze `FeeSplitter` | poprawione |
| G2PI7-8 | niskie | przy wpisie niezaksięgowanym linia o innej nazwie nie jest wymieniana | zostaje: tekst radzi usunąć linię, a ta może należeć do innej operacji |
| G2PI7-9 | niskie | nieaktualne zdanie o walucie w „Znanych brakach” | poprawione |
| G2PI7-10 | info | `upgrade.sh` nie działa w CI | opisane przy PI-40 |
| G2PI7-11 | info | rdzeń drukuje nazwę i numer linii bez kodowania | rozwiązane osobno (`obrona-stron.md` §6) |

Przy scaleniu: porównanie nazw stosuje `BankLineText::name()`, bo „A<B” jest zapisywane jako „AB”; test Red `::test_a_name_with_markup_…`.

## 10. Referencja zastępcza „0” i zmiana podziału opłat

Zlecenie sesji głównej z 2026-12-25 (zgłoszenie G2PI7-4), w granicach zgody właściciela z 2026-12-24.

Klucz wpisu z zastępczym „0” powstaje z kwoty linii głównej, więc z podziałem opłat jest inny niż bez niego. Wpis zapisany z podziałem i wczytany ponownie bez podziału nie był rozpoznawany i dostawał drugą linię; tak samo działało `v0.0.18`, tam w obu kierunkach.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-41 | wpis z „0” jest rozpoznany przy każdym ustawieniu podziału, w obu kierunkach, w podglądzie i imporcie, także powtórzony w pliku; rozpoznanie przez klucz drugiego ustawienia daje uwagę (od §13, przedtem ciche „już zaimportowane”); inny wpis tego samego dnia i kwoty jest zapisywany | `ImportRecognizesEntriesTest::test_an_entry_with_a_placeholder_reference_…`, `ImportReadsLinesOnceTest::test_a_fee_line_in_the_next_portion_…` |
| PI-42 | cały wpis 198,00 i wpis 200,00 z opłatą 2,00 o tych samych danych mają wspólny klucz, ale nie są uznawane za siebie przy żadnym ustawieniu: błąd z numerami linii, bez drugiego zapisu i bez cichego pominięcia | `::test_an_entry_with_the_key_of_another_ones_main_line_…`, `EntryRecognitionTest::test_an_entry_with_a_placeholder_reference_…` |
| PI-43 | plik zapisany przez `v0.0.18` z podziałem opłat daje po aktualizacji same pominięcia także bez podziału | `UpgradeTest` (`upgrade.sh`) |

- **PI-ae: plan zna klucze obu ustawień** (`former_keys`) i wie, które należą do linii głównej z oddzieloną opłatą (`split_keys`). Klucz importu i zapisywane dane są bez zmian. Wpisy z prawdziwą referencją i CSV idą dotychczasową drogą; bez referencji od §13 liczy się też linia opłaty (PI-54).
- **PI-af: o rozpoznaniu decyduje linia opłaty zapisana tuż po linii głównej.** Wszystkie linie opłat wpisów z „0” mają ten sam klucz, więc sam klucz nie wskazuje pary. Pod kluczem podzielonym suma obu linii musi dać kwotę wpisu, pod kluczem całym nie może być opłaty. Co nie pasuje, jest nazwane (`misread`).
- **Skutki, zawsze widoczne, nigdy drugi zapis:** błąd daje też zmieniona albo usunięta linia opłaty, osierocona opłata za linią całego wpisu (od §13 także wpisu camt bez referencji) i linie przeplecione dwoma równoczesnymi importami `v0.0.18` (bez blokady). Gdy zapisany jest tylko jeden z dwóch wpisów o wspólnym kluczu, drugi może dostać błąd albo uwagę zależnie od kolejności w pliku. Linię wpisaną ręcznie dla wpisu z „0” import rozpoznaje od §13 po dniu, kwocie i nazwie i tylko o niej mówi.
- Tekst `misread` podaje też numer linii opłaty i każe usuwać obie, żeby po poprawieniu nie została sama opłata.

Red (przed poprawką): 3 testy integracyjne; `upgrade.sh v0.0.18` z drugim ustawieniem podziału: 3 z 7 wpisów zapisane drugi raz. Po bramce 2: 10 przypadków jednostkowych i 3 testy integracyjne.

### 10.1 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 1114 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 289 zielonych; `upgrade.sh` z `v0.0.18` i `76ea6d6` zielony; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat i zapisywane dane bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 3 średnie, 6 niskich, 3 informacyjne. Poprawki po bramce sprawdziła sesja testami Red.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI8-1 | średnie | bieżący klucz decydował sam, bez linii opłaty: możliwy drugi zapis i ciche pominięcie wpisów o wspólnym kluczu | poprawione: jedna reguła `judgePlaceholder()` dla wszystkich kluczy, testy |
| G2PI8-2 | średnie | rada w tekście `misread` zostawiała samą linię opłaty | poprawione: numer obu linii, test |
| G2PI8-3 | średnie | osierocona opłata za linią całego wpisu daje `misread` | zostaje, widoczne i opisane wyżej; tekst wskazuje osieroconą linię |
| G2PI8-4 | niskie | wynik zależny od kolejności wpisów | zostaje, opisane wyżej |
| G2PI8-5, 6 | niskie | kontrola po imporcie gubiła opłatę z innego wyciągu, test tego nie widział | poprawione, test z innym wyciągiem |
| G2PI8-7, 8 | niskie | niepełny tekst, nieścisłe komentarze i odsyłacz | poprawione |
| G2PI8-9 | niskie | brak testu podglądu i granicy porcji | dopisane |
| G2PI8-10…12 | info | koszt przy wielu opłatach, zbędne plany, długie wiersze | poprawione |

## 11. Nazwa kontrahenta z plików camt .08

Zgoda właściciela z 2026-12-25 (`AGENTS.md`): nowe linie z referencją banku dostają właściwą nazwę kontrahenta także z plików w wersji .08.

W wersji .08 nazwa stoi o poziom głębiej (`Dbtr|Cdtr/Pty/Nm`). Import jej tam nie czytał i zapisywał nazwę zlecającego (`InitgPty`), a bez niej pustą. Z takiej linii nie da się poznać innego kontrahenta, więc druga operacja z tą samą referencją, kwotą i dniem w osobnym pliku była nadal „już zaimportowana” bez uwagi.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-44 | nowa linia wpisu z referencją ma nazwę kontrahenta z `Pty/Nm`, w podglądzie i imporcie tę samą, bez znaków usuwanych przy zapisie i bez znaku uciętego w połowie | `EntryPlanTest::test_the_other_party_of_version_08_…`, `ImportRecognizesEntriesTest::test_another_party_in_a_file_of_version_08_…`, `::test_a_name_with_markup_…` |
| PI-45 | operacja innego kontrahenta z osobnego pliku .08 daje uwagę | `::test_another_party_in_a_file_of_version_08_…` |
| PI-46 | bez referencji i z „0” nazwa i klucz importu są bez zmian | `::test_the_name_of_an_entry_without_a_reference_stays`, `EntryPlanTest` |
| PI-47 | plik .08 zapisany przez dawną wersję (zlecający albo pusta nazwa) daje same pominięcia, bez uwag i bez zmiany linii | `::test_a_line_with_the_name_of_an_earlier_version_…`, `UpgradeTest` z `camt053_parties_v08.xml` (`upgrade.sh`) |

- **PI-ag: nazwa podmieniana poza kluczem.** `EntryPlan::withParty()` zmienia tylko nazwę zapisywaną przy wpisie z referencją; klucz takiego wpisu powstaje z samej referencji. Bez referencji nazwa jest częścią klucza, więc zostaje dawna: inaczej ponowny import dopisałby wpis drugi raz.
- **PI-ah: linia z dawną nazwą nie mówi nic o kontrahencie.** Rozpoznanie zna obie nazwy (`party`, `former_owner`); zgodność z dawną znaczy „nieznany”, nie „inny”.
- **PI-aj: kilku kontrahentów w jednym wpisie** (paczka): linia ma nazwę pierwszego, jak dotąd w wersji .04.
- **Znane ograniczenia:** dla linii zapisanej przez dawną wersję z pliku .08 innego kontrahenta z osobnego pliku nie da się poznać. To samo dotyczy nowej linii, gdy jej kontrahent jest zlecającym drugiej operacji: dawniej była tam uwaga, bo w linii stał zlecający pierwszej. Z samej linii nie widać, która wersja ją zapisała, więc to cena PI-47.
- **Znane ograniczenie, wpisy .08 bez referencji albo z „0”:** linia nie przechowuje kontrahenta z `Pty/Nm` (PI-46), a klucz go nie zawiera. Dwie operacje różniące się tylko nim import rozróżnia w jednym pliku (§13); z osobnych plików druga jest „już zaimportowana” bez uwagi. Zapis innej nazwy w takich liniach wykracza poza zgodę właściciela.
- Gdy bank poda tę samą operację raz z kontrahentem, a raz tylko ze zlecającym, ponowny import może dać uwagę „inny kontrahent”. Nic nie jest wtedy zapisywane.
- Ta zmiana nie dotyczy trybu `reconcile` ani kontraktu `read-1`; nazwę poprawiono tam osobno (`tryb-uzgadniaj.md` §41).

Red (przed poprawką): 3 przypadki `EntryPlanTest` i 2 testy integracyjne (zapisana nazwa zlecającego zamiast kontrahenta). PI-46 i PI-47 pilnują stanu dotychczasowego; bez `former_owner` test PI-47 ze zlecającym jest czerwony.

Kontrole i bramki wspólnie z §12: §12.1.

## 12. Kontrola po imporcie i referencja zastępcza „0”

Zlecenie sesji głównej z 2026-12-25, w granicach zgody właściciela z 2026-12-24. Zmienia się tylko odczyt i porównanie po imporcie, nie zapis.

Dolibarr nie zapisuje numeru „0” (`Account::addline()` bierze go za pusty), a kontrola szukała wpisu o tym numerze. Po poprawnym imporcie zgłaszała więc brakujący wpis, a przy podziale opłat także złą liczbę, bo linię opłaty liczyła osobno.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-48 | po poprawnym imporcie wpisów z „0”, z podziałem opłat i bez, także rozpoznanych w innym wyciągu, kontrola nie zgłasza niczego | `ImportChecksTest::test_entries_with_a_placeholder_reference_…`, `ImportRecognizesEntriesTest::test_an_entry_with_a_placeholder_reference_…` |
| PI-49 | niezapisany wpis z „0” (drugi z dwóch równych; linia bez swojej opłaty) kontrola nadal zgłasza | `ImportChecksTest::test_entries_with_a_placeholder_reference_…` |
| PI-50 | brak płatności i jej zwrotu, które razem dają zero, jest zgłaszany także bez podsumowania banku | `StatementSummaryVerifyTest::test_missing_unaddressable_entries_…` |

- **PI-ai: „0” to brak referencji także w kontroli** (`ImportKey::isReference()`, ta sama reguła co klucz importu). Wpisy z „0” są sprawdzane jak wpisy bez referencji: sumą wszystkich i sumą wpływów, a jeśli plik ma podsumowanie banku (`TxsSummry`), także liczbą i sumami całego wyciągu. Kontrola nie powie więc, którego z nich brakuje.
- Linia opłaty wpisu z „0” jest doliczana do linii tuż przed nią, jak w §10. Gdy ktoś usunął jej linię główną, trafia do innego wpisu: kontrola zgłasza niezgodną sumę, ale może wskazać wpływy zamiast wypływów (`ImportChecksTest::test_a_fee_line_left_alone_is_reported`).
- Odstępy wokół referencji w pliku nie liczą się, bo import też je usuwa (`StatementSummaryParseTest::test_a_placeholder_is_no_reference_…`).

Red (przed poprawką): 1 test jednostkowy i 3 integracyjne; po bramce 2 jeden jednostkowy (PI-50).

### 12.1 Kontrole i bramki (przyrosty 9 i 10)

Kontrole: `vendor/bin/phpunit` 1128 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 295 zielonych; `upgrade.sh` z `v0.0.18` i `4f7a261` zielony; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat, zapisane linie, tryb `reconcile` i kontrakt `read-1` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt, oba przyrosty razem): 0 krytycznych, wysokich i średnich, 6 niskich, 4 informacyjne. Poprawki po bramce sprawdziła sesja testami.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI9-1 | niskie | brakujące wpisy „0”, które znoszą się do zera, nie były zgłaszane w pliku bez `TxsSummry` | poprawione, PI-50, test Red |
| G2PI9-2 | niskie | osierocona linia opłaty doliczana do cudzej linii | zostaje: alarm nie ginie (test), wskazuje tylko inną stronę; reguła „poprzednia linia rachunku” daje to samo (sprawdzone) |
| G2PI9-3 | niskie | inny kontrahent przemilczany, gdy kontrahent z linii jest zlecającym drugiej operacji | zostaje, cena PI-47; opisane w §11 i w dzienniku zmian, przypadek testu |
| G2PI9-4 | niskie | paczka dostaje nazwę pierwszego kontrahenta, bez decyzji i testu | PI-aj, dwa przypadki testu |
| G2PI9-5, 6 | niskie | README i dziennik zmian bez „0”, nieaktualne komentarze | poprawione |
| G2PI9-7 | info | uwaga, gdy bank raz podaje kontrahenta, a raz tylko zlecającego | opisane w §11 |
| G2PI9-8 | info | referencja, z której po usunięciu znaków zostaje „0”, z podziałem opłat: zła liczba w kontroli | bez zmiany, przypadek skrajny |
| G2PI9-9 | info | drugi z dwóch równych wpisów wpisany ręcznie nadal brakuje w kontroli | wcześniejsze, bez zmiany |
| G2PI9-10 | info | brak testu nazwy linii opłaty | dopisany |

## 13. Wpisy bez referencji i z „0”: bez drugiego zapisu i bez ciszy

Zlecenie sesji głównej z 2026-12-25 po niezależnym przeglądzie `43a871b` (0 krytycznych, 0 wysokich, 3 średnie, 4 niskie, 2 informacyjne), w granicach zgody właściciela z 2026-12-24. Klucz importu, zapisywane dane i schemat bez zmian.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-51 | dwa wpisy z „0” o tej samej kwocie netto i różnych opłatach nie są zapisywane drugi raz przy żadnym ustawieniu podziału i żadnej kolejności w pliku; na pustym rachunku z podziałem zapisane są oba | `RepeatedImportsTest::test_a_line_that_may_be_of_two_entries_…`, `::test_a_line_known_only_by_the_other_setting_…` |
| PI-52 | wpis z „0” rozpoznany tylko przez klucz drugiego ustawienia daje uwagę z dniem, kwotą i numerem linii, bez zapisu; wszystkie takie wpisy są w jednym komunikacie | `::test_a_line_known_only_by_the_other_setting_…`, `ImportRecognizesEntriesTest::test_entries_known_only_by_the_other_fee_setting_…` |
| PI-53 | bez referencji albo z „0” wpis pliku .08 różniący się od wcześniejszego tylko kontrahentem jest nazwany z danymi obu, nie „te same dane” | `::test_another_party_without_a_reference_…` (oba testy) |
| PI-54 | wpis camt bez referencji nie zajmuje linii głównej, za którą stoi jej opłata; CSV bez zmian | `RepeatedImportsTest::test_an_entry_without_a_reference_…`, dla CSV `ImportRecognizesEntriesTest::test_a_csv_row_before_a_fee_line_…` |
| PI-55 | linia wpisana ręcznie dla wpisu z „0” (dzień, kwota, nazwa) daje uwagę zamiast drugiej linii; kontrola po imporcie ją liczy | `RepeatedImportsTest::test_a_transaction_entered_by_hand_…`, `ImportRecognizesEntriesTest::test_an_entry_with_a_placeholder_reference_entered_by_hand_…` |
| PI-56 | gdy kilka wpisów wyciągu ma jedną referencję, liczba i sumy kierunków są „nie do sprawdzenia”; saldo netto i kwota pod referencją nadal sprawdzane. Ginie tylko porównanie tych trzech liczb banku z plikiem; dawniej alarmowały wtedy zawsze | `StatementSummaryVerifyTest::test_a_reference_of_several_entries_…`, `ImportChecksTest::test_a_reversal_entered_by_hand_…` |
| PI-57 | uwaga o innym kontrahencie podaje nazwę zapisaną w linii; linia, która pasuje tylko do zlecającego, zostaje dla późniejszego wpisu z dokładnie tą nazwą | `RepeatedImportsTest::test_a_line_is_left_to_the_later_entry_…`, `ImportRecognizesEntriesTest::test_the_name_on_the_line_…` |
| PI-58 | podgląd `misread` wymienia też linię opłaty z tego samego pliku | `ImportRecognizesEntriesTest::test_the_preview_names_the_fee_line_…` |
| PI-59 | losowe ciągi importów podobnych wpisów przy dowolnym ustawieniu i kolejności, z wpisami ręcznymi: ponowny import nic nie dopisuje, nic nie znika bez komunikatu, podgląd mówi to samo co import, a na pustym rachunku niezapisany jest tylko wpis z kluczem wcześniejszego | `RepeatedImportsTest::test_nothing_is_stored_twice_…` (4000 ciągów ze stałym ziarnem) |

- **PI-ak: kolejność rozpoznania wpisu z „0”.** Najpierw linia podzielona dokładnie na tę kwotę i opłatę, bo nie może być innego wpisu. Potem linia całego wpisu, ale tylko bez podziału. Przy podziale linia całego wpisu nie jest zajmowana, bo może należeć do wpisu bez opłaty: wystarcza, żeby nic nie zapisać, i daje uwagę. Wyjątkiem jest linia, którą z innego wpisu zapisał ten sam plik: przed nią żadnej nie było, więc wpis jest nowy.
- **PI-al (decyzja sesji głównej, do wglądu właściciela): dopasowanie przez drugie ustawienie to uwaga, nie cisza.** Po zmianie ustawienia ponowny import pliku z „0” pokazuje jeden komunikat z listą wpisów. Wpisów z prawdziwą referencją to nie dotyczy.
- **PI-am: linia ręczna nie jest zajmowana.** Nic nie mówi, któremu z podobnych wpisów odpowiada, więc uwagę dostaje każdy z nich. Zapis jednego z nich obok linii ręcznej byłby drugim zapisem. Liczy się nazwa kontrahenta, a potem ta, którą pokazuje podgląd, bo osoba ją przepisuje: dla .08 zlecający albo, gdy plik go nie podaje, brak nazwy (od §14). Linia bez nazwy pasuje więc tylko do wpisu, który podgląd pokazuje bez nazwy; dla wszystkich innych zostaje bez znaczenia i nie zasypuje uwagami. Bez żadnej referencji i w CSV linia ręczna nadal nie jest rozpoznawana, a import dopisuje operację obok niej.
- **PI-an: w pliku porównywani są kontrahenci z pliku**, nie nazwy zapisywane przez dawną wersję; te liczą się tylko przy liniach rachunku.
- **PI-ao: przebieg wstępny.** Podgląd i import planują wpisy XML dwa razy: raz, by poznać nazwy późniejszych wpisów, raz do rozpoznania. Na 5000 wpisów to około 0,2 s i 2 MB (pomiar: podgląd 0,8 s, import 4,5 s). CSV tego nie potrzebuje.

Red (przed poprawką): 9 testów jednostkowych `RepeatedImportsTest`, 1 `StatementSummaryVerifyTest`, 9 przypadków integracyjnych. Test losowy znalazł w trakcie pracy dalsze układy drugiego zapisu (linia całego wpisu albo ręczna zajęta przez podobny wpis); z nich wynikają PI-ak i PI-am. Po bramce 2: 2 testy jednostkowe, rozszerzony test losowy i 6 przypadków integracyjnych. Poza zestawem, na kodzie po bramce: 240 000 ciągów z czterema innymi ziarnami bez błędu.

### 13.1 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 1141 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 304 zielone, w tym równoczesne importy i strony; `upgrade.sh` z `v0.0.18` i `6054b85` zielony; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): klucz importu, schemat, zapisywane dane, tryb `reconcile` i kontrakt `read-1` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 krytycznych, 0 wysokich, 1 średnie, 7 niskich, 2 informacyjne. Poprawki po bramce sprawdziła sesja testami Red i mutacjami.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI11-1 | średnie | pusty rachunek, podział włączony, plik z wpisem bez opłaty i drugim o tej samej kwocie netto z opłatą: drugi niezapisany, z nieprawdziwą uwagą | poprawione, PI-ak, testy i warunek w teście losowym |
| G2PI11-2 | niskie | linia ręczna z własnym numerem dawała fałszywą niezgodność kontroli | poprawione, test |
| G2PI11-3 | niskie | wiersz CSV przed osieroconą opłatą dostawał `misread` | poprawione, test |
| G2PI11-4 | niskie | status podglądu dla innego kontrahenta bez referencji nieprawdziwy | osobny status |
| G2PI11-5 | niskie | `other_party` przed `misread` wskazywał linię o innej kwocie | poprawione, test |
| G2PI11-6 | niskie | uwaga o wpisie niezaksięgowanym radziła usunąć linię, która może być cudza | poprawione, test |
| G2PI11-7 | niskie | pominięcie trzech liczb traci więcej, niż musi | zostaje, opisane przy PI-56 |
| G2PI11-8 | niskie | dziennik zmian obiecywał rozpoznanie linii ręcznej także bez „0” | poprawione |
| G2PI11-9 | info | nieaktualne zdania w dokumentach | poprawione |
| G2PI11-10 | info | podgląd `misread` powtarzał ten sam tekst | osobny tekst dla linii opłaty |

## 14. Uzupełnienie §13: linie ręczne i kilka wyciągów w pliku

Zlecenie sesji głównej z 2026-12-25 po ponownym niezależnym przeglądzie `1bcc803` (0 krytycznych, wysokich i średnich, 4 niskie), w granicach zgody właściciela z 2026-12-24. Klucz importu, zapisywane dane i schemat bez zmian.

| Id | Kryterium | Dowód |
| --- | --- | --- |
| PI-60 | wpis .08 z „0”, który podgląd pokazuje bez nazwy, nie jest dopisywany obok linii ręcznej bez nazwy; linia bez nazwy nie daje uwagi przy wpisie, który podgląd pokazuje z nazwą | `RepeatedImportsTest::test_a_transaction_entered_by_hand_…` |
| PI-61 | kilka wpisów z „0” wpisanych ręcznie dostaje w uwadze każdy swoją linię, a kontrola nie zgłasza braku | `RepeatedImportsTest::test_a_transaction_entered_by_hand_…`, `ImportChecksTest::test_two_entries_entered_by_hand_…` |
| PI-62 | uwagi `other_setting` i `by_hand` mówią, że kontrola po imporcie uznaje wskazaną linię za ten wpis, więc osoba ma ją porównać | teksty EN i DE |
| PI-63 | linia, która odpowiada tylko wpisowi z innego wyciągu tego samego pliku, liczy się w tamtym wyciągu, a nie w obu; gdy ten sam wpis jest w obu wyciągach, liczy się w każdym, a podwójnie zapisana operacja nadal daje alarm | `ImportChecksTest::test_two_statements_of_a_file_…`, `::test_an_entry_repeated_in_another_statement_…` |

- **PI-ap: wskazanie to nie zajęcie.** Kolejny wpis dostaje w uwadze następną niewskazaną linię, najpierw z nazwą kontrahenta i bez numeru, bo numer może być referencją późniejszego wpisu. Gdy linii jest mniej niż wpisów, następne wpisy wskazują pierwszą z nich; w jednym wyciągu kontrola zgłasza wtedy brak.
- **PI-aq: o tym, czy linia liczy się w wyciągu, decydują dane wpisów**, a nie to, który wpis ją zajął (`EntryRecognition::data()`).

Znane ograniczenia: gdy jedna linia ręczna jest wskazana dla podobnych wpisów z dwóch wyciągów pliku, liczy się w obu i brak drugiej operacji mówi tylko uwaga. Gdy linie mają różne nazwy (kontrahent i zlecający), wybór w kolejności pliku może jedną pominąć i kontrola zgłosi brak, choć obie są na rachunku. Dwa wyciągi o tym samym `Id` z różnymi wpisami dają przy pierwszym imporcie fałszywą niezgodność, jak dotychczas; ponowny import pokazuje je poprawnie.

Red (przed poprawką): 1 test jednostkowy i 2 integracyjne; po bramce 2: 1 i 1.

### 14.1 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 1141 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 307 zielone, w tym równoczesne importy i strony; `upgrade.sh` z `v0.0.18` i `1bcc803` zielony; `php -l` na PHP 8.0 czysto; 120 000 losowych ciągów importów z dwoma innymi ziarnami bez błędu. Bramka 1 (sesja): klucz importu, schemat, zapisywane dane, tryb `reconcile` i kontrakt `read-1` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 krytycznych, 0 wysokich, 1 średnie, 5 niskich, 2 informacyjne. Poprawki po bramce sprawdziła sesja testami Red i mutacjami.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2PI12-1 | średnie | wpis powtórzony w drugim wyciągu pliku dawał w nim fałszywy brak | poprawione, PI-63, PI-aq, test |
| G2PI12-2 | niskie | jedna linia ręczna dla wpisów z dwóch wyciągów liczy się w obu | zostaje, znane ograniczenie |
| G2PI12-3 | niskie | operacja zapisana dwa razy przestała dawać alarm, gdy wyciągi w pliku się nakładają | poprawione razem z G2PI12-1, test |
| G2PI12-4 | niskie | linia z numerem banku wskazana dla wpisu z „0”, który stoi w pliku przed jej właściwym wpisem | poprawione, test; różne nazwy linii jako znane ograniczenie |
| G2PI12-5 | niskie | uwaga mówiła o tej samej nazwie także przy linii bez nazwy | poprawione |
| G2PI12-6 | niskie | długie zapytanie i powtarzane scalanie przy wielu wyciągach | poprawione, wybór przy odczycie wierszy |
| G2PI12-7 | info | dwa wyciągi o tym samym `Id` przy pierwszym imporcie | znane ograniczenie, jak dotychczas |
| G2PI12-8 | info | „kontrola nic nie zgłosi” nie zawsze prawda | tekst mówi, że kontrola liczy linię jako ten wpis |
