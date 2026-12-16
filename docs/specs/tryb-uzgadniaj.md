---
execution_tier: deep
---

# Tryb „uzgadniaj” (reconcile-only)

- **Status: [do potwierdzenia]**. Specyfikacja napisana 2026-12-16 w trybie bez nadzoru; czeka na zatwierdzenie właściciela. Implementacja nie zaczyna się przed zatwierdzeniem, z wyjątkiem D3 część 1 (czysta logika, §12), jeśli właściciel potwierdzi decyzje oznaczone tam jako wiążące dla interfejsów.
- Pakiety: D2 (ta specyfikacja), D3 (implementacja: część 1 czysta logika, część 2 baza i ekrany), D4 (odbiór na kopii), D0a (prywatność, §14).
- Podstawa: ustalenia architektury v1 (recenzja R2): dla każdego rachunku jest jeden wykonawca zapisu; BankImport w trybie „uzgadniaj” przechowuje dowód, pary, braki po obu stronach, konflikty i historię decyzji, a nie tworzy płatności, linii bankowych ani dekretów. Dotychczasowy import zostaje jako osobny tryb, wybierany dla rachunku i blokowany po stronie serwera.
- Wszystkie przykłady w tym dokumencie są fikcyjne.

## 1. Przypadek użycia

Księgowa prowadzi rachunek bankowy w Dolibarrze ręcznie (płatności faktur, opłaty, przelewy własne wprowadza człowiek albo inny moduł będący jedynym wykonawcą zapisu). Raz w okresie wczytuje wyciąg camt.053 (opcjonalnie awiza camt.054) i dostaje:

1. wynik kontroli samego wyciągu (salda, liczności, sumy, ciągłość),
2. listę par „wpis z wyciągu ↔ linia Dolibarra”,
3. braki po obu stronach (jest w banku, nie ma w Dolibarrze; jest w Dolibarrze, nie ma w banku),
4. konflikty i niejednoznaczności, których moduł nie rozstrzyga sam,
5. pozycje w drodze na koniec okresu.

Braki uzupełnia człowiek w Dolibarrze, zwykłymi ekranami. Po ponownym przeliczeniu uzupełnione linie parują się same. Zgodny wyciąg użytkownik potwierdza natywnym uzgodnieniem Dolibarra (§10).

## 2. Zakres i rzeczy poza zakresem

W zakresie: wybór trybu dla rachunku i blokada serwerowa (§4), model warstw (§5), kontrole wyciągu (§6), reguły parowania (§7), konflikty silnych identyfikatorów (§7.4), uzgodnienie w obie strony i pozycje w drodze (§8), nadpłata, paczki i camt.054 (§9), potwierdzenie w natywnym ekranie (§10), propozycja schematu rejestru (§11), interfejsy czystej logiki (§12), kryteria akceptacji (§13), opis D0a (§14), testy odbiorcze R2-B1 do R2-B4 (§15).

Poza zakresem (v1):

- **tworzenie, zmiana lub usuwanie płatności, linii bankowych, powiązań `bank_url`, dekretów i flag uzgodnienia** (§3);
- propozycje księgowań, kategoryzacja, dopasowanie do faktur bez istniejącej linii bankowej;
- profil CSV w trybie „uzgadniaj” (tylko camt.053 i camt.054);
- kursy i rachunki, na których waluta wpisu różni się od waluty rachunku (wpis jest wykluczany z parowania i pokazywany osobno);
- automatyczne parowanie N:1 i 1:N (tylko decyzja ręczna, §7.6);
- zapis partiami; wymaga osobnej decyzji architektonicznej.

## 3. Zakaz zapisu finansowego (niezmiennik)

W trybie „uzgadniaj” moduł **nie wykonuje żadnego `INSERT`, `UPDATE` ani `DELETE` na tabelach spoza własnego prefiksu `llx_bankimport_`** i nie wywołuje żadnej metody rdzenia, która to robi. W szczególności nie wywołuje:

- `Account::addline()` (`compta/bank/class/account.class.php:627`), przez którą pisze dzisiejszy import (`core/class/BankImport.class.php`, `writePlan()`, wiersz 824);
- `AccountLine::insert()`, `update()`, `delete()`, `update_conciliation()` (`account.class.php:2359, 2552, 2432, 2610`);
- klas płatności (`Paiement`, `PaiementFourn`, `PaymentVarious`), `Account::add_url_line()` ani klas księgi (`BookKeeping`);
- `BankImport::updateImportKey()` (`BankImport.class.php:1081`), bo to `UPDATE llx_bank`.

Tabel Dolibarra tryb używa wyłącznie do odczytu (`SELECT`). Własne zapisy to: archiwum dowodu (plik w katalogu dokumentów modułu) oraz tabele rejestru z §11.

Dzisiejszy stan, od którego odchodzimy: `processFile()` zawsze kończy się `writePlan()` (`BankImport.class.php:224, 756, 1003`), a po imporcie `persistStatementBalances()` zapisuje salda do `llx_bankimport_statement` (wiersz 661). Nie ma rozróżnienia trybów.

## 4. Wybór trybu dla rachunku i blokada po stronie serwera

### 4.1 Tryby

| Tryb | Znaczenie | Dozwolone akcje |
| --- | --- | --- |
| `unset` | rachunek bez wyboru | żadna; ekran prosi administratora o wybór |
| `import` | dotychczasowe zachowanie 0.0.18 | podgląd i zapis linii (`writePlan`) |
| `reconcile` | ta specyfikacja | wczytanie dowodu, parowanie, decyzje; nigdy `writePlan` |

- Tryb jest atrybutem pary (podmiot, rachunek). Ustawia go użytkownik z uprawnieniem administratora modułu na stronie ustawień (`admin/setup.php`), z tokenem CSRF.
- Tryb `reconcile` można wybrać tylko dla rachunku, który Dolibarr pozwala uzgadniać: `Account::canBeConciliated()` (`account.class.php:482`; rachunek z `rappro = 1`, nie kasa, chyba że ustawiono `BANK_CAN_RECONCILIATE_CASHACCOUNT`).
- **[do potwierdzenia] Rachunek bez wyboru ma tryb `unset` i nie pozwala ani importować, ani uzgadniać.** Powód: blokada ma działać domyślnie (fail-closed); ciche „domyślnie import” zostawiłoby czynną ścieżkę zapisu na rachunku, który właściciel chce tylko uzgadniać, czyli dokładnie ryzyko podwójnego zapisu z R2. Odrzucona alternatywa: domyślny `import` dla zgodności wstecznej (wygodniejszy przy aktualizacji z 0.0.18, ale niebezpieczny). Skutek dla aktualizacji: po podniesieniu wersji administrator musi raz wybrać tryb dla każdego używanego rachunku; trafia do dziennika zmian.
- Zmiana `import → reconcile` i `unset → cokolwiek`: dozwolona zawsze. Zmiana `reconcile → import`: **otwarte pytanie P2** (§16); do decyzji zablokowana.
- Każda zmiana trybu zostawia ślad (kto, kiedy, z jakiego na jaki) w rejestrze (§11).

### 4.2 Blokada

Blokada jest sprawdzana po stronie serwera, z bazy, przy każdym żądaniu. Pola formularza (ukryte `accountid`, `action`) nie są źródłem prawdy; dziś `import.php` przenosi `accountid` w polu ukrytym między podglądem a zatwierdzeniem (`import.php:368`).

Trzy punkty, wszystkie obowiązkowe:

1. **`BankImport::writePlan()`** (jedyne miejsce wywołania `addline`): pierwsza instrukcja pyta `AccountModePolicy::allowsWrite($mode)` i przy odmowie zwraca błąd bez otwierania transakcji. To jest właściwa blokada; dwa pozostałe punkty tylko skracają drogę.
2. **`BankImport::processFile()`**: odmowa przed parsowaniem pliku, komunikat z pliku językowego.
3. **`import.php`, akcje `upload` i `commit`**: dla rachunku nie w trybie `import` nie buduje podglądu importu i nie przyjmuje `commit`.

Kod trybu „uzgadniaj” jest osobną klasą klejącą (`ReconcileService`, D3 część 2) w osobnym pliku wejściowym (`reconcile.php`), która nie zależy od `Account::addline` ani od `writePlan`. Sprawdza to test kontraktowy (UZG-03).

Błąd odczytu trybu (awaria zapytania) oznacza odmowę obu akcji.

Podmiot: dziś `accountExists()` nie filtruje po podmiocie (`BankImport.class.php:207`, zapytanie bez `entity`). Tryb „uzgadniaj” czyta rachunek wyłącznie z filtrem `entity IN (getEntity('bank_account'))`, tak jak rdzeń (`bankentries_list.php:613`).

### 4.3 Uprawnienia

- Odczyt wyniku uzgodnienia i rejestrowanie decyzji: nowe uprawnienie `bankimport` / `reconcile`.
- Zmiana trybu rachunku: administrator.
- Natywne potwierdzenie uzgodnienia: uprawnienie rdzenia `banque` / `consolidate` (`bankentries_list.php:257`); moduł go nie nadaje ani nie omija.

Nowe uprawnienie zmienia deskryptor (`core/modules/modBankImport.class.php:52`), a numer uprawnienia zależy od numeru modułu, o którym rozstrzyga pakiet D0b: **otwarte pytanie P5**.

### 4.4 Styk z innymi modułami (kontrakt K1)

Inny moduł, który sam wczytuje camt (moduł kasowy), musi móc zapytać, czy rachunek jest w trybie `reconcile`, i wtedy nie importować. BankImport udostępni do tego jedną metodę tylko do odczytu (zwraca tryb dla rachunku). Szczegóły, w tym dostarczanie referencji RF faktur jako silnych identyfikatorów linii (§7.4), opisuje kontrakt K1 poza tym repozytorium.

## 5. Model warstw: dowód, wyciąg, wpis, szczegół, decyzja

| Warstwa | Źródło w camt | Tożsamość | Co wolno zmienić |
| --- | --- | --- | --- |
| **Dowód** | cały plik, bajt w bajt | SHA-256 treści | nic; plik i wiersz są niezmienne |
| **Wyciąg** | `Stmt` (camt.053) albo `Ntfctn` (camt.054) | dowód + `Id` + `ElctrncSeqNb` + waluta | nic |
| **Wpis** | `Ntry` | `EntryIdentity` (§12.4) | nic |
| **Szczegół** | `NtryDtls/TxDtls` | tożsamość wpisu + pozycja szczegółu albo jego `AcctSvcrRef` | nic |
| **Decyzja** | człowiek (albo przyjęcie propozycji silnika przez człowieka) | kolejny numer w historii | tylko dopisanie nowej decyzji; starej się nie edytuje |

Zasady:

- Cztery pierwsze warstwy opisują to, co przysłał bank, i są tylko dopisywane. Ponowne wczytanie tego samego pliku (ten sam SHA-256) nie tworzy nowych wierszy. Wczytanie innego pliku z tym samym wpisem (nakładające się eksporty) dopina wpis do istniejącej tożsamości i zapisuje drugi dowód jako dodatkowe źródło.
- Warstwa decyzji jest jedynym miejscem, w którym zapisuje się związek z Dolibarrem (identyfikatory `llx_bank.rowid`). Decyzja przechowuje migawkę linii, na której się opiera (kwota, data operacji), żeby wykryć późniejszą zmianę linii (§7.5).
- Para wyliczona przez silnik jest **propozycją**. Dopiero decyzja człowieka (pojedynczo albo zbiorczo „przyjmij wszystkie jednoznaczne”) czyni ją przypisaniem. Przypisanie nie jest jeszcze uzgodnieniem w sensie Dolibarra; tym jest dopiero natywne potwierdzenie (§10).
- Dzisiejszy kod spłaszcza szczegóły: `EntryPlan::planXmlEntry()` skleja teksty wszystkich `TxDtls` w jedną etykietę (`core/class/EntryPlan.php:86-116`), a `RemittanceRef::parse()` czyta tylko pierwszy `TxDtls` (`core/class/RemittanceRef.php:52-56`). Tryb „uzgadniaj” zachowuje każdy szczegół osobno.

## 6. Kontrole wyciągu

Kontrole dotyczą samego pliku, zanim cokolwiek porówna się z Dolibarrem. Wszystkie kwoty w jednostkach minimalnych (centymach), porównanie dokładne, bez tolerancji (§12.1).

| Kod | Kontrola | Kiedy `skipped` |
| --- | --- | --- |
| `balance_equation` | OPBD + suma wpisów `BOOK` ze znakiem = CLBD | camt.054; brak OPBD albo CLBD |
| `entry_count` | liczba `Ntry` = `TxsSummry/TtlNtries/NbOfNtries` | brak bloku |
| `credit_count`, `credit_sum` | liczba i suma uznań = `TtlCdtNtries` | brak bloku |
| `debit_count`, `debit_sum` | liczba i suma obciążeń = `TtlDbtNtries` | brak bloku |
| `net_entry` | suma uznań minus suma obciążeń = `TtlNetNtry` (ze znakiem z `CdtDbtInd`) | brak bloku albo pola |
| `detail_sum` | dla każdego wpisu ze szczegółami: suma kwot `TxDtls` = kwota `Ntry` | szczegół bez kwoty albo w innej walucie |
| `batch_count` | `NtryDtls/Btch/NbOfTxs` = liczba `TxDtls` | brak `Btch` albo brak szczegółów (szczegóły mogą przyjść w camt.054) |
| `entry_currency` | waluta wpisu = waluta rachunku z pliku | nigdy |
| `entry_status` | wpisy inne niż `BOOK` wyliczone osobno | nigdy (wynik `ok`, gdy ich brak) |
| `duplicate_reference` | `AcctSvcrRef` na poziomie wpisu nie powtarza się w wyciągu | wpisy bez referencji pomijane |
| `account_match` | IBAN i waluta rachunku z pliku = rachunek Dolibarra | wykonuje klej (D3 część 2); IBAN porównywany w pamięci, niezapisywany |
| `continuity` | CLBD wyciągu N = OPBD wyciągu N+1, osobno dla każdej waluty | camt.054; jeden wyciąg |

- Uznania i obciążenia liczy się osobno; nie ma kontroli „liczba uznań + liczba obciążeń = liczba wpisów” (ta sama decyzja co AGG-8 w `StatementSummary::verify()`, `core/class/StatementSummary.php:412`).
- `balance_equation`, `detail_sum`, `entry_currency` albo `account_match` ze statusem `mismatch` **blokują parowanie tego wyciągu**: wynik pokazuje kontrolę, a nie pary. Pozostałe niezgodności są ostrzeżeniami widocznymi w wyniku. [do potwierdzenia: powód — pary liczone na wyciągu, który sam się nie sumuje, wyglądałyby wiarygodniej, niż są; odrzucona alternatywa — parować zawsze i tylko ostrzegać.]
- `continuity` używa istniejącego `StatementContinuity::check()` (`core/class/StatementContinuity.php:57`) bez zmian; nowy kod nie liczy łańcucha sald drugi raz.
- Rekord wyniku ma ten sam kształt co rekord `StatementSummary::verify()` (`check`, `stmt`, `status` z wartości `ok`, `mismatch`, `skipped`, `ref`, `expected`, `actual`, `detail`), żeby jeden widok mógł pokazać oba.

## 7. Parowanie

### 7.1 Strony

- **Strona banku:** wpisy (`Ntry`) i szczegóły (`TxDtls`) z wyciągów camt.053 danego rachunku, które przeszły kontrole blokujące.
- **Strona Dolibarra:** linie `llx_bank` rachunku (`fk_account`), niezależnie od tego, kto je utworzył, z datą operacji w oknie okresu poszerzonym o okno dat (§7.2 R6) i margines pozycji w drodze (§8). Podmiot wynika z rachunku: `llx_bank` nie ma kolumny `entity`, ma ją `llx_bank_account` (`install/mysql/tables/llx_bank.sql`, `llx_bank_account.sql:32`).

### 7.2 Warunki konieczne pary

Para (pozycja banku, linia Dolibarra) jest **kandydatem** tylko wtedy, gdy spełnia wszystkie warunki:

| Nr | Warunek | Uwagi |
| --- | --- | --- |
| R1 | ten sam podmiot | rachunek linii należy do podmiotu, dla którego wczytano dowód |
| R2 | ten sam rachunek | rachunek z pliku przeszedł `account_match` |
| R3 | ta sama waluta | waluta wpisu = waluta rachunku z pliku = `llx_bank_account.currency_code` |
| R4 | ten sam znak | uznanie (`CRDT`) dodatnie, obciążenie (`DBIT`) ujemne; kwota zerowa nigdy nie tworzy pary |
| R5 | ta sama kwota | dokładnie, w jednostkach minimalnych; żadnej tolerancji i żadnych kwot „zbliżonych” |
| R6 | okno dat | `dateo` linii w przedziale [data księgowania − `daysBefore`, data księgowania + `daysAfter`], w dniach kalendarzowych |
| R7 | status `BOOK` | wpis o innym statusie (`PDNG`, `INFO`, `FUTR`) nie jest parowany i trafia na listę „niezaksięgowane” |

Okno dat to konfiguracja modułu (dla instalacji, z możliwością nadpisania dla rachunku), nie liczba w kodzie. **[do potwierdzenia] Wartości domyślne `daysBefore = 5`, `daysAfter = 5`, zapisane jako nazwane stałe domyślne.** Powód: człowiek wpisuje płatność zwykle z datą dokumentu albo zlecenia, bank księguje do kilku dni później, a weekend ze świętem daje do pięciu dni. Odrzucona alternatywa: okno zerowe (za dużo fałszywych braków) albo szerokie, np. 30 dni (cykliczne opłaty o tej samej kwocie stają się niejednoznaczne). Dane próby na prawdziwym miesiącu mogą tę wartość zmienić.

Porównywana jest data księgowania banku (`BookgDt`) z `dateo` linii. Data waluty nie bierze udziału w parowaniu.

### 7.3 Kiedy kandydat staje się propozycją pary

| Nr | Warunek |
| --- | --- |
| R8 | **jednoznaczność w obie strony:** pozycja banku ma dokładnie jednego kandydata i ta linia jest kandydatem dokładnie jednej pozycji banku |
| R9 | **brak konkurencyjnego przypisania:** ani pozycja banku, ani linia nie mają obowiązującej decyzji wiążącej je z kimś innym |

- Kilku kandydatów po którejkolwiek stronie daje grupę **niejednoznaczną**: wszystkie pozycje i linie grupy zostają otwarte, nikt nie jest wybierany „pierwszy z brzegu”, kolejność w pliku ani identyfikator wiersza nie rozstrzygają.
- Silny identyfikator (§7.4) może rozstrzygnąć niejednoznaczność: jeśli w grupie dokładnie jedna para ma zgodny silny identyfikator, a żadna inna pozycja grupy go nie nosi, ta para staje się propozycją (podstawa `strong_id`), a reszta grupy jest liczona od nowa bez niej.
- Propozycja ma podstawę: `strong_id` (zgodny silny identyfikator i R1–R7) albo `attributes` (tylko R1–R9).
- Obowiązująca decyzja dla tej samej pary jest zwracana jako para ze stanem `confirmed`; ponowne przeliczenie niczego nie zmienia (idempotencja).

### 7.4 Silne identyfikatory i ich konflikty

Silne identyfikatory, w kolejności pierwszeństwa:

1. `AcctSvcrRef` (referencja banku; na poziomie wpisu albo szczegółu),
2. referencja strukturalna wierzyciela: RF (ISO 11649, typ `SCOR`) albo QR (typ `QRR`), z `RmtInf/Strd/CdtrRefInf/Ref`,
3. `EndToEndId`.

Normalizacja przed porównaniem: usunięcie białych znaków, wielkie litery. Wartości zastępcze (`NOTPROVIDED` i puste) nie są identyfikatorami; lista wartości zastępczych to nazwana stała.

Po stronie Dolibarra silne identyfikatory linii dostarcza klej (D3 część 2): referencje RF faktur powiązanych z linią przez `llx_bank_url` (według kontraktu K1), ewentualnie wiersz `llx_bankimport_line_ref` linii zaimportowanej wcześniej w trybie `import`. Silnik dostaje je jako dane wejściowe i nie wie, skąd pochodzą. **Otwarte pytanie P4:** czy `num_chq` linii wolno traktować jako `AcctSvcrRef` (dziś tryb `import` zapisuje tam referencję banku, `EntryPlan.php:180`, ale człowiek wpisuje tam cokolwiek); do decyzji: nie.

**Silny identyfikator nigdy nie uchyla warunków R1–R7.** Zgodność identyfikatora przy niezgodności atrybutu jest konfliktem, nie parą:

| Typ konfliktu | Sytuacja | Skutek |
| --- | --- | --- |
| `strong_id_attribute_mismatch` | identyfikator zgodny, a różni się kwota, znak, waluta albo rachunek | brak pary; obie strony otwarte; wynik podaje, który atrybut i o ile (przy kwocie różnica w jednostkach minimalnych) |
| `strong_id_date_outside_window` | identyfikator i R1–R5 zgodne, data poza oknem R6 | brak pary; człowiek może przyjąć parę decyzją ręczną |
| `strong_id_duplicate_bank` | ten sam identyfikator na dwóch różnych pozycjach banku tego rachunku | żadna z nich nie paruje się przez identyfikator ani przez atrybuty; obie otwarte |
| `strong_id_duplicate_ledger` | ten sam identyfikator na dwóch liniach Dolibarra | jak wyżej, po stronie Dolibarra |
| `strong_id_contradiction` | kandydat po atrybutach, ale obie strony mają niepusty identyfikator tego samego rodzaju o różnych wartościach | para wykluczona z kandydatów; jeśli była jedynym kandydatem, pozycje trafiają do braków z tym oznaczeniem |
| `stale_assignment` | obowiązująca decyzja wskazuje linię, której kwota albo data różni się od migawki, albo linii już nie ma | decyzja przestaje obowiązywać w wyniku; obie strony otwarte; w rejestrze dopisywane jest unieważnienie (D3 część 2) |

Ten sam wpis w dwóch nakładających się eksportach nie jest duplikatem: ma jedną tożsamość (§12.4) i dwa dowody.

Przy konflikcie i niejednoznaczności **oba dowody zostają, sprawa jest otwarta**; moduł niczego nie usuwa i niczego nie wybiera.

### 7.5 Zmiany po stronie Dolibarra

- Usunięcie linii: rdzeń wywołuje wyzwalacz `BANKACCOUNTLINE_DELETE` (`account.class.php:2446`); moduł ma już wyzwalacz na to zdarzenie (`core/triggers/interface_99_modBankImport_LineRef.class.php:32`). W D3 część 2 ten sam wyzwalacz dopisuje unieważnienie decyzji wskazującej usuniętą linię.
- Zmiana kwoty, daty, numeru wyciągu albo flagi uzgodnienia: rdzeń nie wywołuje żadnego wyzwalacza (`account.class.php` ma wywołania tylko dla `BANKACCOUNT_CREATE`, `BANKACCOUNT_MODIFY` i `BANKACCOUNTLINE_DELETE`; `line.php:266-271` zmienia wiersz bezpośrednim zapytaniem). Dlatego moduł niczego nie buforuje: każdy widok wyniku czyta linie od nowa i porównuje je z migawkami decyzji (`stale_assignment`).
- Linii uzgodnionej natywnie nie da się usunąć (`AccountLine::delete()`, `account.class.php:2436`), więc natywne potwierdzenie zamraża stronę Dolibarra.

### 7.6 Decyzje ręczne

Człowiek może zarejestrować:

| Decyzja | Warunek sprawdzany przez moduł |
| --- | --- |
| `accept` | przyjęcie propozycji silnika; propozycja musi być nadal aktualna w chwili zapisu |
| `reject` | odrzucenie propozycji; para nie jest proponowana ponownie, dopóki decyzja obowiązuje |
| `manual_pair` | jedna pozycja banku z jedną linią mimo niejednoznaczności albo daty poza oknem; R1–R5 i R9 muszą być spełnione |
| `manual_group` | jedna pozycja banku z kilkoma liniami (albo odwrotnie); R1–R4 i R9 dla każdej, a **suma kwot grupy musi być równa kwocie drugiej strony co do jednostki minimalnej** |
| `explained` | pozycja pozostaje bez pary, z obowiązkowym opisem (np. „do wyjaśnienia z bankiem”); nie znika z listy otwartych, tylko zmienia etykietę |
| `revoke` | cofnięcie wcześniejszej decyzji; historia zostaje |

Decyzja ręczna nigdy nie łączy pozycji o różnym rachunku, walucie, znaku ani o niezgodnej sumie. Wymagane uprawnienie i token CSRF; zapis tylko do rejestru.

## 8. Uzgodnienie w obie strony i pozycje w drodze

Wynik zawsze zawiera obie listy braków:

- **`missing_in_ledger`** (jest w wyciągu, nie ma w Dolibarrze): wpis `BOOK` bez pary, bez niejednoznaczności i bez konfliktu;
- **`missing_in_statement`** (jest w Dolibarrze, nie ma w wyciągu): linia z `dateo` w okresie wyciągów, bez pary.

Okres uzgodnienia to suma okresów (`FrToDt`) wczytanych wyciągów rachunku objętych przeliczeniem. Granica okresu wymaga osobnej reguły, bo operacja wpisana w Dolibarrze 30 grudnia może być zaksięgowana przez bank 3 stycznia.

- **Pozycja w drodze (`in_transit`):** linia Dolibarra bez pary, której `dateo` leży w ostatnich `transitDays` dniach okresu albo po jego końcu (w zakresie wczytanym przez klej). Nie jest liczona jako brak. `transitDays` to konfiguracja, domyślnie równa `daysAfter` z R6 (nazwana stała domyślna). [do potwierdzenia]
- Po wczytaniu następnego wyciągu przeliczenie obejmuje oba; pozycja w drodze paruje się zwykłą regułą R6 ponad granicą wyciągów albo, po upływie okna, staje się `missing_in_statement`.
- Symetrycznie: wpis z początku okresu może mieć linię z datą sprzed okresu, dlatego klej wczytuje linie z zakresu [początek − `daysAfter`, koniec + `daysBefore` + `transitDays`].
- Linia już uzgodniona natywnie (`rappro = 1`) z numerem wyciągu innego okresu, bez pary w bieżącym, nie jest ani brakiem, ani pozycją w drodze; trafia na listę informacyjną `reconciled_elsewhere`.

**Mostek sald** (dowód, że listy są kompletne) na dzień końca okresu D:

```
saldo zamknięcia wyciągu (CLBD)
  + suma linii Dolibarra bez pozycji w banku do dnia D (missing_in_statement + in_transit)
  − suma wpisów banku bez linii Dolibarra do dnia D (missing_in_ledger, niejednoznaczne, konflikty)
  = saldo rachunku w Dolibarrze na dzień D
```

Saldo Dolibarra dostarcza klej (`Account::solde(1, D)`, `account.class.php:1376`). Różnica mostka inna niż zero jest pokazywana jako osobny wiersz wyniku „różnica niewyjaśniona”; oznacza linie albo wpisy spoza wczytanego zakresu (np. brakujący wcześniejszy wyciąg, który wykryje też `continuity`).

Przykład (fikcyjny, CHF): CLBD 1 000,00; w Dolibarrze przelew wychodzący −200,00 z 30.12 jeszcze niezaksięgowany przez bank (w drodze); w wyciągu opłata −5,00 bez linii w Dolibarrze. Mostek: 1 000,00 + (−200,00) − (−5,00) = 805,00 = saldo Dolibarra.

## 9. Nadpłata, paczki, camt.054

### 9.1 Nadpłata i niedopłata

Faktura na 100,00, wpływ 120,00 (fikcyjne). Moduł nie zna faktur; widzi tylko linie bankowe.

| Stan Dolibarra | Wynik |
| --- | --- |
| linia +100,00 z referencją RF zgodną z wpisem | `strong_id_attribute_mismatch`, atrybut kwota, różnica +20,00; brak pary; obie strony otwarte |
| linia +100,00 bez silnego identyfikatora | wpis +120,00 w `missing_in_ledger`, linia +100,00 w `missing_in_statement`; moduł nie sugeruje związku |
| po korekcie przez człowieka jedna linia +120,00 | zwykła para 1:1 |
| po korekcie dwie linie +100,00 i +20,00 | silnik nie łączy ich sam; człowiek rejestruje `manual_group`, moduł sprawdza sumę 120,00 |

Moduł **nie tworzy** linii na różnicę, nie rozbija wpisu i nie zmienia płatności. Jak zaksięgować nadpłatę, rozstrzyga procedura księgowa użytkownika poza modułem. Ta sama tabela obowiązuje dla niedopłaty i dla wpływu pomniejszonego o prowizję.

### 9.2 Paczki (jeden `Ntry`, wiele `TxDtls`)

Kolejność jest stała i deterministyczna:

1. **Przebieg na poziomie wpisu:** każdy wpis `BOOK` jest parowany jako całość (kwota `Ntry`). Obsługuje przypadek, gdy paczce odpowiada jedna linia Dolibarra (np. jedna linia zbiorczej wypłaty).
2. **Przebieg na poziomie szczegółów:** tylko dla wpisów, które po kroku 1 nie mają pary, nie są w grupie niejednoznacznej ani w konflikcie, mają co najmniej dwa szczegóły i przeszły `detail_sum`. Każdy szczegół jest pozycją banku z własną kwotą i własnymi silnymi identyfikatorami; status, datę księgowania i walutę dziedziczy z wpisu. Obowiązują te same reguły R1–R9.

- Wpis jest `batch_complete`, gdy wszystkie szczegóły mają parę, i `batch_partial`, gdy część. Szczegóły bez pary są w `missing_in_ledger` na poziomie szczegółu, z odwołaniem do wpisu.
- Linia sparowana na poziomie wpisu nie może być jednocześnie parą szczegółu (R9).
- Wpis ze szczegółami, które nie przeszły `detail_sum` albo nie mają kwot, nie wchodzi do kroku 2; zostaje w `missing_in_ledger` z oznaczeniem `batch_details_unusable`.
- Wpis z jednym szczegółem jest traktowany jak wpis bez paczki: silne identyfikatory szczegółu są identyfikatorami wpisu.
- Mostek sald liczy zawsze kwotę wpisu albo jego niesparowanych szczegółów, nigdy obie.

### 9.3 camt.054

Awizo camt.054 (`BkToCstmrDbtCdtNtfctn/Ntfctn`) nie ma sald. W v1 służy **wyłącznie jako uzupełnienie szczegółów wpisu camt.053**, który sam ich nie ma (księgowanie zbiorcze).

- Dopięcie wymaga jednoznacznego trafienia: ten sam rachunek i waluta, zgodny `AcctSvcrRef` wpisu, gdy obie strony go mają (w przeciwnym razie zgodny `NtryRef`), a do tego równa kwota, znak i data księgowania wpisu oraz `detail_sum` dla dopinanych szczegółów.
- Wpis camt.054 bez jednoznacznego trafienia zostaje jako dowód „awizo niedopięte” i nie bierze udziału w parowaniu.
- Wpis camt.053, który ma własne szczegóły, nie przyjmuje szczegółów z camt.054; rozbieżność między nimi jest konfliktem `detail_source_conflict` widocznym w wyniku.
- **[do potwierdzenia] Samo camt.054, bez camt.053 za ten okres, nie jest podstawą parowania.** Powód: bez sald nie ma kontroli kompletności, a po dojściu camt.053 te same pieniądze byłyby policzone dwa razy. Odrzucona alternatywa: parowanie na samych awizach (szybszy podgląd w ciągu miesiąca).
- Klucze dopięcia trzeba potwierdzić na rzeczywistych plikach banku w próbie na danych (bez danych w repozytorium): **otwarte pytanie P3**.

### 9.4 Wersje formatu

Obsługiwane: camt.053.001.04, camt.053.001.08, camt.054.001.04, camt.054.001.08. Inna wersja albo inny komunikat to błąd `unsupported_message` z nazwą znalezionej przestrzeni nazw, bez próby odczytu. [do potwierdzenia: odrzucona alternatywa — odczyt „na ile się da”, bo cicho gubi pola.] Znane różnice, które parser musi obsłużyć: status wpisu jako tekst w `Sts` (.04) albo w `Sts/Cd` (.08; tak wyglądają fikstury w `tests/fixtures/`); `UETR` w `Refs` tylko w .08. Dzisiejszy `loadXml()` nie sprawdza wersji i wymaga `BkToCstmrStmt` (`BankImport.class.php:496, 515`), więc camt.054 jest dziś odrzucany.

## 10. Potwierdzenie uzgodnienia w standardowym ekranie Dolibarra

Co rdzeń Dolibarra 24.0.4 umożliwia bez zmian (sprawdzone w kodzie):

| Fakt | Miejsce |
| --- | --- |
| Uzgodnienie to dwie kolumny linii: `rappro` (0/1) i `num_releve` (varchar 50), plus `fk_user_rappro` | `install/mysql/tables/llx_bank.sql` |
| Ekran listy w trybie `action=reconcile`: pole numeru wyciągu, pola wyboru przy liniach nieuzgodnionych, przycisk „Uzgodnij” (`confirm_reconcile`) i „Zapisz tylko wyciąg” (`confirm_savestatement`) | `compta/bank/bankentries_list.php:940-1010, 1491, 1927` |
| Zapis wymaga uprawnienia `banque`/`consolidate` i wywołuje `AccountLine::update_conciliation()`, która ustawia `rappro`, `num_releve`, `fk_user_rappro` | `bankentries_list.php:255-274`, `account.class.php:2610-2632` |
| Wybór linii przychodzi z parametru `rowid` (tablica); pola wyboru linii obecnych w tej tablicy są zaznaczone już przy wyświetleniu | `bankentries_list.php:252, 1491, 1927` |
| `action=reconcile` jest na liście akcji GET dozwolonych bez tokenu | `main.inc.php:391` |
| Numer wyciągu: domyślnie pole przyjmuje tylko cyfry (`pattern="[0-9]+"`, wartość początkowa przez `GETPOSTINT`); przy `NW_RECEIPTNUMBERFORMAT` dowolny tekst z wartością początkową z `num_releve` | `bankentries_list.php:973-989` |
| Opcjonalna reguła formatu numeru `BANK_STATEMENT_REGEX_RULE` | `account.class.php:2618` |
| Filtry listy: rachunek, daty operacji i waluty, „uzgodnione” | `bankentries_list.php:87-99, 640` |
| Pojedyncza linia: numer wyciągu i pole „uzgodnione” na karcie linii | `compta/bank/line.php:250-271, 718-740` |
| Widok wyciągu według `num_releve`; kolejność wyciągów to porównanie tekstowe numerów | `compta/bank/releve.php:132-159, 185` |
| Konteksty hooków: `banktransactionlist`, `bankline`, `bankaccountstatement` | `bankentries_list.php:149`, `line.php:86`, `releve.php:76` |
| Uzgodnienie nie wywołuje żadnego wyzwalacza | `account.class.php` (brak `call_trigger` w `update_conciliation`), `line.php:266` |

Zachowanie modułu:

1. Dla wyciągu, w którym nie ma otwartych pozycji blokujących (patrz punkt 5), ekran wyniku pokazuje **proponowany numer wyciągu** i **odsyłacz do natywnego ekranu**: `compta/bank/bankentries_list.php?action=reconcile&id=<rachunek>&search_account=<rachunek>&search_conciliated=0` z filtrem dat okresu oraz z identyfikatorami linii z przyjętych par w parametrze `rowid`. Odsyłacz nie zawiera `confirm_reconcile` ani tokenu; niczego nie zapisuje.
2. Użytkownik w natywnym ekranie sprawdza zaznaczenie, wpisuje albo potwierdza numer wyciągu i naciska „Uzgodnij”. **Zapis `rappro` i `num_releve` wykonuje wyłącznie rdzeń, na żądanie użytkownika z uprawnieniem `banque`/`consolidate`.** Moduł nie wywołuje `update_conciliation()` i nie zmienia tych kolumn. [do potwierdzenia: powód — flaga uzgodnienia to zapis w tabeli banku, a zasada „nigdy bez właściciela” obejmuje każdą ścieżkę zapisu do niej; odrzucona alternatywa — przycisk w module wywołujący natywną metodę, patrz P1.]
3. Ograniczenia natywnego ekranu, które moduł komunikuje, a nie obchodzi: zaznaczenie działa tylko dla linii widocznych na bieżącej stronie listy, a długi parametr `rowid` może przekroczyć limit adresu. Gdy przyjętych par jest więcej niż próg (nazwana stała), odsyłacz zawiera tylko filtry, a moduł pokazuje listę linii do zaznaczenia i liczbę, którą natywny ekran powinien potwierdzić. Zachowanie odsyłacza (zaznaczenie z GET, stronicowanie, limit długości) jest **do sprawdzenia testem end-to-end w D3 część 2**; tej nocy zostało ustalone tylko czytaniem kodu.
4. **[do potwierdzenia] Proponowany numer wyciągu to rok i miesiąc końca okresu w postaci `RRRRMM`** (np. `202612`), z formatem w konfiguracji. Powód: domyślne pole rdzenia przyjmuje tylko cyfry, a rdzeń porządkuje wyciągi tekstowo. Odrzucona alternatywa: `<Stmt><Id>` z pliku (tak robi dziś tryb `import`, `BankImport.class.php:442`), który bywa nienumeryczny i nie porządkuje się chronologicznie. Jeśli ustawiono `BANK_STATEMENT_REGEX_RULE`, propozycja musi ją spełniać, inaczej moduł nie proponuje numeru i mówi dlaczego.
5. Odsyłacz jest dostępny, gdy kontrole blokujące z §6 są `ok` i nie ma otwartych konfliktów ani grup niejednoznacznych. Braki po którejkolwiek stronie nie blokują odsyłacza (użytkownik może uzgodnić to, co sparowane), ale ekran pokazuje je razem z mostkiem sald. [do potwierdzenia]
6. Moduł dowiaduje się o potwierdzeniu wyłącznie przez odczyt: przy każdym widoku wyniku czyta `rappro` i `num_releve` linii z przyjętych par i pokazuje stan „potwierdzone natywnie: n z m”. Para z linią uzgodnioną pod innym numerem wyciągu niż proponowany jest pokazywana z ostrzeżeniem, nie poprawiana.
7. Opcjonalnie (poza v1, do decyzji): hook w kontekście `banktransactionlist`, który na natywnym ekranie pokazuje informację tylko do odczytu „linie zaproponowane przez BankImport”.

## 11. Rejestr dowodów i decyzji: PROPOZYCJA schematu

**To jest propozycja do decyzji właściciela (P6). Tej nocy schemat się nie zmienia.** Każda tabela wymaga osobnego przyrostu `deep` z instalacją na jednorazowym Dolibarrze.

Stan dzisiejszy: `llx_bankimport_statement` (salda OPBD i CLBD na wyciąg, klucz unikalny rachunek + waluta + `electronic_seq_nb`; `sql/llx_bankimport_statement.sql`) i `llx_bankimport_line_ref` (klucze dopasowania 1:1 z linią, `sql/llx_bankimport_line_ref.sql`). Oryginał pliku nie jest archiwizowany; plik tymczasowy leży w `DOL_DATA_ROOT/bankimport/temp` (`import.php:83`).

| Tabela | Rola | Najważniejsze kolumny | Klucze |
| --- | --- | --- | --- |
| `llx_bankimport_account_mode` | tryb rachunku | `fk_account`, `entity`, `mode`, `fk_user_modif`, `tms` | PK `fk_account` |
| `llx_bankimport_evidence` | dowód | `rowid`, `entity`, `fk_account`, `sha256` char(64), `filesize`, `message_type`, `message_version`, `msg_id`, `storage_path`, `fk_user_creat`, `date_creation` | UK (`entity`, `sha256`) |
| `llx_bankimport_statement` (rozszerzenie istniejącej) | wyciąg albo awizo | dodatkowo: `fk_evidence`, `message_type`, `stmt_id`, `legal_seq_nb`, `date_from`, `date_to`, `check_status` | istniejący UK bez zmian |
| `llx_bankimport_entry` | wpis | `rowid`, `entity`, `fk_account`, `fk_statement`, `identity` char(64), `entry_index`, `ntry_ref`, `acct_svcr_ref`, `amount_minor` bigint, `currency`, `status`, `reversal`, `booking_date`, `value_date`, `batch_count` | UK (`fk_account`, `identity`) |
| `llx_bankimport_entry_source` | drugi i kolejny dowód tego samego wpisu | `fk_entry`, `fk_evidence`, `fk_statement` | UK (`fk_entry`, `fk_evidence`) |
| `llx_bankimport_entry_detail` | szczegół | `rowid`, `fk_entry`, `detail_index`, `fk_evidence` (źródło, np. camt.054), `amount_minor`, `currency`, `acct_svcr_ref`, `end_to_end_id`, `tx_id`, `uetr`, `structured_ref`, `structured_ref_type`, `invoice_ref_token` | UK (`fk_entry`, `detail_index`) |
| `llx_bankimport_decision` | decyzja (tylko dopisywanie) | `rowid`, `entity`, `fk_account`, `fk_entry`, `fk_entry_detail` (null dla poziomu wpisu), `decision_type`, `basis`, `note`, `fk_decision_revoked` (którą decyzję cofa), `fk_user`, `date_decision` | indeks (`fk_entry`), (`fk_account`) |
| `llx_bankimport_decision_line` | linie Dolibarra objęte decyzją | `fk_decision`, `fk_bank`, `amount_minor_snapshot`, `dateo_snapshot` | PK (`fk_decision`, `fk_bank`), indeks (`fk_bank`) |
| `llx_bankimport_mode_log` | historia zmian trybu | `fk_account`, `entity`, `mode_from`, `mode_to`, `fk_user`, `date_change` | indeks (`fk_account`) |

Uwagi do propozycji:

- **Żadna tabela nie zawiera jawnego IBAN ani nazwy kontrahenta.** Jeśli potrzebne będzie dopasowanie po rachunku kontrahenta, to tylko jako HMAC z istniejącego `IbanPseudonymizer::hash()` (`core/class/IbanPseudonymizer.php:31`).
- Kwoty w jednostkach minimalnych (bigint) z walutą. Odrzucona alternatywa: `double(24,8)` jak w istniejącej `llx_bankimport_statement`; pozostaje tam bez zmian, a konwersję robi adapter (§12.3).
- Oryginał pliku w katalogu dokumentów modułu (dziś `$this->dirs` w deskryptorze jest puste, `modBankImport.class.php:40`), pod nazwą wyprowadzoną z SHA-256, bez nazwy nadanej przez użytkownika.
- **Przeszkoda do rozstrzygnięcia przed implementacją:** `persistStatementBalances()` odświeża wiersz wyciągu przez usunięcie i ponowne wstawienie (`BankImport.class.php:676-703`), więc `rowid` wyciągu zmienia się przy każdym ponownym imporcie. Klucz obcy `fk_statement` wymaga zmiany tego zapisu na aktualizację w miejscu albo użycia klucza naturalnego. To zmiana opublikowanej tabeli: decyzja właściciela.
- `llx_bankimport_line_ref` zostaje dla trybu `import`. W trybie `reconcile` nie jest zapisywana (moduł nie tworzy linii, więc nie ma `fk_bank` do opisania); silne identyfikatory żyją przy wpisie i szczególe.
- Usuwanie danych rejestru (retencja) jest poza v1 i wymaga decyzji właściciela.

## 12. Czysta logika: interfejsy dla D3 część 1

D3 część 1 obejmuje wyłącznie klasy bez bazy, bez UI, bez zegara i bez I/O, testowane jednostkowo jak dotychczasowe (`tests/bootstrap.php`, `phpunit.xml`). Nie zmienia żadnego istniejącego pliku poza jednym wskazanym w §12.5. Przestrzeń nazw `BankImport\Reconcile`, katalog `core/class/Reconcile/` (mapowanie PSR-4 `BankImport\` → `core/class/` już to obsługuje, `composer.json`). Każdy plik ładuje zależności przez `require_once`, jak istniejące klasy, bo Dolibarr nie rejestruje autoloadera modułu (komentarz w `core/class/Amount.php` i `StatementSummary.php:5-8`). Składnia nie nowsza niż już używana w `core/class/` (PHP 8.0, np. typy unii w `ImportKey.php:51`); rozbieżność z `phpmin = 7.4` w deskryptorze rozstrzyga D0a.

Determinizm: ten sam obiekt wejściowy daje bajt w bajt ten sam wynik `toArray()`. Żadnego `time()`, `date()` bez argumentu, losowości, zmiennych globalnych, zależności od kolejności tablic asocjacyjnych. Kolejność wyników: pozycje banku według (klucz porządkowy wyciągu, `entryIndex`, `detailIndex`), linie według `id` rosnąco.

### 12.1 Pieniądze

`Money` (klasa statyczna):

- `Money::toMinor(string $decimal, string $currency): int` — zamienia zapis dziesiętny z pliku (`"120.00"`, `"5"`, `"0.5"`) na jednostki minimalne działaniami na tekście, bez typu float. Odrzuca (wyjątek `\InvalidArgumentException`) wartość ujemną, niezgodną z wzorcem cyfr z opcjonalną kropką albo z większą liczbą miejsc niż wykładnik waluty.
- `Money::exponent(string $currency): int` — wykładnik waluty: domyślnie 2, wyjątki w jednej nazwanej stałej (waluty bez groszy i z trzema miejscami).

**[do potwierdzenia] Model kanoniczny i silnik liczą na liczbach całkowitych w jednostkach minimalnych i porównują dokładnie.** Powód: suma kilkuset wpisów typu float nie jest dokładna, a kontrole wyciągu mają być „co do centyma”. Odrzucona alternatywa: float z tolerancją pół centa z `Amount::match()` (`core/class/Amount.php:28`). `Amount` zostaje bez zmian dla ścieżki importu i dla `StatementContinuity`; nowy kod nie wprowadza drugiej tolerancji. Zamiana kwot `llx_bank` (double) na jednostki minimalne jest po stronie kleju (D3 część 2), funkcjami zaokrągleń Dolibarra.

### 12.2 Parser do modelu kanonicznego

`CamtParser::parse(string $xmlContent): CamtParseResult`

- Wejście: treść pliku jako tekst (czytanie pliku należy do kleju).
- Wyjście `CamtParseResult`: `document` (`CanonicalDocument` albo `null`) i `errors` (lista kodów z kontekstem). Błąd pliku to wynik, nie wyjątek.
- Bezpieczeństwo: treść jest niezaufana. Parser odrzuca dokument z deklaracją `DOCTYPE` (`doctype_forbidden`), ładuje z `LIBXML_NONET` jak dzisiejszy `loadXml()` (`BankImport.class.php:502`), nie rozwija encji zewnętrznych, nie wypisuje treści pliku w komunikatach błędów.
- Rozpoznaje komunikat i wersję z przestrzeni nazw elementu głównego, zanim ją usunie; nieobsługiwane daje `unsupported_message`.
- Kody błędów co najmniej: `not_well_formed`, `doctype_forbidden`, `unsupported_message`, `missing_mandatory` (ze ścieżką elementu), `invalid_amount`, `invalid_date`, `invalid_indicator` (`CdtDbtInd` inny niż `CRDT` albo `DBIT`).

Model (obiekty wartości, niezmienne po utworzeniu, każdy z `toArray()`):

| Klasa | Pola |
| --- | --- |
| `CanonicalDocument` | `messageType` (`camt.053` \| `camt.054`), `version` (`04` \| `08`), `messageId`, `creationDateTime` (tekst z pliku), `statements` (lista `CanonicalStatement`) |
| `CanonicalStatement` | `statementId`, `electronicSeqNb`, `legalSeqNb`, `accountIban` (tylko w pamięci), `accountCurrency`, `dateFrom`, `dateTo` (`RRRR-MM-DD` albo `null`), `openingBalanceMinor`, `closingBalanceMinor` (`int` ze znakiem albo `null`), `summary` (`DeclaredSummary` albo `null`), `entries` (lista `CanonicalEntry`) |
| `DeclaredSummary` | `entryCount`, `creditCount`, `creditSumMinor`, `debitCount`, `debitSumMinor`, `netMinor` (każde `int` albo `null`; sumy bez znaku, `netMinor` ze znakiem) |
| `CanonicalEntry` | `entryIndex` (od 0, kolejność w pliku), `ntryRef`, `acctSvcrRef`, `amountMinor` (ze znakiem: `CRDT` dodatnie, `DBIT` ujemne), `currency`, `status` (kod z pliku), `reversal` (bool, `RvslInd`), `bookingDate`, `valueDate` (`RRRR-MM-DD`; `valueDate` może być `null`), `batchCount` (`int` albo `null`), `details` (lista `CanonicalDetail`) |
| `CanonicalDetail` | `detailIndex` (od 0), `amountMinor` (ze znakiem albo `null`, gdy szczegół nie ma kwoty), `currency`, `acctSvcrRef`, `endToEndId`, `txId`, `uetr`, `structuredRef`, `structuredRefType`, `invoiceRefToken` |

Reguły odczytu:

- Znak jak w istniejącym kodzie: `CRDT` dodatnie, `DBIT` ujemne (`StatementSummary.php:271`, `EntryPlan.php:61-64`). `RvslInd` nie zmienia znaku; jest tylko zapisywany.
- Waluta wpisu z atrybutu `Ccy` kwoty, a gdy go brak, z rachunku (jak `StatementSummary.php:244-248`).
- Znak szczegółu z `TxDtls/CdtDbtInd`, a gdy go brak, z wpisu. Kwota szczegółu z `TxDtls/Amt`; inne warianty kwot (`AmtDtls`) nie są w v1 czytane i dają `amountMinor = null`.
- Data księgowania z `BookgDt/Dt`, a gdy jest tylko `DtTm`, jego część z datą dokładnie tak, jak w pliku, bez przeliczania stref. [do potwierdzenia: odrzucona alternatywa — przeliczenie na strefę serwera, niedeterministyczne między instalacjami; dzisiejszy import robi to w kleju przez `dol_mktime`, `BankImport.class.php:942`.]
- Salda: `Bal` typu `OPBD` i `CLBD` ze znakiem z własnego `CdtDbtInd`, jak `StatementSummary::extractBalances()` (`StatementSummary.php:124`); camt.054 ma oba `null`.
- **Model kanoniczny w v1 nie zawiera nazwy ani IBAN kontrahenta ani tekstu tytułu płatności.** [do potwierdzenia] Powód: parowanie ich nie używa, a ich odczyt zależny od kierunku jest dziś wpleciony w `EntryPlan::planXmlEntry()` (`EntryPlan.php:74-116`); skopiowanie go złamałoby zasadę bez duplikacji, a wydzielenie zmienia ścieżkę importu. Odrzucona alternatywa: pełny model z kontrahentem już teraz. Teksty do wyświetlenia ustala D3 część 2.

### 12.3 Kontrole wyciągu

- `StatementChecks::run(CanonicalStatement $statement): array` — lista rekordów w kształcie z §6 dla kontroli: `balance_equation`, `entry_count`, `credit_count`, `credit_sum`, `debit_count`, `debit_sum`, `net_entry`, `detail_sum`, `batch_count`, `entry_currency`, `entry_status`, `duplicate_reference`. Kolejność rekordów stała, jak w tym zdaniu.
- `StatementChecks::isBlocking(array $records): bool` — prawda, gdy którakolwiek kontrola blokująca z §6 ma `mismatch`.
- `StatementChecks::continuity(array $statements): array` — zamienia wyciągi camt.053 na wiersze `seq`, `currency`, `opbd`, `clbd`, `id` i **wywołuje istniejące `StatementContinuity::check()`**; nie liczy łańcucha sam.

### 12.4 Tożsamość wpisu i dopinanie camt.054

- `EntryIdentity::of(string $accountKey, CanonicalStatement $statement, CanonicalEntry $entry, ?CanonicalDetail $detail = null): string` — 64 znaki szesnastkowe (SHA-256). `accountKey` podaje wywołujący (w kleju identyfikator rachunku Dolibarra; nigdy IBAN). Gdy wpis ma `acctSvcrRef`: skrót z (`accountKey`, waluta, `acctSvcrRef`). W przeciwnym razie: skrót z (`accountKey`, waluta, data księgowania, data waluty, kwota ze znakiem, `ntryRef`, numer kolejny wśród identycznych pozycji tego wyciągu). Dla szczegółu dochodzi jego `acctSvcrRef`, a gdy go brak, `detailIndex`.
  - [do potwierdzenia] Stabilność `AcctSvcrRef` między nakładającymi się eksportami trzeba potwierdzić w próbie na danych (P3). Tożsamość bez referencji banku jest stabilna tylko w obrębie tego samego wyciągu; nakładający się eksport bez referencji da drugi wpis, który kontrola `duplicate_reference` i mostek sald ujawnią, ale nie scalą.
  - To nie jest `ImportKey` (`core/class/ImportKey.php`): tamten ma 14 znaków pod kolumnę `llx_bank.import_key`, a jego znaczenia nie wolno zmieniać bez właściciela. `EntryIdentity` nie trafia do tabel Dolibarra.
- `CamtDetailLinker::link(array $statements, array $notifications): DetailLinkResult` — wejście: listy `CanonicalStatement` z camt.053 i z camt.054. Wyjście: `statements` (te same wyciągi, w których wpisy bez szczegółów dostały szczegóły z awiz), `linked` (które awizo do którego wpisu), `unlinked` (wpisy awiz bez jednoznacznego trafienia, z kodem powodu), `conflicts` (`detail_source_conflict`). Reguły z §9.3.

### 12.5 Jedyna zmiana w istniejącym kodzie

`RemittanceRef` dostaje nową metodę publiczną `parseTxDtls(\SimpleXMLElement $txDtls): array`, do której przenosi się obecna treść `parse()`; `parse(\SimpleXMLElement $ntry)` zachowuje sygnaturę i wynik, delegując do niej dla pierwszego szczegółu. `CamtParser` wywołuje `parseTxDtls()` dla każdego szczegółu. [do potwierdzenia] Powód: referencja strukturalna i znacznik Swico mają już jedną implementację (`RemittanceRef.php:44-140`); druga byłaby duplikacją. Odrzucona alternatywa: własny odczyt w parserze. Warunek: `tests/Unit/RemittanceRefParseTest.php` i `tests/Unit/EntryPlanTest.php` przechodzą bez zmian. `RemittanceRef` jest wołany przez planistę importu (`EntryPlan.php:174`), więc mimo że zmiana zachowuje zachowanie, właściciel potwierdza ją razem ze specyfikacją; bez potwierdzenia D3 część 1 pomija pola `structuredRef*` i `invoiceRefToken` (zostają `null`) i odkłada je.

### 12.6 Silnik parowania

`ReconcileEngine::match(MatchInput $input): MatchResult`

| Klasa | Pola |
| --- | --- |
| `MatchInput` | `entity` (int), `accountId` (int), `accountCurrency` (string), `statements` (lista `CanonicalStatement` po `CamtDetailLinker`, tylko nieblokowane), `ledgerLines` (lista `LedgerLine`), `assignments` (lista `PriorAssignment`), `rules` (`MatchRules`), `ledgerBalanceMinor` (`int` albo `null`; saldo Dolibarra na `rules.periodTo`) |
| `LedgerLine` | `id` (int, `llx_bank.rowid`), `entity`, `accountId`, `currency`, `amountMinor` (ze znakiem), `operationDate` (`RRRR-MM-DD`, z `dateo`), `reconciled` (bool, `rappro`), `statementNumber` (`num_releve` albo `null`), `strongIds` (`StrongIds`) |
| `StrongIds` | `acctSvcrRef` (`string` albo `null`), `structuredRefs` (lista string), `endToEndIds` (lista string); normalizacja z §7.4 w konstruktorze |
| `PriorAssignment` | `decisionId` (int), `type` (`accept` \| `reject` \| `manual_pair` \| `manual_group` \| `explained`), `bankIdentity` (string z `EntryIdentity`), `ledgerLines` (lista: `id`, `amountMinorSnapshot`, `operationDateSnapshot`) |
| `MatchRules` | `daysBefore`, `daysAfter`, `transitDays` (int ≥ 0), `periodFrom`, `periodTo` (`RRRR-MM-DD`); stałe `DEFAULT_DAYS_BEFORE`, `DEFAULT_DAYS_AFTER`, `DEFAULT_TRANSIT_DAYS` |
| `MatchResult` | `pairs`, `ambiguous`, `conflicts`, `missingInLedger`, `missingInStatement`, `inTransit`, `reconciledElsewhere`, `excluded`, `batches`, `bridge`; `toArray()` |

Elementy wyniku:

- `pairs`: `bankIdentity`, `level` (`entry` \| `detail`), `ledgerLineId`, `basis` (`strong_id` \| `attributes` \| `manual`), `state` (`proposed` \| `confirmed`), `strongIdType` (gdy dotyczy);
- `ambiguous`: grupy `bankIdentities` + `ledgerLineIds`;
- `conflicts`: `type` (z §7.4 i §9.3), `bankIdentities`, `ledgerLineIds`, `attribute`, `deltaMinor` (gdy dotyczy), `decisionId` (dla `stale_assignment`);
- `missingInLedger`: `bankIdentity`, `level`, `amountMinor`, `flags` (np. `batch_details_unusable`, `strong_id_contradiction`, `explained`);
- `missingInStatement`, `inTransit`, `reconciledElsewhere`: `ledgerLineId`, `amountMinor`;
- `excluded`: `bankIdentity`, `reason` (`not_booked`, `currency_mismatch`, `zero_amount`);
- `batches`: `bankIdentity` wpisu, `state` (`batch_complete` \| `batch_partial`), liczba szczegółów i liczba sparowanych;
- `bridge`: wynik `ReconciliationBridge` albo `null`, gdy brak salda Dolibarra lub salda zamknięcia.

Kolejność działania silnika (stała): odrzucenie pozycji wykluczonych; zastosowanie obowiązujących decyzji z kontrolą migawek (`stale_assignment`); wykrycie duplikatów silnych identyfikatorów; przebieg na poziomie wpisu (kandydaci R1–R7, sprzeczności identyfikatorów, rozstrzyganie przez `strong_id`, R8–R9); przebieg na poziomie szczegółów (§9.2); klasyfikacja pozostałych linii (§8); mostek.

Dodatkowe klasy:

- `ManualDecisionValidator::validate(string $type, array $bankItems, array $ledgerLines, array $assignments): array` — lista kodów błędów (pusta = dozwolone) dla decyzji z §7.6: zgodność rachunku, waluty i znaku, równość sum dla `manual_group`, brak konkurencyjnego przypisania.
- `ReconciliationBridge::compute(int $closingBalanceMinor, int $ledgerBalanceMinor, int $ledgerOnlyMinor, int $bankOnlyMinor): array` — `expectedLedgerMinor`, `differenceMinor` według wzoru z §8.
- `AccountModePolicy` — stałe `MODE_UNSET`, `MODE_IMPORT`, `MODE_RECONCILE`; `allowsWrite(string $mode): bool` (prawda tylko dla `import`), `allowsReconcile(string $mode): bool` (prawda tylko dla `reconcile`), `isKnown(string $mode): bool`; wartość nieznana jest traktowana jak `unset`. Podpięcie do `writePlan()` to D3 część 2.

### 12.7 Relacja do istniejących klas (bez duplikacji)

| Istniejące | Rola dziś | Relacja |
| --- | --- | --- |
| `StatementSummary::parse()` | odczyt sald, podsumowania i wpisów według `AcctSvcrRef` na potrzeby weryfikacji importu (`StatementSummary.php:72`) | zostaje bez zmian dla trybu `import`. `CamtParser` jest nadzbiorem (szczegóły, statusy, daty, camt.054). Docelowo `StatementSummary::parse()` może być adapterem nad modelem kanonicznym; to zmiana ścieżki importu, więc osobny przyrost po decyzji właściciela (P7). Do tego czasu dwa parsery czytają te same bloki: świadomy, zapisany dług, nie przeoczenie |
| `StatementSummary::aggregate()`, `verify()`, `verificationPrecondition()` | porównanie pliku z tym, co import zapisał w `llx_bank` | nie dotyczy trybu `reconcile` (moduł nic nie zapisał); nieużywane i niekopiowane. `StatementChecks` sprawdza spójność samego pliku, czego `verify()` nie robi (nie ma tam równania sald) |
| `StatementContinuity::check()` | ciągłość CLBD → OPBD | używana wprost (§12.3) |
| `Amount` | tolerancja pół centa dla float | bez zmian; nowy kod jej nie potrzebuje (§12.1) |
| `EntryPlan` | plan linii do zapisu i klucze importu | **nieużywany w trybie `reconcile`**: jego wynikiem jest plan zapisu `addline`. Silnik nie buduje planów |
| `FeeSplitter` | wydzielenie opłaty do osobnej linii przy imporcie | nieużywany: tryb `reconcile` niczego nie rozbija; opłata potrącona przez bank ujawnia się jako różnica kwoty (§9.1) |
| `RemittanceRef` | referencja strukturalna i znacznik Swico z pierwszego szczegółu | używany dla każdego szczegółu po zmianie z §12.5 |
| `ImportKey` | klucz deduplikacji importu | nieużywany i niezmieniany (§12.4) |
| `IbanPseudonymizer` | HMAC rachunku kontrahenta | w części 1 nieużywany (model nie niesie IBAN kontrahenta); w części 2 do ewentualnego porównania rachunku |
| `BankImport::loadXml()` | bezpieczne wczytanie XML w kleju | `CamtParser` powtarza kilka wierszy wczytania (`LIBXML_NONET`, usunięcie przestrzeni nazw). Przełączenie `loadXml()` na wspólny kod to zmiana ścieżki importu: razem z P7 |

## 13. Kryteria akceptacji

Sposób weryfikacji: J = jednostkowy, I = integracyjny (jednorazowy Dolibarr), K = kontraktowy, E = end-to-end, R = ręczny. Kolumna „Część” wskazuje, gdzie kryterium jest implementowane: 1 = D3 część 1, 2 = D3 część 2, 4 = odbiór D4.

### 13.1 Tryb i blokada

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-01 | `AccountModePolicy`: zapis dozwolony tylko dla `import`, uzgadnianie tylko dla `reconcile`, wartość nieznana i pusta jak `unset` | J | 1 |
| UZG-02 | Dla rachunku w trybie `reconcile` albo `unset` `writePlan()` zwraca błąd i nie otwiera transakcji; liczba wierszy `llx_bank` bez zmian, także przy spreparowanym żądaniu `commit` z identyfikatorem takiego rachunku | I | 2 |
| UZG-03 | Kod trybu `reconcile` (`core/class/Reconcile/`, `ReconcileService`, `reconcile.php`) nie zawiera wywołań `addline`, `update_conciliation`, `add_url_line`, klas płatności i księgi ani zapytań `INSERT`, `UPDATE`, `DELETE` do tabel spoza `bankimport_` | K (statyczny przegląd źródeł w PHPUnit) | 1 dla czystych klas, 2 dla kleju |
| UZG-04 | Tryb `reconcile` da się ustawić tylko dla rachunku, dla którego `canBeConciliated()` jest dodatnie; zmiana trybu wymaga administratora i tokenu, zostawia wpis w historii | I | 2 |
| UZG-05 | Rachunek innego podmiotu nie jest dostępny ani do wyboru, ani przez podany wprost identyfikator | I | 2 |
| UZG-06 | Błąd odczytu trybu blokuje import i uzgadnianie | I | 2 |

### 13.2 Parser i model kanoniczny

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-10 | camt.053 w wersjach .04 i .08 o tej samej treści daje równy model (poza `version`) | J | 1 |
| UZG-11 | camt.054 w wersjach .04 i .08 daje wyciągi bez sald, z wpisami i szczegółami | J | 1 |
| UZG-12 | Status wpisu czytany z `Sts` (.04) i `Sts/Cd` (.08) | J | 1 |
| UZG-13 | Wpis z trzema `TxDtls` daje trzy `CanonicalDetail` z własnymi kwotami, znakami i identyfikatorami; nic nie jest sklejane | J | 1 |
| UZG-14 | Kwoty `"120.00"`, `"5"`, `"0.05"` dają 12000, 500, 5; kwota z trzema miejscami w walucie o wykładniku 2 daje `invalid_amount`; żadna operacja na float | J | 1 |
| UZG-15 | Plik z `DOCTYPE`, niepoprawny XML, nieznana przestrzeń nazw, wersja spoza listy: odpowiedni kod błędu, `document = null`, komunikat bez treści pliku | J | 1 |
| UZG-16 | Brak obowiązkowego elementu (`Amt`, `CdtDbtInd`, `BookgDt`, `Sts`) daje `missing_mandatory` ze ścieżką, nie wartość domyślną | J | 1 |
| UZG-17 | Plik z kilkoma `Stmt` (po jednym na walutę) daje kilka wyciągów w kolejności z pliku | J | 1 |
| UZG-18 | `toArray()` dwóch wywołań `parse()` na tej samej treści jest identyczne | J | 1 |
| UZG-19 | `RemittanceRef::parse()` zwraca to samo co przed zmianą (istniejące testy bez modyfikacji), a `parseTxDtls()` działa dla drugiego i kolejnych szczegółów | J | 1 |

### 13.3 Kontrole wyciągu

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-20 | `balance_equation`: zgodny wyciąg `ok`; zmiana jednego wpisu o 1 jednostkę minimalną daje `mismatch` z wartościami oczekiwaną i faktyczną | J | 1 |
| UZG-21 | Liczności i sumy uznań oraz obciążeń są sprawdzane osobno; błąd po stronie uznań nie zmienia wyniku obciążeń | J | 1 |
| UZG-22 | Brak `TxsSummry` albo jego części daje `skipped`, nie porównanie z zerem | J | 1 |
| UZG-23 | `detail_sum`: suma szczegółów różna od kwoty wpisu daje `mismatch` dla tego wpisu; szczegół bez kwoty daje `skipped` | J | 1 |
| UZG-24 | `batch_count`, `entry_currency`, `entry_status`, `duplicate_reference` zgodnie z §6 | J | 1 |
| UZG-25 | `continuity` deleguje do `StatementContinuity::check()`; przerwa w łańcuchu jednej waluty nie wpływa na drugą | J | 1 |
| UZG-26 | `isBlocking()` jest prawdą dokładnie dla kontroli blokujących z §6 | J | 1 |
| UZG-27 | `account_match`: plik innego rachunku albo innej waluty niż wybrany rachunek Dolibarra jest odrzucany przed parowaniem; IBAN nie trafia do bazy ani do logu | I | 2 |

### 13.4 Parowanie

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-30 | Każdy z warunków R1–R7 osobno: jego naruszenie przy spełnionych pozostałych nie daje pary | J | 1 |
| UZG-31 | R6: linia na granicy okna paruje się, o dzień dalej nie; okno z `MatchRules`, nie z kodu | J | 1 |
| UZG-32 | Dwie linie o tej samej kwocie w oknie i jeden wpis: grupa niejednoznaczna, zero par; wynik nie zależy od kolejności linii na wejściu | J | 1 |
| UZG-33 | Dwa wpisy i jedna linia: grupa niejednoznaczna, zero par | J | 1 |
| UZG-34 | Silny identyfikator rozstrzyga niejednoznaczność tylko wtedy, gdy wskazuje dokładnie jedną parę | J | 1 |
| UZG-35 | Każdy typ konfliktu z §7.4 ma test z fiksturą; w żadnym nie powstaje para | J | 1 |
| UZG-36 | Obowiązujące przypisanie blokuje linię i pozycję banku dla innych par (R9); to samo przypisanie wraca jako `confirmed` | J | 1 |
| UZG-37 | Zmiana kwoty albo daty linii względem migawki daje `stale_assignment` i otwiera obie strony | J | 1 |
| UZG-38 | Wpis o statusie innym niż `BOOK`, o walucie innej niż rachunku i o kwocie zero trafia do `excluded` z właściwym powodem | J | 1 |
| UZG-39 | Determinizm: przetasowanie list wejściowych nie zmienia `toArray()` wyniku; silnik nie czyta zegara | J | 1 |
| UZG-40 | Każda pozycja banku i każda linia z okresu występuje w wyniku dokładnie raz (w parach, niejednoznacznych, konfliktach, brakach, w drodze, wykluczonych albo uzgodnionych gdzie indziej) | J (test własności na generowanych danych) | 1 |

### 13.5 Dwie strony, okres graniczny, nadpłata, paczki

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-50 | Wpis bez linii jest w `missing_in_ledger`, linia bez wpisu w `missing_in_statement` | J | 1 |
| UZG-51 | Linia z ostatnich `transitDays` dni okresu bez pary jest `in_transit`; po dodaniu następnego wyciągu z jej wpisem paruje się | J | 1 |
| UZG-52 | Linia uzgodniona natywnie pod numerem innego okresu jest w `reconciledElsewhere` | J | 1 |
| UZG-53 | Mostek sald: przykład z §8 daje różnicę 0; usunięcie jednej linii z wejścia daje różnicę równą jej kwocie | J | 1 |
| UZG-54 | Nadpłata: cztery wiersze tabeli z §9.1 dają opisane wyniki | J | 1 |
| UZG-55 | `manual_group` z sumą różną o 1 jednostkę minimalną jest odrzucany przez `ManualDecisionValidator` | J | 1 |
| UZG-56 | Paczka z jedną linią zbiorczą paruje się na poziomie wpisu; paczka z liniami pojedynczymi na poziomie szczegółów; `batch_complete` i `batch_partial` zgodnie z §9.2 | J | 1 |
| UZG-57 | Linia sparowana na poziomie wpisu nie jest kandydatem żadnego szczegółu | J | 1 |
| UZG-58 | `CamtDetailLinker`: jednoznaczne dopięcie, brak trafienia, dwa trafienia, wpis z własnymi szczegółami (konflikt) | J | 1 |
| UZG-59 | Awizo niedopięte nie zmienia wyniku parowania ani mostka | J | 1 |

### 13.6 Rejestr, ekran i natywne potwierdzenie

| Id | Kryterium | Weryfikacja | Część |
| --- | --- | --- | --- |
| UZG-60 | Oryginał pliku jest archiwizowany bajt w bajt; SHA-256 z archiwum równa się zapisanemu; ponowne wczytanie tego samego pliku nie dodaje wierszy | I | 2 |
| UZG-61 | Decyzje są tylko dopisywane; cofnięcie tworzy nowy wiersz; historia odtwarza stan na dowolną chwilę | I | 2 |
| UZG-62 | Usunięcie linii Dolibarra unieważnia decyzję przez wyzwalacz `BANKACCOUNTLINE_DELETE` | I | 2 |
| UZG-63 | Żadna tabela modułu, plik logu ani notatka nie zawiera jawnego IBAN po pełnym przebiegu uzgodnienia (wyszukanie wzorca na zrzucie bazy i logu z poziomem debug) | I | 2 |
| UZG-64 | Ekran wyniku pokazuje kontrole, pary, obie listy braków, konflikty, pozycje w drodze i mostek; wszystkie teksty z plików językowych | E | 2 |
| UZG-65 | Odsyłacz do natywnego ekranu otwiera listę z zaznaczonymi liniami przyjętych par i niczego nie zapisuje; `rappro` i `num_releve` zmienia dopiero natywne „Uzgodnij” | E | 2 |
| UZG-66 | Po natywnym potwierdzeniu ekran modułu pokazuje „potwierdzone natywnie: n z m” wyłącznie na podstawie odczytu | E | 2 |
| UZG-67 | Proponowany numer wyciągu spełnia `BANK_STATEMENT_REGEX_RULE`, gdy jest ustawiona; inaczej brak propozycji z wyjaśnieniem | I | 2 |
| UZG-68 | Instalacja i aktualizacja modułu z 0.0.18 na prawdziwym Dolibarrze: tabele powstają, istniejące dane trybu `import` nietknięte | I + R | 2 |
| UZG-69 | Testy odbiorcze R2-B1 do R2-B4 (§15) | I + R | 4 |

### 13.7 Brakujący harness

| Harness | Potrzebny do | Stan |
| --- | --- | --- |
| Fikstury fikcyjne: camt.053.001.04, camt.053.001.08 z paczką, camt.054 w obu wersjach, wyciąg wielowalutowy, plik z `DOCTYPE`, plik uszkodzony; wszystkie z poprawnymi saldami i sumami | UZG-10 do UZG-25, UZG-58 | brak (są tylko dwie fikstury .08, `tests/fixtures/`) |
| `CamtFixtureBuilder` w `tests/`: buduje XML z listy wpisów i sam wylicza salda oraz podsumowanie, z możliwością celowego zepsucia jednego pola | kontrole i parser | brak |
| `LedgerLineBuilder`, `MatchInputBuilder` w `tests/` | silnik | brak |
| Test kontraktowy przeglądający źródła pod kątem zakazanych wywołań i zapytań (UZG-03) | niezmiennik §3 | brak |
| Jednorazowy Dolibarr 24.0.4 z bazą i modułem, uruchamiany skryptem; izolowana baza na przebieg | wszystkie I | brak (zapisane w `AGENTS.md`, „Weryfikacja specyficzna”) |
| `FinancialSnapshot`: liczby wierszy i sumy kwot tabel finansowych przed i po (§15, R2-B1) | UZG-02, UZG-69 | brak |
| Test end-to-end natywnego ekranu (żądania HTTP z sesją albo przeglądarka) | UZG-64 do UZG-66 | brak; wybór narzędzia to nowa zależność, decyzja właściciela (P8) |
| Analiza statyczna i formater w `composer.json` | definicja ukończenia | brak (jest tylko PHPUnit) |
| CI uruchamiające testy jednostkowe | wszystkie J | brak (jest tylko `release.yml`) |

D3 część 1 potrzebuje z tej listy tylko czterech pierwszych pozycji i buduje je sama.

## 14. D0a: usunięcie IBAN z notatek (opis; implementacja czeka na właściciela)

Gdzie dziś trafia jawny IBAN kontrahenta:

| Miejsce | Kod | Skutek |
| --- | --- | --- |
| notatka linii, import XML | `EntryPlan::planXmlEntry()`, `core/class/EntryPlan.php:129-131` (`CounterpartyIBAN=`) | przez `writePlan()` → `addline(..., $plan['note'])` (`BankImport.class.php:838`) do `llx_bank.note` |
| notatka linii, import CSV | `EntryPlan::buildNote()`, `EntryPlan.php:293-296` | jak wyżej |
| log na poziomie debug | Dolibarr zapisuje treść zapytań (`core/db/mysqli.class.php:345`), więc `INSERT` z notatką trafia do logu | pośrednio, znika razem z notatką |
| plik tymczasowy | `DOL_DATA_ROOT/bankimport/temp` (`import.php:83`), usuwany po zatwierdzeniu, anulowaniu albo po godzinie | to oryginał wyciągu; nie jest przedmiotem D0a, ale powinien być opisany w dokumentacji prywatności |

Gdzie IBAN **nie** trafia jawnie (sprawdzone): `llx_bankimport_line_ref` ma tylko HMAC (`BankImport.class.php:894-901`); klucz importu to skrót (`ImportKey.php:57-69`); własne wywołania `dol_syslog` modułu nie zawierają IBAN ani notatki; `import.php` nie wyświetla notatki.

Jak wyciąć:

1. Red: odwrócić asercję w `tests/Unit/EntryPlanTest.php:91` (dziś wymaga `CounterpartyIBAN=` w notatce) na „notatka nie zawiera IBAN”, dodać taki sam test dla CSV.
2. Usunąć oba fragmenty budujące `CounterpartyIBAN=`; `AcctSvcrRef=` w notatce XML zostaje. Klucz importu nie zależy od notatki (IBAN wchodzi do `ImportKey::build()` osobnym argumentem, `EntryPlan.php:144`), więc deduplikacja się nie zmienia; test na niezmienność kluczy już istnieje.
3. Poprawić komentarz `BankImport.class.php:834` („counterparty IBAN lives in the note”) i wpis w dzienniku zmian.
4. To zmiana ścieżki zapisującej do tabeli banku, więc przyrost `deep` z próbą na kopii i decyzją właściciela (`AGENTS.md`, „Nigdy bez właściciela”).

Do decyzji właściciela (P9): co z notatkami już zapisanymi w `llx_bank.note` (jednorazowe czyszczenie wzorca `CounterpartyIBAN=...` to modyfikacja opublikowanych danych w tabeli rdzenia; propozycja: udokumentowana, ręcznie uruchamiana akcja administratora z podglądem liczby wierszy, nigdy automatycznie przy aktualizacji) oraz czy pola CSV `Sammlerreferenz=` i `GlaeubigerId=` zostają. Druga część D0a (`phpmin`): deskryptor deklaruje 7.4 (`modBankImport.class.php:47`), a kod używa składni PHP 8.0 (`ImportKey.php:51`).

## 15. Testy odbiorcze R2-B1 do R2-B4

**[do potwierdzenia]** W dokumentach R2 dostępnych tej nocy próby R2-B1 do R2-B4 są wymienione tylko z nazwy, razem z trzema wymaganiami: liczby i kwoty płatności, ruchów i dekretów bez zmian przed i po; powtórzenie po ręcznym uzupełnieniu wykrywa istniejący ruch; przy niejednoznaczności oba dowody zostają, a sprawa jest otwarta. Poniższe definicje są propozycją rozpisaną z tych wymagań; czwarta próba (blokada) pochodzi z decyzji o blokadzie serwerowej. Właściciel potwierdza przydział numerów (P10).

Wszystkie próby: jednorazowy Dolibarr 24.0.4 albo odizolowana kopia, dane fikcyjne w repozytorium (na kopii z prawdziwymi danymi wynik zapisuje się poza repozytorium, bez danych).

| Próba | Przebieg | Zaliczona, gdy |
| --- | --- | --- |
| **R2-B1 Zero zapisów finansowych** | Migawka przed. Pełny przebieg w trybie `reconcile`: wczytanie camt.053 i camt.054, kontrole, parowanie, przyjęcie par, decyzja ręczna, odrzucenie, cofnięcie, ponowne wczytanie tego samego pliku, otwarcie odsyłacza do natywnego ekranu bez naciskania „Uzgodnij”. Migawka po. | Liczba wierszy i suma kwot bez zmian w `llx_bank` (osobno: wszystkie, `rappro = 1`, z niepustym `num_releve`), `llx_bank_url`, `llx_paiement`, `llx_paiement_facture`, `llx_paiementfourn`, `llx_paiementfourn_facturefourn`, `llx_payment_various`, `llx_accounting_bookkeeping`, `llx_category_bankline`; saldo każdego rachunku bez zmian; największy `rowid` w `llx_bank` bez zmian. Zmieniły się wyłącznie tabele `llx_bankimport_*` i katalog dokumentów modułu. |
| **R2-B2 Powtórzenie po ręcznym uzupełnieniu** | Wyciąg z wpisem bez linii w Dolibarrze: wynik pokazuje brak. Człowiek dodaje linię zwykłym ekranem Dolibarra. Ponowne przeliczenie tego samego dowodu, a potem wczytanie nakładającego się eksportu z tym samym wpisem. | Po uzupełnieniu wpis ma propozycję pary z dodaną linią, brak znika; moduł nie utworzył żadnej linii (R2-B1 nadal spełnione); nakładający się eksport nie tworzy drugiego wpisu ani drugiej pary; wcześniejsze decyzje pozostają. |
| **R2-B3 Niejednoznaczność i konflikt** | (a) Dwie linie o tej samej kwocie w oknie dat i jeden wpis. (b) Wpis z referencją RF zgodną z linią o innej kwocie (nadpłata 120 wobec 100). (c) Ten sam silny identyfikator na dwóch liniach. | W żadnym przypadku nie ma pary; oba dowody (wpis i każda linia) są widoczne jako otwarte z nazwanym powodem; nic nie zostało usunięte ani wybrane automatycznie; po decyzji ręcznej dla (a) pozostała linia jest w brakach. |
| **R2-B4 Blokada trybu po stronie serwera** | Rachunek w trybie `reconcile`. (a) Spreparowane żądanie `commit` importu z identyfikatorem tego rachunku i ważnym tokenem. (b) To samo dla rachunku `unset`. (c) Użytkownik bez uprawnienia `reconcile` otwiera wynik. (d) Rachunek innego podmiotu podany wprost. (e) Natywne „Uzgodnij” po odsyłaczu z modułu. | (a), (b): odmowa, zero nowych wierszy w `llx_bank`, czytelny komunikat. (c), (d): odmowa dostępu. (e): `rappro` i `num_releve` ustawione przez rdzeń dla zaznaczonych linii, moduł pokazuje „potwierdzone natywnie” wyłącznie z odczytu, a migawka R2-B1 różni się tylko o te flagi. |

## 16. Otwarte pytania do właściciela

| Nr | Pytanie | Rekomendacja |
| --- | --- | --- |
| P1 | Czy moduł może kiedyś sam wywołać natywne uzgodnienie (`update_conciliation`) przyciskiem, czy potwierdzenie zostaje wyłącznie w ekranie rdzenia? | v1: wyłącznie ekran rdzenia |
| P2 | Czy zmiana trybu `reconcile → import` ma być możliwa? Import nie rozpoznaje linii wpisanych ręcznie (deduplikuje tylko po kluczu importu), więc utworzyłby duplikaty | zablokować w v1; ewentualnie tylko dla rachunku bez linii w okresie |
| P3 | Potwierdzić na rzeczywistych plikach banku: stabilność `AcctSvcrRef` między nakładającymi się eksportami, poziom nadawania referencji (wpis czy szczegół), klucz łączący camt.054 z camt.053, obecność `TxsSummry` | wynik próby na danych przed D3 część 2; część 1 może ruszyć na fiksturach |
| P4 | Czy `num_chq` linii traktować jako `AcctSvcrRef`? | nie |
| P5 | Nowe uprawnienie `reconcile`: numer zależy od numeru modułu (D0b). Dodać teraz czy po D0b? | po D0b albo razem z nim |
| P6 | Zatwierdzenie schematu z §11, w tym rozszerzenie `llx_bankimport_statement` i zmiana zapisu „usuń i wstaw” | osobny przyrost `deep` |
| P7 | Czy i kiedy przełączyć ścieżkę importu (`StatementSummary::parse()`, `loadXml()`) na wspólny parser kanoniczny | po odbiorze D4 |
| P8 | Narzędzie do testów end-to-end i jednorazowy Dolibarr (nowe zależności deweloperskie) | zdecydować przed D3 część 2 |
| P9 | D0a: czyszczenie istniejących notatek z IBAN; los pól `Sammlerreferenz=` i `GlaeubigerId=` | ręczna akcja administratora; pola CSV zostawić |
| P10 | Potwierdzić definicje i numerację R2-B1 do R2-B4 | przyjąć §15 |
| P11 | Domyślne okno dat (5 i 5 dni) i `transitDays` | potwierdzić po miesiącu wzorcowym |
| P12 | Czy w trybie `reconcile` nadal utrzymywać łańcuch sald w `llx_bankimport_statement` (własna tabela, więc zgodne z §3) | tak |

## 17. Decyzje [do potwierdzenia] (zestawienie)

1. Tryb `unset` jako domyślny, blokujący obie akcje (§4.1).
2. Kontrole `balance_equation`, `detail_sum`, `entry_currency`, `account_match` blokują parowanie (§6).
3. Okno dat 5 i 5 dni jako stałe domyślne, konfigurowalne (§7.2); `transitDays` równe `daysAfter` (§8).
4. Silny identyfikator nie uchyla żadnego z warunków R1–R7; niezgodność to konflikt (§7.4).
5. Samo camt.054 nie jest podstawą parowania (§9.3); nieobsługiwana wersja jest odrzucana (§9.4).
6. Moduł nie zapisuje `rappro` ani `num_releve`; potwierdza użytkownik w ekranie rdzenia (§10).
7. Proponowany numer wyciągu `RRRRMM` zamiast `<Stmt><Id>` (§10).
8. Braki nie blokują odsyłacza do natywnego ekranu; konflikty i niejednoznaczności blokują (§10).
9. Kwoty jako liczby całkowite w jednostkach minimalnych, porównanie dokładne (§12.1).
10. Data księgowania jako data z pliku, bez przeliczania stref (§12.2).
11. Model kanoniczny v1 bez nazwy i IBAN kontrahenta oraz bez tytułu płatności (§12.2).
12. `RemittanceRef::parseTxDtls()` jako jedyna zmiana istniejącego kodu w części 1 (§12.5).
13. Tożsamość wpisu oparta na `AcctSvcrRef`, z zapasową tożsamością złożoną (§12.4).
14. Definicje R2-B1 do R2-B4 (§15).
