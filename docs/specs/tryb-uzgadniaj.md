---
execution_tier: deep
---

# Tryb „uzgadniaj” (reconcile-only)

- **Status: [do potwierdzenia]**. Specyfikacja napisana 2026-12-16 w trybie bez nadzoru; czeka na zatwierdzenie właściciela. Decyzje właściciela z 2026-12-17 (§12.5, P2, P6, P13, D1–D29, P9, PHP 8.0): §16a. Implementacja nie zaczyna się przed zatwierdzeniem, z wyjątkiem D3 część 1 (czysta logika, §12), jeśli właściciel potwierdzi decyzje oznaczone tam jako wiążące dla interfejsów.
- **D3 część 1 (czysta logika, §12): zaimplementowana 2026-12-16 w trybie max, zielona, po obu bramkach, zatwierdzona w `9ff6a73`.** Stan, decyzje [do potwierdzenia] podjęte przy implementacji, dowody Red i zgłoszenia obu bramek: §18. Reguła P13 (identyfikatory powtarzalne) zaimplementowana 2026-12-17: §7.4, §20. UZG-19 (§12.5) zrobione w osobnym przyroście 2026-12-17 (§19).
- **D3 część 2, przyrost 2B (klej tylko do odczytu: `ReconcileService`, `DolibarrLedger`, reguły ze stałych modułu): zrobiony 2026-12-19, obie bramki, §28.** Nie ma jeszcze punktu wejścia HTTP ani zapisu.
- **D3 część 2, przyrost 2A (magazyn trybu rachunku, blokada importu w trzech punktach §4.2, wybór trybu w ustawieniach): zrobiony 2026-12-19, obie bramki, §27.** Tabele `llx_bankimport_account_mode` i `llx_bankimport_mode_log` istnieją; reszta §11 nadal propozycją do przyrostów 2C–2D.
- **H2-W1 (rachunek kontrahenta i `BkTxCd` tylko w pamięci, fasada odczytu `BankImport\Api\ReconcileReadApi` dla innych modułów): zrobiony 2026-12-19, obie bramki, §35.**
- **D3 część 2 w zakresie „teraz” zamknięta 2026-12-19 przyrostem 2G (odbiór R2-B1…R2-B4 i UZG-63 na harnessie, §33).** Elementy po E13 i po N1: §33.4.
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
| `account_match` | identyfikator (IBAN albo `Othr/Id`) i waluta rachunku z pliku = rachunek Dolibarra | reguła w czystej klasie `AccountMatch` (§26), wywołuje klej (D3 część 2); identyfikator porównywany w pamięci, niezapisywany; brak identyfikatora po którejkolwiek stronie blokuje |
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
| `strong_id_duplicate_bank` | ten sam `AcctSvcrRef` na dwóch różnych pozycjach banku tego rachunku | żadna z nich nie paruje się przez identyfikator ani przez atrybuty; obie otwarte |
| `strong_id_duplicate_ledger` | ten sam `AcctSvcrRef` na dwóch liniach Dolibarra | jak wyżej, po stronie Dolibarra |
| `strong_id_contradiction` | kandydat po atrybutach, ale obie strony mają niepusty identyfikator tego samego rodzaju o różnych wartościach | para wykluczona z kandydatów; jeśli była jedynym kandydatem, pozycje trafiają do braków z tym oznaczeniem |
| `stale_assignment` | obowiązująca decyzja wskazuje linię, której kwota albo data różni się od migawki, albo linii już nie ma | decyzja przestaje obowiązywać w wyniku; obie strony otwarte; w rejestrze dopisywane jest unieważnienie (D3 część 2) |

Ten sam wpis w dwóch nakładających się eksportach nie jest duplikatem: ma jedną tożsamość (§12.4) i dwa dowody.

**Identyfikatory powtarzalne (decyzja P13, §16a; implementacja i dowody: §20).** Tylko `AcctSvcrRef` musi być niepowtarzalny (`StrongIds::UNIQUE_KINDS`). Referencja strukturalna i `EndToEndId` (`StrongIds::REPEATABLE_KINDS`) uczciwie się powtarzają: stałe zlecenie niesie co miesiąc ten sam `EndToEndId`, raty jednej faktury tę samą RF. Reguła:

1. Wartość rodzaju powtarzalnego jest **powtórzona**, gdy niesie ją więcej niż jedna otwarta pozycja banku przebiegu (§9.2: osobno wpisy, osobno szczegóły) albo więcej niż jedna otwarta linia tego rachunku. Pozycje i linie zamknięte wcześniej (obowiązująca decyzja, wykluczenie, konflikt `strong_id_duplicate_*`) oraz linie innego podmiotu, rachunku i waluty się nie liczą.
2. Powtórzenie **nie jest konfliktem** i niczego nie zamyka.
3. Identyfikator powtórzony **nadal zawęża kandydatów**, tą samą relacją co każdy inny (D11): pozycja z identyfikatorem jest kandydatem tylko dla linii, która niesie tę samą wartość tego rodzaju (kandydat ze zgodnym identyfikatorem) albo nie niesie żadnej wartości tego rodzaju (kandydat po atrybutach); linia z inną wartością tego rodzaju to `strong_id_contradiction`. Kandydat ze zgodnym identyfikatorem ma pierwszeństwo przed kandydatem bez identyfikatora na zasadach §7.3.
4. O parze decydują atrybuty R1–R7 i jednoznaczność R8: para powstaje, gdy zostaje dokładnie jeden kandydat w obie strony (podstawa `strong_id`, gdy linia niesie identyfikator, inaczej `attributes`). Gdy po atrybutach zostaje więcej niż jeden (dwie identyczne raty tego samego dnia), wszystkie zostają otwarte jako **grupa niejednoznaczna** (§7.3), bez pary.
5. Identyfikator powtórzony nie wskazuje jednej operacji, więc jego zgodność przy innej kwocie, znaku albo dacie poza oknem **nie daje** `strong_id_attribute_mismatch` ani `strong_id_date_outside_window`: to po prostu inna rata albo inny miesiąc i linia nie jest kandydatem. Konflikty te obowiązują bez zmian, gdy pozycję i linię łączy choć jedna wartość **dowolnego rodzaju**, która nie jest powtórzona (w szczególności nadpłata z §9.1 oraz rata z powtórzoną RF, ale własnym `EndToEndId`).
6. Gdy po przebiegu ten sam powtórzony identyfikator zostaje bez pary po obu stronach (otwarta pozycja banku i otwarta linia), obie dostają oznaczenie `strong_id_repeated_no_candidate` w `flags` braków albo pozycji w drodze: możliwa nadpłata albo niedopłata raty. Oznaczenie jest wskazówką, nie konfliktem, i niczego nie blokuje. [D35, przyjęte przez właściciela 2026-12-18]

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
- Symetrycznie: wpis z początku okresu może mieć linię z datą sprzed okresu, dlatego klej wczytuje linie z zakresu [początek − `daysBefore`, koniec + `daysAfter` + `transitDays`] (poprawione w 2B, §28.1).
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
| linia +100,00 z referencją RF zgodną z wpisem; RF niepowtórzona (§7.4 pkt 5) | `strong_id_attribute_mismatch`, atrybut kwota, różnica +20,00; brak pary; obie strony otwarte |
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

**To jest propozycja do decyzji właściciela (P6). Tej nocy schemat się nie zmienia.** (Stan 2026-12-19: po W-1 tabele `llx_bankimport_account_mode` i `llx_bankimport_mode_log` zbudowane w przyroście 2A, §27; dowody, źródła i nagłówki wyciągów w 2C według W-4 i W-5, §29: `llx_bankimport_evidence` bez `fk_account`, `msg_id` i `storage_path`, nowe `llx_bankimport_stmt_source` i `llx_bankimport_stmt_header` zamiast rozszerzenia `llx_bankimport_statement`, bez tabel wpisów i szczegółów; decyzje w 2D według W-5 B, §30: `llx_bankimport_decision`, `llx_bankimport_decision_bank` zamiast `fk_entry`/`fk_entry_detail`, `llx_bankimport_decision_line`.) Każda tabela wymaga osobnego przyrostu `deep` z instalacją na jednorazowym Dolibarrze.

Stan przed 2C: `llx_bankimport_statement` (salda OPBD i CLBD na wyciąg, klucz unikalny rachunek + waluta + `electronic_seq_nb`; `sql/llx_bankimport_statement.sql`) i `llx_bankimport_line_ref` (klucze dopasowania 1:1 z linią, `sql/llx_bankimport_line_ref.sql`). Tryb `import` nadal nie archiwizuje oryginału (plik tymczasowy w `DOL_DATA_ROOT/bankimport/temp`, `import.php:83`); archiwum trybu `reconcile` jest od 2C (§29).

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

- `Money::toMinor(string $decimal, string $currency): int` — zamienia zapis dziesiętny z pliku (`"120.00"`, `"5"`, `"0.5"`) na jednostki minimalne działaniami na tekście, bez typu float. Odrzuca (wyjątek `\InvalidArgumentException`) wartość ujemną, niezgodną z wzorcem cyfr z opcjonalną kropką albo z cyfrą niezerową ponad wykładnik waluty, albo większą niż `Money::MAX_MINOR`; zera końcowe ponad wykładnik to ta sama wartość (W-9, §26.3; wcześniej odrzucane, D5).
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
| `CanonicalStatement` | `statementId`, `electronicSeqNb`, `legalSeqNb`, `copyDuplicateIndicator` (`CpyDplctInd`: COPY, CODU, DUPL albo `null`; od D6-1, `odbior-ebics.md` §17), `accountIban` (tylko w pamięci), `accountCurrency`, `dateFrom`, `dateTo` (`RRRR-MM-DD` albo `null`), `openingBalanceMinor`, `closingBalanceMinor` (`int` ze znakiem albo `null`), `summary` (`DeclaredSummary` albo `null`), `entries` (lista `CanonicalEntry`) |
| `DeclaredSummary` | `entryCount`, `creditCount`, `creditSumMinor`, `debitCount`, `debitSumMinor`, `netMinor` (każde `int` albo `null`; sumy bez znaku, `netMinor` ze znakiem) |
| `CanonicalEntry` | `entryIndex` (od 0, kolejność w pliku), `ntryRef`, `acctSvcrRef`, `amountMinor` (ze znakiem: `CRDT` dodatnie, `DBIT` ujemne), `currency`, `status` (kod z pliku), `reversal` (bool, `RvslInd`), `bookingDate`, `valueDate` (`RRRR-MM-DD`; `valueDate` może być `null`), `batchCount` (`int` albo `null`), `details` (lista `CanonicalDetail`) |
| `CanonicalDetail` | `detailIndex` (od 0), `amountMinor` (ze znakiem albo `null`, gdy szczegół nie ma kwoty), `currency`, `acctSvcrRef`, `endToEndId`, `txId`, `uetr`, `structuredRef`, `structuredRefType`, `invoiceRefToken` |

Reguły odczytu:

- Znak jak w istniejącym kodzie: `CRDT` dodatnie, `DBIT` ujemne (`StatementSummary.php:271`, `EntryPlan.php:61-64`). `RvslInd` nie zmienia znaku; jest tylko zapisywany.
- Waluta wpisu z atrybutu `Ccy` kwoty, a gdy go brak, z rachunku (jak `StatementSummary.php:244-248`).
- Znak szczegółu z `TxDtls/CdtDbtInd`, a gdy go brak, z wpisu. Kwota szczegółu z `TxDtls/Amt`; inne warianty kwot (`AmtDtls`) nie są w v1 czytane i dają `amountMinor = null`.
- Data księgowania z `BookgDt/Dt`, a gdy jest tylko `DtTm`, jego część z datą dokładnie tak, jak w pliku, bez przeliczania stref. [do potwierdzenia: odrzucona alternatywa — przeliczenie na strefę serwera, niedeterministyczne między instalacjami; dzisiejszy import robi to w kleju przez `dol_mktime`, `BankImport.class.php:942`.]
- Salda: `Bal` typu `OPBD` i `CLBD` ze znakiem z własnego `CdtDbtInd`, jak `StatementSummary::extractBalances()` (`StatementSummary.php:124`); camt.054 ma oba `null`.
- **Model kanoniczny w v1 nie zawiera nazwy ani IBAN kontrahenta ani tekstu tytułu płatności.** (Nieaktualne: nazwa i tytuł od W-7, §31; rachunek kontrahenta i `BkTxCd` od H2-W1, §35 — wszystko tylko w pamięci, poza `toArray()`.) [do potwierdzenia] Powód: parowanie ich nie używa, a ich odczyt zależny od kierunku jest dziś wpleciony w `EntryPlan::planXmlEntry()` (`EntryPlan.php:74-116`); skopiowanie go złamałoby zasadę bez duplikacji, a wydzielenie zmienia ścieżkę importu. Odrzucona alternatywa: pełny model z kontrahentem już teraz. Teksty do wyświetlenia ustala D3 część 2.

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
- `missingInLedger`: `bankIdentity`, `level`, `amountMinor`, `flags` (np. `batch_details_unusable`, `strong_id_contradiction`, `strong_id_repeated_no_candidate`, `explained`);
- `missingInStatement`, `inTransit`, `reconciledElsewhere`: `ledgerLineId`, `amountMinor`; dwie pierwsze także `flags` (D18: `strong_id_contradiction`, `strong_id_repeated_no_candidate`);
- `excluded`: `bankIdentity`, `reason` (`not_booked`, `currency_mismatch`, `zero_amount`);
- `batches`: `bankIdentity` wpisu, `state` (`batch_complete` \| `batch_partial`), liczba szczegółów i liczba sparowanych;
- `bridge`: wynik `ReconciliationBridge` albo `null`, gdy brak salda Dolibarra lub salda zamknięcia.

Kolejność działania silnika (stała): odrzucenie pozycji wykluczonych; zastosowanie obowiązujących decyzji z kontrolą migawek (`stale_assignment`); wykrycie duplikatów referencji banku (`AcctSvcrRef`; identyfikatory powtarzalne tylko zawężają kandydatów, §7.4); przebieg na poziomie wpisu (kandydaci R1–R7, sprzeczności identyfikatorów, rozstrzyganie przez `strong_id`, R8–R9); przebieg na poziomie szczegółów (§9.2); klasyfikacja pozostałych linii (§8); mostek.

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
| `IbanPseudonymizer` | HMAC rachunku kontrahenta | w części 1 nieużywany (model nie niesie IBAN kontrahenta); w części 2 do ewentualnego porównania rachunku; od H2-W1 (§35) `canonicalize()` daje postać kanoniczną rachunku kontrahenta w pamięci |
| `BankImport::loadXml()` | bezpieczne wczytanie XML w kleju | `CamtParser` powtarza kilka wierszy wczytania (`LIBXML_NONET`, usunięcie przestrzeni nazw). Przełączenie `loadXml()` na wspólny kod to zmiana ścieżki importu: razem z P7 |
| `BankImport::MAX_FILE_SIZE` | limit wysyłki pliku (10 MiB) | `CamtParser::MAX_CONTENT_BYTES` jest **kopią tej wartości** (`10 * 1024 * 1024`): świadomy, zapisany dług (G2-3). `BankImport` jest sprzężony z Dolibarrem i nie da się go wczytać w czystej klasie; jedno źródło prawdy dla obu limitów powstanie razem z P7 |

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
| UZG-27 | `account_match`: plik innego rachunku albo innej waluty niż wybrany rachunek Dolibarra jest odrzucany przed parowaniem; identyfikator rachunku (IBAN albo `Othr/Id`) nie trafia do bazy ani do logu | I | 2 |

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
| UZG-41 | Identyfikatory powtarzalne (P13, §7.4): powtórzony `EndToEndId` albo referencja strukturalna nie jest konfliktem; para po atrybutach przy jednym kandydacie, grupa niejednoznaczna przy kilku; `AcctSvcrRef` bez zmian. Kryteria szczegółowe P13-1 do P13-9 w §20.1 | J | 1 |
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
| Fikstury fikcyjne: camt.053.001.04, camt.053.001.08 z paczką, camt.054 w obu wersjach, wyciąg wielowalutowy, plik z `DOCTYPE`, plik uszkodzony; wszystkie z poprawnymi saldami i sumami | UZG-10 do UZG-25, UZG-58 | jest: `tests/fixtures/reconcile/` (D3 część 1) |
| `CamtFixtureBuilder` w `tests/`: buduje XML z listy wpisów i sam wylicza salda oraz podsumowanie, z możliwością celowego zepsucia jednego pola | kontrole i parser | jest: `tests/Support/CamtFixtureBuilder.php` |
| `LedgerLineBuilder`, `MatchInputBuilder` w `tests/` | silnik | jest, w jednej klasie: `tests/Support/MatchInputBuilder.php` |
| Test kontraktowy przeglądający źródła pod kątem zakazanych wywołań i zapytań (UZG-03) | niezmiennik §3 | jest dla czystych klas: `tests/Unit/Reconcile/ReconcilePurityContractTest.php`; dla kleju w części 2 |
| Jednorazowy Dolibarr 24.0.4 z bazą i modułem, uruchamiany skryptem; izolowana baza na przebieg | wszystkie I | jest od 2026-12-18: `tests/harness/` (§23); baza świeża przy każdym `up.sh`, wspólna dla przebiegów do następnego `up.sh` |
| `FinancialSnapshot`: liczby wierszy i sumy kwot tabel finansowych przed i po (§15, R2-B1) | UZG-02, UZG-69 | jest od 2026-12-18: `tests/Support/Integration/FinancialSnapshot.php`, z sumą kontrolną tabeli (§23) |
| Test end-to-end natywnego ekranu (żądania HTTP z sesją albo przeglądarka) | UZG-64 do UZG-66 | brak; wybór narzędzia to nowa zależność, decyzja właściciela (P8) |
| Analiza statyczna i formater w `composer.json` | definicja ukończenia | brak (jest tylko PHPUnit) |
| CI uruchamiające testy jednostkowe | wszystkie J | jest: `.github/workflows/ci.yml` (testy integracyjne od §37 także) |

D3 część 1 potrzebuje z tej listy tylko czterech pierwszych pozycji i buduje je sama.

## 14. D0a: usunięcie IBAN z notatek (nowe notatki: zrobione, §21; istniejące: otwarte)

**Stan 2026-12-18:** D0a domknięty poza B-4 (czyszczenie istniejących notatek, przyrost nadzorowany): §24. **Stan 2026-12-17:** część „nowe notatki” zaimplementowana w trybie max za wyraźną zgodą właściciela na tę jedną zmianę ścieżki zapisu (kolejka `melody-meads-ops/kolejki/2026-12-17-tryb-max-2.md`, odpowiedź 1); kryteria, Red i bramki w §21. Tabela niżej opisuje stan **sprzed** zmiany. Czyszczenie istniejących notatek (ręczna akcja administratora, §16a) i los `Sammlerreferenz=`/`GlaeubigerId=` pozostają otwarte.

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

Do decyzji właściciela (P9): co z notatkami już zapisanymi w `llx_bank.note` (jednorazowe czyszczenie wzorca `CounterpartyIBAN=...` to modyfikacja opublikowanych danych w tabeli rdzenia; propozycja: udokumentowana, ręcznie uruchamiana akcja administratora z podglądem liczby wierszy, nigdy automatycznie przy aktualizacji) oraz czy pola CSV `Sammlerreferenz=` i `GlaeubigerId=` zostają. Druga część D0a (`phpmin`) **zrobiona** (część bezpieczna, bez zmiany zachowania): deskryptor deklarował 7.4 (`modBankImport.class.php:47`), a kod wymaga PHP 8.0 (typ unia `int|float|string`, `ImportKey.php:51`; `php -l` na php:7.4 daje błąd składni, na php:8.0 i php:8.1 wszystkie pliki `core/`, `admin/`, `import.php`, w tym `core/class/Reconcile/`, przechodzą; w kodzie nie ma składni ani funkcji 8.1+). Teraz `phpmin = array(8, 0)`, `composer.json` `require.php >=8.0`, `build/module_descriptor.json`, README, INSTALL, SETUP_GUIDE i pliki językowe. Zostaje część IBAN w notatkach, czeka na właściciela (P9). Bramka 2 (`phpmin`): 0 wysokich; średnie — testy (phpunit 10.5) wymagają PHP 8.1, więc minimum 8.0 sprawdzone tylko lintem: zapisane, decyzja właściciela (phpunit 9.6 lub przebieg na 8.0); niskie — nieaktualny komentarz o przecinku w `BankImport.class.php` poprawiony; info — brak cech 8.1+, deklaracje spójne, lock bez niepowiązanych zmian, wersja modułu bez zmian.

## 15. Testy odbiorcze R2-B1 do R2-B4

**[do potwierdzenia]** W dokumentach R2 dostępnych tej nocy próby R2-B1 do R2-B4 są wymienione tylko z nazwy, razem z trzema wymaganiami: liczby i kwoty płatności, ruchów i dekretów bez zmian przed i po; powtórzenie po ręcznym uzupełnieniu wykrywa istniejący ruch; przy niejednoznaczności oba dowody zostają, a sprawa jest otwarta. Poniższe definicje są propozycją rozpisaną z tych wymagań; czwarta próba (blokada) pochodzi z decyzji o blokadzie serwerowej. Właściciel potwierdza przydział numerów (P10).

Wszystkie próby: jednorazowy Dolibarr 24.0.4 albo odizolowana kopia, dane fikcyjne w repozytorium (na kopii z prawdziwymi danymi wynik zapisuje się poza repozytorium, bez danych).

| Próba | Przebieg | Zaliczona, gdy |
| --- | --- | --- |
| **R2-B1 Zero zapisów finansowych** | Migawka przed. Pełny przebieg w trybie `reconcile`: wczytanie camt.053 i camt.054, kontrole, parowanie, przyjęcie par, decyzja ręczna, odrzucenie, cofnięcie, ponowne wczytanie tego samego pliku, otwarcie odsyłacza do natywnego ekranu bez naciskania „Uzgodnij”. Migawka po. | Liczba wierszy i suma kwot bez zmian w `llx_bank` (osobno: wszystkie, `rappro = 1`, z niepustym `num_releve`), `llx_bank_url`, `llx_paiement`, `llx_paiement_facture`, `llx_paiementfourn`, `llx_paiementfourn_facturefourn`, `llx_payment_various`, `llx_accounting_bookkeeping`, `llx_category_bankline`; saldo każdego rachunku bez zmian; największy `rowid` w `llx_bank` bez zmian. Zmieniły się wyłącznie tabele `llx_bankimport_*` i katalog dokumentów modułu. |
| **R2-B2 Powtórzenie po ręcznym uzupełnieniu** | Wyciąg z wpisem bez linii w Dolibarrze: wynik pokazuje brak. Człowiek dodaje linię zwykłym ekranem Dolibarra. Ponowne przeliczenie tego samego dowodu, a potem wczytanie nakładającego się eksportu z tym samym wpisem. | Po uzupełnieniu wpis ma propozycję pary z dodaną linią, brak znika; moduł nie utworzył żadnej linii (R2-B1 nadal spełnione); nakładający się eksport nie tworzy drugiego wpisu ani drugiej pary; wcześniejsze decyzje pozostają. |
| **R2-B3 Niejednoznaczność i konflikt** | (a) Dwie linie o tej samej kwocie w oknie dat i jeden wpis. (b) Wpis z referencją RF zgodną z linią o innej kwocie (nadpłata 120 wobec 100). (c) Ten sam `AcctSvcrRef` na dwóch liniach. (d) Wariant P13 (§7.4): ta sama RF albo `EndToEndId` na dwóch liniach o tej samej kwocie w oknie dat i jeden wpis. | W żadnym przypadku nie ma pary (w (d) grupa niejednoznaczna, nie konflikt; gdyby atrybutami pasowała tylko jedna z linii, powstałaby zwykła para); oba dowody (wpis i każda linia) są widoczne jako otwarte z nazwanym powodem; nic nie zostało usunięte ani wybrane automatycznie; po decyzji ręcznej dla (a) pozostała linia jest w brakach. |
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
| P13 | Reguła duplikatów silnych identyfikatorów (§7.4) dotyczy też identyfikatorów, które uczciwie się powtarzają: `EndToEndId` stałego zlecenia co miesiąc, referencja RF faktury płaconej w ratach. Dziś każda taka para pozycji trafia do konfliktu `strong_id_duplicate_bank` albo `strong_id_duplicate_ledger` i nie paruje się nawet po atrybutach (zgłoszenie B1-4, §18.5). Czy tak ma zostać? | zostawić dla `AcctSvcrRef`; dla `EndToEndId` i referencji strukturalnej rozważyć: powtórzenie odbiera identyfikatorowi moc rozstrzygania, ale nie blokuje pary po atrybutach. Decyzja po próbie na danych **Rozstrzygnięte 2026-12-17 (§16a) i zaimplementowane (§20).** |

## 16a. Decyzje właściciela (2026-12-17)

Właściciel przyjął rekomendacje sesji z 17.12.2026 dla poniższych pozycji. Pozostałe pytania z §16 i decyzje z §17 pkt 1–14 zostają otwarte.

| Pozycja | Decyzja | Powód |
| --- | --- | --- |
| §12.5, UZG-19 | **Tak**: `RemittanceRef::parseTxDtls()` i odczyt referencji strukturalnej w `CamtParser::detail()`. Osobny, nadzorowany przyrost `deep` z testem, że wynik importu (`writePlan()`) się nie zmienia. | RF to najsilniejszy identyfikator faktur T (K1) i faktur QR (E1); bez niej parowanie tylko po kwocie i dacie. |
| P2 | **Zablokowane w v1**: zmiana trybu `reconcile → import` niemożliwa. | Import deduplikuje tylko po kluczu importu; linie wpisane ręcznie zostałyby zdublowane. Przy zamknięciu 2026 zapisy robi człowiek (A5). |
| P6 | **Kierunek schematu z §11 przyjęty; budowa dopiero po N1** (osobny przyrost `deep`), razem z naprawą zapisu „usuń i wstaw” sald. | Schemat ma wynikać z prawdziwych plików (P3: stabilność `AcctSvcrRef`, dopięcie camt.054); budowa przed N1 grozi migracją wydanych danych. |
| P13 | **Powtarzający się `EndToEndId` albo referencja strukturalna zawęża kandydatów; konflikt dopiero, gdy po atrybutach (R1–R7) zostaje więcej niż jeden kandydat.** Dla `AcctSvcrRef` reguła duplikatów z §7.4 bez zmian. | Inaczej comiesięczne zlecenie stałe i raty z jedną RF (dopuszczone w T, i52c) nigdy się nie parują; reguła zachowuje ostrożność bez karania zwykłych przypadków. |
| D1–D29 (§18.2) | **Przyjęte w całości**; D5 (kwoty z nadmiarowymi zerami jako `invalid_amount`) sprawdzić na plikach banku w N1 (rozstrzygnięte decyzją W-9, §26.3). | Decyzje zachowawcze, z alternatywami; kontrola krzyżowa §18.9 bez rozbieżności. |
| D0a, P9 (IBAN) | **Usunąć jawny IBAN z nowych notatek; istniejące notatki czyścić wyłącznie ręcznie wywoływaną akcją administratora z podglądem liczby wierszy**, nigdy automatycznie przy aktualizacji. Los pól `Sammlerreferenz=` i `GlaeubigerId=` otwarty. | Moduł publiczny, IBAN trafia też do logów; automatyczne czyszczenie zmieniałoby po cichu dane w tabeli rdzenia. Zmiana ścieżki zapisu: przyrost nadzorowany. |
| Minimum PHP 8.0 | **phpunit 10.5 zostaje; w CI dochodzi kontrola składni (`php -l`) na PHP 8.0.** | Tańsze niż cofanie phpunit; minimum wynika ze składni. |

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
12. `RemittanceRef::parseTxDtls()` jako jedyna zmiana istniejącego kodu (§12.5) — przyjęte przez właściciela 2026-12-17 i zrobione (§19).
13. Tożsamość wpisu oparta na `AcctSvcrRef`, z zapasową tożsamością złożoną (§12.4).
14. Definicje R2-B1 do R2-B4 (§15).
15. Decyzje D1–D29 podjęte przy implementacji D3 część 1 (§18.2), w tym symetryczny mostek sald (D17) i znaczenie „dokładnie raz” dla konfliktów (D12).
16. Decyzje D30–D35 podjęte przy implementacji reguły P13 (§20.2).
17. Decyzja D36 (§21.1): w miejscu IBAN w notatce nie zostaje nic (ani pseudonim, ani końcówka numeru).

## 18. D3 część 1: stan, decyzje, dowody (2026-12-16, tryb max, bez nadzoru)

**Stan: zaimplementowana, zielona, zatwierdzona w `9ff6a73`.** Bramka 1 (przegląd w sesji) wykonana, zgłoszenia w §18.5. Bramka 2 (niezależny recenzent Opus, uruchomiony przez sesję główną) wykonana: bez zgłoszeń wysokich, zgłoszenia i ich status w §18.8. Zakres: wyłącznie nowe pliki; żaden istniejący plik kodu, SQL ani `composer.json` nie został zmieniony.

### 18.1 Co powstało

Kod, `core/class/Reconcile/` (przestrzeń `BankImport\Reconcile`, każdy plik wczytuje zależności przez `require_once`):

| Plik | Rola | § |
| --- | --- | --- |
| `Money.php` | zapis dziesiętny → jednostki minimalne, wykładniki walut | 12.1 |
| `CalendarDate.php` | walidacja daty, część z datą z `ISODateTime`, numer dnia (bez zegara i stref) | 12, 12.2 |
| `ImmutableProperties.php` | cecha: prywatne pola czytane jak właściwości, bez zapisu | 12.2 |
| `CanonicalDocument.php`, `CanonicalStatement.php`, `DeclaredSummary.php`, `CanonicalEntry.php`, `CanonicalDetail.php` | model kanoniczny | 12.2 |
| `CamtParser.php`, `CamtParseResult.php` | parser camt.053/.054 w wersjach .04 i .08 | 12.2 |
| `StatementChecks.php` | kontrole wyciągu, `isBlocking()`, `continuity()` przez `StatementContinuity::check()` | 6, 12.3 |
| `EntryIdentity.php` | tożsamość wpisu i szczegółu | 12.4 |
| `CamtDetailLinker.php`, `DetailLinkResult.php` | dopinanie camt.054 | 9.3, 12.4 |
| `StrongIds.php`, `LedgerLine.php`, `PriorAssignment.php`, `MatchRules.php`, `MatchInput.php`, `MatchResult.php` | wejście i wynik silnika | 12.6 |
| `ReconcileEngine.php` | silnik parowania | 7–9, 12.6 |
| `ManualDecisionValidator.php`, `ReconciliationBridge.php`, `AccountModePolicy.php` | klasy dodatkowe | 12.6 |

Testy i harness: `tests/Unit/Reconcile/` (18 plików), `tests/Support/CamtFixtureBuilder.php`, `tests/Support/MatchInputBuilder.php` (łączy role `LedgerLineBuilder` i `MatchInputBuilder` z §13.7), fikstury `tests/fixtures/reconcile/` (camt.053 styczeń w .04 i .08: paczka z trzema `TxDtls`, opłata, przelew własny, zwrot, nadpłata 120 wobec 100, dwa identyczne wpływy, księgowanie zbiorcze; camt.054 do paczki w .04 i .08; wyciąg wielowalutowy; plik z `DOCTYPE` i encjami zewnętrznymi; plik uszkodzony). Wszystkie dane fikcyjne; IBAN z poprawną sumą kontrolną i nieistniejącym numerem rozliczeniowym.

### 18.2 Decyzje [do potwierdzenia] podjęte przy implementacji

Każda jest odwracalna (czysty kod bez danych trwałych). Powód i odrzucona alternatywa w każdym wierszu.

| Nr | Decyzja | Powód | Odrzucona alternatywa |
| --- | --- | --- | --- |
| D1 | `CanonicalEntry` ma dodatkowe pole `creditDebit` (`CRDT` \| `DBIT`) | wpis o kwocie 0 nie ma znaku, a `credit_count` i `debit_count` muszą go zaliczyć do właściwej strony | wnioskowanie ze znaku kwoty (zero zawsze jako uznanie) |
| D2 | `CanonicalStatement::toArray()` **nie zawiera** `accountIban`; pole jest dostępne tylko jako właściwość w pamięci | `toArray()` jest postacią do zapisu, porównań i wyświetlania; IBAN nie może trafić do bazy ani logu (§11, UZG-63) | pełny `toArray()` i poleganie na dyscyplinie kleju |
| D3 | `Stmt/Id` i `Acct/Ccy` są obowiązkowe (`missing_mandatory`); bez waluty rachunku reszta wyciągu nie jest czytana | bez waluty nie da się policzyć żadnej kwoty; zgadywanie waluty z sald to wartość domyślna, której UZG-16 zabrania | waluta z pierwszego `Bal` albo pierwszego wpisu |
| D4 | Dodatkowe kody błędów parsera: `too_large` (`MAX_CONTENT_BYTES` = 10 MiB), `invalid_number` (liczność nie będąca 1–15 cyframi), `currency_mismatch` (saldo w innej walucie niż rachunek); lista błędów ograniczona do `MAX_ERRORS` = 50 | plik niezaufany; §12.2 mówi „co najmniej” | brak limitów (lista błędów rosnąca z plikiem) |
| D5 | Kwota i suma z większą liczbą miejsc niż wykładnik waluty to `invalid_amount`, także gdy nadmiarowe cyfry są zerami (`"681.250"` w CHF) | dosłowne §12.1; ścisłość jest odwracalna, poluzowanie po cichu nie | przyjmowanie zer końcowych. **Zmienione 2026-12-19 decyzją właściciela W-9: zera końcowe przyjmowane, cyfry niezerowe odrzucane (§26.3); co do zer nic nie zostaje do sprawdzenia.** Pierwotna uwaga (P3): `TxsSummry/Sum` ma w ISO typ `DecimalNumber` i bank może pisać więcej miejsc |
| D6 | Status wpisu czytany jednym odczytem dla obu wersji: `Sts/Cd`, potem `Sts/Prtry`, potem tekst `Sts` bez elementów | ta sama treść ma dawać ten sam model (UZG-10); `Prtry` jest dozwolonym wariantem w .08 | osobny odczyt dla każdej wersji |
| D7 | Kontrole liczone dla wpisu (`detail_sum`, `batch_count`, `entry_currency`, `entry_status`) dają rekord dla każdego wpisu, który nie jest `ok` (`ref` = `AcctSvcrRef`, `detail` = `entry_index=N`), a gdy takich nie ma, jeden rekord zbiorczy. `detail` to kod, nie zdanie | wynik musi wskazać wpis (UZG-23); teksty należą do plików językowych (część 2) | jeden rekord na kontrolę z listą w `detail` |
| D8 | `StatementChecks::continuity()` zwraca rekordy kontroli (`continuity`, `expected`/`actual` w jednostkach minimalnych), nie surowe luki | jeden kształt dla wszystkich kontroli (§6) | zwrot wyniku `StatementContinuity::check()` bez zmian |
| D9 | Tożsamość: `AcctSvcrRef` powtórzony w jednym wyciągu nie jest używany (wpis dostaje tożsamość złożoną, do której wchodzi też referencja); to samo dla referencji szczegółu powtórzonej we wpisie. Skrót liczony z JSON listy pól | dwa wpisy nie mogą skleić się w jedną tożsamość; JSON jednoznacznie rozgranicza pola | skrót z pól połączonych separatorem |
| D10 | Dopinanie camt.054: rachunek porównywany polami `accountIban` i `accountCurrency` obu plików (dwa razy `null` też jest zgodnością, bo `account_match` robi klej; od §26 rachunek przez `sameAccountAs()`, czyli IBAN i `Othr/Id`); ten sam wpis w nakładających się eksportach (trafienie referencją banku, każde w innym wyciągu) to jedno trafienie i szczegóły trafiają do obu; awizo o szczegółach identycznych z własnymi szczegółami wpisu to „niedopięte” z powodem `target_has_details`, nie konflikt; dwa awiza do jednego wpisu to dwa razy `ambiguous_match` | §9.3 wymaga jednoznaczności i mówi o konflikcie tylko przy rozbieżności | odmowa dopięcia przy nakładających się eksportach |
| D11 | Relację silnych identyfikatorów rozstrzyga **pierwszy w kolejności pierwszeństwa rodzaj, który niosą obie strony**: wspólna wartość to zgodność, brak wspólnej to sprzeczność; niższy rodzaj nie uchyla wyższego | §7.4 podaje kolejność pierwszeństwa, ale nie mówi, co gdy rodzaje się różnią | zgodność dowolnego rodzaju wystarcza (sprzeczna referencja banku przegrałaby z `EndToEndId`) |
| D12 | Konflikt zamyka obie strony: pozycja i linia z konfliktu nie są kandydatami dla nikogo i **nie powtarzają się w brakach**. Własność UZG-40 brzmi: każda pozycja i linia jest w dokładnie jednej kategorii; wyjątkiem są `stale_assignment` i `competing_assignment`, które opisują decyzję, a jej strony wracają do zwykłego parowania | „obie strony otwarte” (§7.4) i „dokładnie raz” (UZG-40) naraz | pozycja w konflikcie i jednocześnie w brakach (podwójne liczenie w mostku) |
| D13 | Dodatkowe typy konfliktów: `competing_assignment` (dwie decyzje sięgają po tę samą stronę; stosowana jest wcześniejsza według `decisionId`) i `identity_attribute_mismatch` (ta sama tożsamość w dwóch wyciągach z inną kwotą, datą albo walutą) | sytuacje możliwe na wejściu, których §7.4 nie nazywa; silnik nie może ich rozstrzygać po cichu | wyjątek albo wybór pierwszej |
| D14 | `excluded` obejmuje też linie Dolibarra: `entity_mismatch`, `account_mismatch`, `currency_mismatch` (R1–R3), `zero_amount`, `before_period` (linia sprzed okresu bez pary). Rekord: `bankIdentity`, `level`, `ledgerLineId`, `reason` | każda linia z wejścia ma być w wyniku dokładnie raz; linia sprzed okresu nie jest brakiem tego okresu (§8) | pomijanie takich linii w wyniku |
| D15 | `reconciledElsewhere` = linia z `rappro = 1` bez pary w tym przeliczeniu, bez porównywania numeru wyciągu, oraz linia związana decyzją z pozycją banku spoza wczytanych wyciągów | silnik nie zna proponowanego numeru wyciągu (to dane kleju, §10) | pole numeru w `MatchRules` |
| D16 | W drodze: `dateo` późniejsze niż `periodTo − transitDays` (ostatnie `transitDays` dni okresu albo po nim) | dosłowne §8; `transitDays = 0` zostawia w drodze tylko linie po końcu okresu | granica włącznie z dniem `periodTo − transitDays` |
| D17 | **Mostek sald liczy obie strony symetrycznie:** po stronie Dolibarra braki, pozycje w drodze **oraz linie z grup niejednoznacznych i konfliktów**; para, której jedna strona wypada po dniu końca okresu, wnosi tę stronę, która mieści się w okresie. `differenceMinor` = saldo Dolibarra − saldo oczekiwane | wzór z §8 wymienia niejednoznaczne i konflikty tylko po stronie banku; wtedy grupa „jeden wpis, dwie linie” dawałaby stałą różnicę niewyjaśnioną. Test własności dowodzi zamknięcia mostka na 200 generowanych scenariuszach | dosłowny wzór z §8 |
| D18 | Paczki: wpis rozwinięty, w którym żaden szczegół nie znalazł pary, grupy ani konfliktu, wraca do wyniku jako jeden wpis; szczegół o kwocie 0 jest wykluczany; rekord `batches` powstaje, gdy co najmniej jeden szczegół ma parę; `missingInLedger` ma pole `entryIdentity`, `missingInStatement` i `inTransit` mają `flags`, `pairs` ma `decisionId` | „nigdy obie” (§9.2) i czytelność braku | N wierszy braków dla paczki bez żadnej pary |
| D19 | Decyzje: części o tym samym `decisionId` tworzą jedną decyzję (tak klej podaje „kilka pozycji banku z jedną linią”); decyzja bez linii, wiele-do-wielu albo o niezgodnych sumach to `stale_assignment`; podstawa pary `accept` jest liczona od nowa (`strong_id` albo `attributes`); decyzja na pozycji wykluczonej to `stale_assignment` | `PriorAssignment` z §12.6 ma jedno `bankIdentity`; pieniądze: para potwierdzona nigdy nie może mieć różnych sum | osobna klasa dla grup |
| D20 | Klucz rachunku w tożsamości to tekst `accountId` z `MatchInput`; `MatchInput` odrzuca wyciągi o różnych `accountIban` (`mixed_accounts`; od §26 także o różnym `Othr/Id`, `sameAccountAs()`) | druga zapora zgodności rachunku obok `account_match` kleju | zaufanie do kleju |
| D21 | `ManualDecisionValidator`: pozycja banku to tablica `identity`, `entity`, `accountId`, `currency`, `amountMinor`; `explained` dotyczy jednej pozycji banku; `revoke` daje `unknown_type` (istnienie cofanej decyzji sprawdza klej); `accept` nie sprawdza okna dat (aktualność propozycji klej potwierdza ponownym przeliczeniem) | sygnatura z §12.6 nie niesie reguł ani celu cofnięcia | rozszerzenie sygnatury |
| D22 | Niezmienność modelu przez cechę `ImmutableProperties` (`__get`, zapis rzuca wyjątek) zamiast `readonly` | składnia nie nowsza niż PHP 8.0 (§12) | kilkadziesiąt metod odczytu; pola publiczne bez ochrony |
| D23 | `StrongIds::PLACEHOLDERS` zawiera tylko `NOTPROVIDED`; `AccountModePolicy` ma dodatkowo `normalize()` | dosłowne §7.4; jedna definicja „nieznane = unset” | dopisanie innych wartości zastępczych bez danych banku |
| D25 | Kwota w jednostkach minimalnych ma najwyżej 12 cyfr (`Money::MAX_MINOR` = 999 999 999 999, czyli niecałe 10 mld w walucie o dwóch miejscach); większa to `invalid_amount` w parserze i wyjątek `amount_out_of_range` w konstruktorach modelu i `LedgerLine` (G2-2) | żadna suma nie może przepełnić 64-bitowego int i przejść po cichu na float: do przepełnienia trzeba ponad 9 mln pozycji o największej kwocie, a plik 10 MiB nie pomieści miliona wpisów | sumowanie z kontrolą przepełnienia w każdym miejscu (więcej kodu przy tej samej gwarancji); dotychczasowe 15 cyfr części całkowitej |
| D26 | Waluty o czterech miejscach (`CLF`, `UYW`) są odrzucane jako nieobsługiwane (`Money::UNSUPPORTED_CURRENCIES`; w parserze `invalid_amount`) (G2-11) | domyślny wykładnik 2 po cichu zmieniałby ich kwoty | wykładnik 4 w tabeli wyjątków (nikt tego nie potrzebuje; kontrola ciągłości i tak nie rozróżnia tak małych jednostek) |
| D27 | Mostek sald powstaje tylko wtedy, gdy ostatni wyciąg kończy się dokładnie w dniu `rules.periodTo`; inaczej `bridge = null`, a nowe pole `MatchResult::bridgeUnavailableReason` podaje powód: `period_end_mismatch`, `no_ledger_balance` albo `no_closing_balance` (G2-8) | saldo zamknięcia z innego dnia nie jest saldem banku na dzień, na który klej podał saldo Dolibarra; różnica mostka nic by wtedy nie znaczyła | mostek mimo różnicy dat z ostrzeżeniem |
| D28 | Części decyzji o tym samym `decisionId`, które różnią się typem albo migawką tej samej linii, dają `stale_assignment` i nic z nich nie jest stosowane (G2-7) | niespójny rejestr nie może być scalany po cichu | typ i migawka pierwszej części |
| D29 | Silny identyfikator z bajtami spoza UTF-8 jest czyszczony bajtowo i zostaje identyfikatorem (G2-9) | gdyby znikał, sprzeczność identyfikatorów przestałaby być widoczna | wyjątek (jedna zepsuta linia Dolibarra zatrzymałaby całe przeliczenie) |
| D24 | `ChangeLog.md` bez punktu | zmiana nie jest widoczna dla użytkownika: nowe klasy nie są wywoływane przez żaden ekran ani przez import; punkt dostanie D3 część 2 | punkt techniczny w dzienniku pisanym słowami użytkownika |

### 18.3 Kryteria akceptacji części 1 i ich testy

Każde kryterium z kolumny „Część 1” w §13 ma test z identyfikatorem w nazwie (`test_uzgNN_...`) w `tests/Unit/Reconcile/`:

| Kryteria | Plik testów |
| --- | --- |
| UZG-01 | `AccountModePolicyTest` |
| UZG-03 (czyste klasy) | `ReconcilePurityContractTest` (także: każdy plik ładuje się bez autoloadera) |
| UZG-10 do UZG-13, UZG-17, UZG-18 | `CamtParserTest`, `StatementChecksTest` (fikstury w obu wersjach) |
| UZG-14 | `MoneyTest`, `CamtParserRejectionTest` |
| UZG-15, UZG-16 | `CamtParserRejectionTest` |
| UZG-20 do UZG-26 | `StatementChecksTest` |
| UZG-30 do UZG-33, UZG-38, UZG-39, UZG-50 | `ReconcileEngineMatchingTest` |
| UZG-34, UZG-35, UZG-54 | `ReconcileEngineStrongIdTest`, `ReconcileEngineAssignmentTest` |
| UZG-36, UZG-37 | `ReconcileEngineAssignmentTest` |
| UZG-41 | `ReconcileEngineRepeatedIdTest` (kryteria P13-1 do P13-9, §20.1) |
| UZG-39, UZG-40 | `ReconcileEnginePropertyTest` (200 scenariuszy z deterministycznego generatora) |
| UZG-51 do UZG-53 | `ReconcileEnginePeriodTest`, `ReconciliationBridgeTest` |
| UZG-55 | `ManualDecisionValidatorTest` |
| UZG-56, UZG-57, UZG-59 | `ReconcileEngineBatchTest` |
| UZG-58 | `CamtDetailLinkerTest` |
| UZG-19 | `RemittanceRefParseTxDtlsTest`, `CamtParserStructuredRefTest`, `RemittanceRefImportInvarianceTest` (przyrost §12.5, 2026-12-17, §19) |

### 18.4 Dowody Red

Polecenie i wynik pierwszego uruchomienia każdej grupy testów przed kodem produkcyjnym. Liczby przepisane z wyjścia sesji (plik dziennika z początku nocy nie zachował się w całości).

| Grupa | Polecenie (`vendor/bin/phpunit --no-progress ...`) | Wynik Red |
| --- | --- | --- |
| Money | `tests/Unit/Reconcile/MoneyTest.php` | `Error: Class "BankImport\Reconcile\Money" not found`; Tests: 29, Errors: 11, Failures: 17 |
| AccountModePolicy | `.../AccountModePolicyTest.php` | `Class "BankImport\Reconcile\AccountModePolicy" not found`; Tests: 4, Errors: 4 |
| ReconciliationBridge | `.../ReconciliationBridgeTest.php` | `Class "BankImport\Reconcile\ReconciliationBridge" not found`; Tests: 3, Errors: 3 |
| Parser, pliki poprawne | `.../CamtParserTest.php` | klasa nie istnieje; Tests: 15, Errors: 15 |
| CalendarDate | `.../CalendarDateTest.php` | klasa nie istnieje; Tests: 3, Errors: 3 |
| Parser, odrzucanie (na parserze bez walidacji) | `.../CamtParserRejectionTest.php` | Tests: 38, Errors: 20, Failures: 18 (błędy w `CamtParser.php:47` i `:50`: wyjątek zamiast kodu błędu) |
| StatementChecks | `.../StatementChecksTest.php` | klasa nie istnieje; Tests: 22, Errors: 20, Failures: 1 |
| EntryIdentity | `.../EntryIdentityTest.php` | klasa nie istnieje; Tests: 9, Errors: 9 |
| CamtDetailLinker | `.../CamtDetailLinkerTest.php` | klasa nie istnieje; Tests: 17, Errors: 17 |
| Wejście silnika | `.../MatchInputModelTest.php` | klasy nie istnieją; Tests: 8, Errors: 7, Failures: 1 |
| Silnik, reguły podstawowe | `.../ReconcileEngineMatchingTest.php` | klasa nie istnieje; Tests: 27, Errors: 26 |
| Silnik, silne identyfikatory (silnik bez ich odczytu) | `.../ReconcileEngineStrongIdTest.php` | Tests: 17, Failures: 12 |
| Silnik, decyzje (silnik ich nie stosuje) | `.../ReconcileEngineAssignmentTest.php` | Tests: 12, Failures: 11 |
| Silnik, paczki (brak przebiegu po szczegółach) | `.../ReconcileEngineBatchTest.php` | Tests: 12, Failures: 8 |
| Silnik, okres i mostek | `.../ReconcileEnginePeriodTest.php` | Tests: 13, Failures: 11 |
| Silnik, własności | `.../ReconcileEnginePropertyTest.php` | Tests: 3, Failures: 2 |
| ManualDecisionValidator | `.../ManualDecisionValidatorTest.php` | `Class "BankImport\Reconcile\ManualDecisionValidator" not found`; Tests: 10, Errors: 10 |
| UZG-03, test kontraktowy | `.../ReconcilePurityContractTest.php` z tymczasowym plikiem-sondą `core/class/Reconcile/ZzProbe.php` wywołującym `addline` | `'ZzProbe.php' => ['zapis linii bankowej']`; Tests: 22, Failures: 2; sonda usunięta |
| `mixed_accounts` (z bramki 1) | `.../MatchInputModelTest.php` | `oczekiwano odrzucenia wyciągów dwóch rachunków`; Tests: 9, Failures: 1 |
| Bramka 2: G2-1, G2-2, G2-7, G2-8, G2-9, G2-11 | `tests/Unit/Reconcile` (22 nowe testy i zestawy danych przed zmianą kodu) | Tests: 292, Errors: 8, Failures: 12; m.in. `Call to undefined method BankImport\Reconcile\EntryIdentity::forStatement()`, `Undefined constant BankImport\Reconcile\Money::MAX_MINOR`, przekroczony limit czasu w `test_g2_1_engine_handles_a_large_statement_without_quadratic_identity_cost` |

Uczciwe zastrzeżenia:

- Bramka 2, bez Red: `test_g2_7_parts_of_one_decision_with_different_snapshots_of_the_same_line_are_stale` (przed poprawką wygrywała ostatnia migawka, która w teście i tak była nieaktualna), zestaw danych `G2-11 ... CLF` z kwotą `1.0000` (odrzucany już wcześniej za liczbę miejsc; zestaw `UYW` był czerwony) oraz G2-10, który z założenia utrwala istniejące zachowanie. Pierwsza wersja testu G2-10 była błędna (różnica pięciu jednostek KWD mieści się jeszcze w tolerancji pół centa); poprawiony test, nie kod.

- Silnik powstawał etapami (reguły podstawowe, silne identyfikatory, decyzje, paczki, okres i mostek); testy każdego etapu upadały na silniku z etapu poprzedniego. W grupach etapowych część testów przechodziła od razu, bo opisuje zachowanie „nie powstaje para”, które zachodzi także bez nowej logiki (5 z 17 przy silnych identyfikatorach, 1 z 12 przy decyzjach, 4 z 12 przy paczkach, 2 z 13 przy okresie).
- Test `test_line_bound_to_a_bank_position_outside_the_loaded_statements_is_not_available` był czerwony od etapu decyzji do etapu okresu (lista `reconciledElsewhere` powstaje dopiero tam).
- Bez Red (testy charakteryzujące, zielone przy pierwszym uruchomieniu): `test_decisions_on_two_details_of_one_batch_both_hold`, `test_decision_on_the_whole_entry_after_a_decision_on_its_detail_is_competing`, `test_decision_on_a_detail_of_a_batch_that_does_not_add_up_is_stale`, `test_decision_pointing_at_an_excluded_position_is_stale_not_competing` (dopisane przy podejrzeniu błędu, którego nie było), `test_uzg10_static_fixtures_in_both_versions_give_the_same_model` i `test_static_fixtures_are_internally_consistent` (sprawdzają fikstury na gotowym parserze).
- Test własności dwa razy upadł z winy testu, nie silnika: model salda w teście liczył linię w obcej walucie i saldo zamknięcia z wpisem w obcej walucie; generator nie tworzył paczek z parą. Poprawiony test, nie kod.
- Test kontraktowy po usunięciu sondy upadł jeszcze dwa razy z własnych wad (czytał nazwy klas z komentarzy; wzorzec zegara łapał wywołanie metody `->date(`); poprawiony test, a metoda parsera nazywa się teraz `dateAt()`.

### 18.5 Bramka 1: przegląd w sesji

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| B1-1 | wysoka | XXE: porównanie tekstu z `<!DOCTYPE` nie widzi deklaracji w pliku UTF-16 | **naprawione**: druga zapora na drzewie (`$dom->doctype`), test `test_uzg15_doctype_is_rejected_even_when_the_text_check_cannot_see_it`. Wczytanie bez `LIBXML_NOENT` i `LIBXML_DTDLOAD`, z `LIBXML_NONET`; test kontraktowy zakazuje tych flag i `LIBXML_PARSEHUGE` |
| B1-2 | średnia | Zgodność rachunku: silnik przyjąłby w jednym przeliczeniu wyciągi dwóch rachunków | **naprawione**: `MatchInput` rzuca `mixed_accounts` (kod bez numeru rachunku), test z Red |
| B1-3 | średnia | Decyzja wskazująca pozycję wykluczoną była zgłaszana jako `competing_assignment` | **naprawione**: `stale_assignment`, test |
| B1-4 | średnia | Reguła duplikatów silnych identyfikatorów (§7.4) zamyka w konflikcie operacje, które uczciwie powtarzają identyfikator: stałe zlecenie z tym samym `EndToEndId` co miesiąc, dwie raty jednej faktury z tą samą referencją RF | **naprawione 2026-12-17** według decyzji P13 (§16a): §7.4 i §20 |
| B1-5 | niska | Kandydaci liczeni jako iloczyn pozycji i linii | **naprawione**: indeks linii według kwoty i identyfikatora; 5000 pozycji i 5000 linii to około 2 s |
| B1-6 | niska | `EntryIdentity::of()` przegląda cały wyciąg dla każdego wpisu (kwadratowo; to większość z tych 2 s) | **naprawione po bramce 2 (G2-1)**: `EntryIdentity::forStatement()`, silnik na 5000 pozycji i 5000 linii około 0,1 s |
| B1-7 | niska | Parser buduje drzewo DOM całego pliku: przy 10 MiB zużycie pamięci jest wielokrotnością rozmiaru | otwarte; limit rozmiaru ogranicza skutek |
| B1-8 | niska | `continuity` idzie przez float i tolerancję pół centa istniejącej klasy: w walutach o trzech miejscach różnica jednej jednostki minimalnej nie jest wykrywana | otwarte; wynika z zakazu zmiany `StatementContinuity` |
| B1-9 | niska | Linia z `rappro = 1` bez pary jest poza mostkiem; jeśli uzgodniono ją z późniejszym wyciągiem, mostek pokaże różnicę niewyjaśnioną | otwarte; zgodne z §8 („różnica oznacza pozycje spoza zakresu”) |
| B1-10 | informacja | Brak IBAN w logach: klasy nie logują i nie wypisują niczego (test kontraktowy); wyjątki i błędy parsera niosą stałe kody, ścieżki elementów i numer wiersza, nigdy wartości z pliku (testy); `toArray()` i `json_encode` wyciągu nie zawierają IBAN (test). **Uwaga dla części 2:** `print_r`/`var_dump` obiektu wyciągu pokazałyby pole prywatne `accountIban`; klej nie może zrzucać obiektów modelu do logu | zapisane |
| B1-11 | informacja | Waluta i podmiot: R1–R3 egzekwuje silnik (linie i wpisy), tożsamość zawiera klucz rachunku i walutę, walidator decyzji sprawdza podmiot, rachunek i walutę każdej strony; `account_match` (IBAN pliku wobec rachunku Dolibarra) pozostaje w kleju, zgodnie z §6 | zapisane |
| B1-12 | informacja | Podwójne linie przy ponownym imporcie, uprawnienia, CSRF: nie dotyczy, część 1 nie ma ścieżki zapisu ani punktu wejścia. Ten sam wpis w nakładających się eksportach jest jedną pozycją (testy) | zapisane |
| B1-13 | informacja | `CamtParser::load()` czyści bufor błędów libxml wywołującego (`libxml_clear_errors()`); stan `libxml_use_internal_errors` jest przywracany (test) | zapisane |
| B1-14 | informacja | Duplikacja z `StatementSummary`/`loadXml()` nie wzrosła ponad §12.7: parser czyta przez DOM z przestrzenią nazw, bez wyrażenia regularnego usuwającego `xmlns`; wspólna stała rozmiaru jest powtórzona, bo `BankImport` jest sprzężony z Dolibarrem (opis przy `MAX_CONTENT_BYTES`) | zapisane |

### 18.6 Kontrole

| Kontrola | Wynik |
| --- | --- |
| `vendor/bin/phpunit` (pełny zestaw) | OK, 367 testów, 5337 asercji (75 istniejących bez zmian, 292 nowe z zestawami danych); stan po poprawkach bramki 2 |
| Analiza statyczna | repozytorium jej nie ma (`composer.json`: tylko PHPUnit); zamiast niej `php -l` wszystkich nowych plików: bez błędów |
| Formater | repozytorium go nie ma; nieuruchomiony |
| `git status` | wyłącznie nowe katalogi `core/class/Reconcile/`, `tests/Unit/Reconcile/`, `tests/Support/`, `tests/fixtures/reconcile/` oraz zmiany w `docs/specs/` |
| Instalacja na Dolibarrze | nie dotyczy: bez zmian deskryptora, SQL, uprawnień i hooków |
| Bramka 2 | wykonana przez sesję główną (recenzent Opus, tylko odczyt); zgłoszenia G2-1 do G2-17 w §18.8; po poprawkach pełny zestaw i `php -l` ponownie zielone |

### 18.7 Następny krok

1. Zrobione: commit (`9ff6a73`) i decyzje właściciela z 2026-12-17 (§16a).
2. Zrobione 2026-12-17: przyrost §12.5 (UZG-19, §19).
3. Zrobione 2026-12-17: reguła P13 w silniku (§20).
4. Próba na plikach banku (P3): `Sum` z nadmiarowymi miejscami (D5), klucze dopięcia camt.054, stabilność `AcctSvcrRef`.
5. D3 część 2 (po P6 i P8): klej `ReconcileService`, `account_match`, rejestr, ekran, blokada w `writePlan()` przez `AccountModePolicy`, jedna wartość limitu rozmiaru pliku dla importu i parsera.

### 18.8 Bramka 2: niezależny przegląd jakości

Recenzent Opus, świeży kontekst, tylko odczyt, uruchomiony przez sesję główną na niezatwierdzonym diffie. Zgłoszeń wysokich brak. Numery wierszy w zgłoszeniach odnosiły się do diffu, dlatego tu są nazwy metod.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | średnia | `EntryIdentity::of()` wołane dla każdego wpisu przegląda cały wyciąg (kwadratowo) | **naprawione**: `EntryIdentity::forStatement()` liczy liczniki referencji i numery kolejne raz na wyciąg; silnik z niego korzysta. Testy: równość z `of()` dla każdej pozycji, 20 000 wpisów i silnik na 12 000 wpisów w limicie czasu |
| G2-2 | średnia | Sumy int mogły się przepełnić (kontrole wyciągu, decyzje i mostek w silniku, walidator) | **naprawione zawężeniem zakresu** (D25): `Money::MAX_MINOR`, kontrola w parserze, w konstruktorach modelu i `LedgerLine` oraz w walidatorze; testy kwot granicznych |
| G2-3 | niska | `CamtParser::MAX_CONTENT_BYTES` jest kopią `BankImport::MAX_FILE_SIZE` | **naprawione w zapisie**: stała jako `10 * 1024 * 1024`, dług zapisany w §12.7 przy P7 |
| G2-4 | niska | Martwe przypisania w `ReconcileEngine::candidates()` i `result()` | **usunięte** |
| G2-5 | niska | `components()` zdejmowało z początku tablicy (`array_shift`, kwadratowo) | **naprawione**: indeks głowy kolejki |
| G2-6 | niska | `CamtDetailLinker::targets()` porównywał wpis awiza z każdym wpisem każdego wyciągu | **naprawione**: indeks według (waluta, kwota, data księgowania); zachowanie bez zmian, istniejące testy |
| G2-7 | niska | Niespójne części decyzji o tym samym `decisionId` były scalane po cichu | **naprawione** (D28): `stale_assignment`, dwa testy |
| G2-8 | niska | Mostek brał saldo zamknięcia ostatniego wyciągu bez sprawdzenia, czy kończy się w `periodTo` | **naprawione** (D27): `bridge = null` z powodem `period_end_mismatch`; każdy brak mostka ma nazwany powód; testy |
| G2-9 | niska | `preg_replace` z flagą `u` zwraca `null` dla złego UTF-8 i identyfikator znikał | **naprawione** (D29), test |
| G2-10 | informacja | `continuity` przez float nie widzi jednostki minimalnej w walutach o trzech miejscach | **utrwalone testem** `test_g2_10_...` (KWD: różnica do czterech jednostek niewidoczna, sześć wykrywane); zmiana wymaga zmiany `StatementContinuity`, czyli decyzji właściciela (B1-8) |
| G2-11 | informacja | Waluty o czterech miejscach (`CLF`, `UYW`) dostawały wykładnik domyślny | **naprawione** (D26): odrzucane jako nieobsługiwane, [do potwierdzenia] |
| G2-12 | informacja | Bezpieczeństwo parsera (DOCTYPE, encje, sieć, limity, brak treści pliku w błędach): bez uwag | zapisane |
| G2-13 | informacja | Determinizm silnika i wyników: bez uwag | zapisane |
| G2-14 | informacja | Ponowne użycie istniejącego kodu zgodne z §12.7 | zapisane |
| G2-15 | informacja | Fikstury: fikcyjne, spójne salda i sumy | zapisane |
| G2-16 | informacja | Ścieżka importu nietknięta | zapisane |
| G2-17 | informacja | `ReconciliationBridge` może zostać osobną klasą | zapisane |

### 18.9 Kontrola krzyżowa z fiksturami melody-meads-ops

2026-12-17, tryb max, wykonawca, bez commita. Pytanie: czy silnik D3 część 1 na fikcyjnym miesiącu z repozytorium operacyjnego (`probki/fikcyjne/`: camt.053 i camt.054 rachunku CHF za 03.2026, eksport linii `llx_bank` Dolibarra 24.0.4, saldo z `Account::solde`) daje wynik zapisany tam w `oczekiwany-wynik-uzgodnienia.md`, przygotowanym niezależnie od kodu według §7–§9.

Przebieg (skrypt poza repozytorium, tylko publiczne API z §12): `CamtParser::parse()` obu plików → `CamtDetailLinker::link()` → `StatementChecks::run()` (żadna kontrola blokująca) → `ReconcileEngine::match()` z `MatchRules(5, 5, 5, 2026-03-01, 2026-03-31)` i saldem Dolibarra na 31.03. Linie z CSV: `id` = „Transaction ID”, `amountMinor` = `Credit` − `Debit` przez `Money::toMinor()` (zera po drugim miejscu postaci `double(24,8)` obcięte przed wywołaniem, bo `toMinor()` słusznie odrzuca nadmiar miejsc; w kleju to rola funkcji zaokrągleń Dolibarra, §12.1), `operationDate` = „Operation date” (`dateo`), `reconciled` = „Reconciled”, `statementNumber` = „Account statement”, `StrongIds` puste.

Wynik: **zero rozbieżności.** Wszystkie 36 pozycji tabeli (19 bankowych z szczegółami paczek, 17 linii) w tej samej kategorii i z tą samą drugą stroną; 12 par (8 wpisów, 4 szczegóły, podstawa `attributes`), grupa niejednoznaczna 2 + 2, 3 `missingInLedger` (szczegół `PF-2603-0006-2` z odwołaniem do wpisu), 2 `missingInStatement`, 1 `inTransit`, `batch_complete` 1, `batch_partial` 1, 0 konfliktów; mostek: CLBD 16 223,35, linie bez pozycji −250,00, pozycje bez linii 757,50, oczekiwane = saldo Dolibarra 15 215,85, różnica 0. Warianty z dokumentu też zgodne: bez camt.054 wpis 505,00 w `missingInLedger`, linia 360,00 w `missingInStatement`, różnica mostka 0; z RF po stronie Dolibarra (RF wstrzyknięte do szczegółów, bo parser zostawia `structuredRef` pusty do decyzji z §12.5) dwie pary `strong_id` i `strong_id_attribute_mismatch`, atrybut `amount`, `deltaMinor` 2000, mostek bez zmian. Kod i testy bez zmian; pełny `vendor/bin/phpunit`: OK (367 testów).

## 19. Przyrost §12.5: referencja strukturalna każdego szczegółu (2026-12-17, nadzorowany)

Decyzja: §16a. Poziom `deep` (ścieżka importu). Stan: **zamknięty**, obie bramki.

### 19.1 Zakres i kryteria

| Kryterium | Weryfikacja |
| --- | --- |
| K-1 `RemittanceRef::parseTxDtls(TxDtls)` zwraca `structured_ref`, `structured_ref_type`, `invoice_ref_token` jednego szczegółu, także drugiego i kolejnego w paczce; szczegół bez `RmtInf` daje same `null` | J: `RemittanceRefParseTxDtlsTest` |
| K-2 `parse(Ntry)` = `parseTxDtls(pierwszy TxDtls)` dla każdego wpisu; sygnatura `parse()` bez zmian | J: `RemittanceRefParseTxDtlsTest`, `RemittanceRefParseTest` bez zmian |
| K-3 Plan importu i wynik `parse()` identyczne jak przed zmianą (UZG-19) | J: `RemittanceRefImportInvarianceTest` — plik wzorcowy `tests/fixtures/remittance/golden-plan-before-12-5.json` wygenerowany z kodu `HEAD` sprzed zmiany (worktree), 6 wpisów: SCOR, QRR, paczka z dwoma szczegółami, opłata bez szczegółów, Swico w `Ustrd` i kilka `Strd`, dwa bloki `NtryDtls` z pustym `Ref`. `planXmlEntry()` to jedyne wejście `writePlan()` zależne od `RemittanceRef`, więc niezmienność planu dowodzi niezmienności zapisu. |
| K-4 `CamtParser` wypełnia te trzy pola każdego `CanonicalDetail` w dokumencie z domyślną przestrzenią nazw i z prefiksem; kolejność szczegółów zgodna także przy dwóch blokach `NtryDtls` i obcym elemencie `TxDtls` między szczegółami | J: `CamtParserStructuredRefTest` |
| K-5 Tryb nadal czysty; `RemittanceRef.php` objęty kontraktem czystości | J: `ReconcilePurityContractTest` (nowa lista `DEPENDENCIES`) |

Poza zakresem: import na żywo nadal czyta referencję tylko z pierwszego szczegółu paczki (bez zmian zachowania). Bez wpisu w `ChangeLog.md`: nic widocznego dla użytkownika (tryb nie ma jeszcze ekranu ani kleju).

### 19.2 Implementacja

- `RemittanceRef`: treść `parse()` przeniesiona do `parseTxDtls()`; `parse()` deleguje `TxDtls[0]` (to samo co dawny dostęp przez właściwość); stała `NO_KEYS` zamiast dwóch kopii pustego wyniku.
- `CamtParser`: `simpleChildren()` daje szczegóły jako SimpleXML w kontekście przestrzeni nazw dokumentu (dostęp przez właściwość w `RemittanceRef` nie widzi elementów z prefiksem); DOM tego samego elementu przez `dom_import_simplexml()`, więc jedna lista, jedno przejście na blok. Bez ponownego parsowania XML. 5000 szczegółów: 0,08 s.

### 19.3 Dowody Red (pokazane właścicielowi przed implementacją)

```
vendor/bin/phpunit --filter 'RemittanceRefParseTxDtls|CamtParserStructuredRef|RemittanceRefImportInvariance'
RemittanceRefParseTxDtlsTest (3×)  Error: Call to undefined method BankImport\RemittanceRef::parseTxDtls()
CamtParserStructuredRefTest (2×)   Failed asserting that two arrays are identical (Expected 'RF18539007547034','SCOR' / Actual null,null)
RemittanceRefImportInvarianceTest  OK (test charakteryzujący, z założenia zielony przed zmianą)
Tests: 6, Assertions: 6, Errors: 3, Failures: 2.
```

Test regresji dwóch bloków i obcego elementu (bramka 2, G2-4) dodany po implementacji jako strażnik; nie miał Red.

### 19.4 Bramki

Bramka 1 (w sesji): koszt kwadratowy pierwszego pomostu (pozycja elementu liczona dla każdego szczegółu) — poprawione na jedno przejście; zgodność `TxDtls[0]` z dawnym dostępem — sprawdzone wzorcem.

Bramka 2 (recenzent Opus, tylko odczyt): 0 wysokich, 0 średnich.

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | niska | docblock `CanonicalDetail` „puste do decyzji” | poprawione |
| G2-2 | niska | nieaktualny komentarz w `CamtParserTest` | poprawione |
| G2-3 | niska | UZG-19 „odłożone” w specyfikacji | poprawione |
| G2-4 | niska | brak testu dwóch bloków `NtryDtls` i obcego `TxDtls` | dodany |
| G2-5 | niska | wzorzec bez dwóch bloków i pustego `Ref` | rozszerzony, wygenerowany z `HEAD` |
| G2-6 | drobne | dwie równoległe listy szczegółów | jedna lista (`dom_import_simplexml`) |
| G2-7 | drobne | kontrakt czystości nie obejmował `RemittanceRef.php` | objęty |
| G2-8 | info | uzasadnienie „plan = wejście `writePlan()`” | zapisane w K-3 |

### 19.5 Kontrole

Pełny `vendor/bin/phpunit`: 374 testy OK; `php -l` zmienionych plików czysto. Instalacji na Dolibarrze nie wymaga (bez zmian deskryptora, SQL i uprawnień).

## 20. Przyrost P13: identyfikatory powtarzalne (2026-12-17, tryb max, wykonawca)

Decyzja: §16a (P13). Poziom `deep` (reguła parowania pieniędzy). Stan: **zaimplementowany, zielony, po obu bramkach (§20.4, §20.6); bez commita.** Commit należy do sesji głównej. Zmienione: `core/class/Reconcile/ReconcileEngine.php`, `StrongIds.php`, testy; ścieżka importu, schemat i `composer.json` bez zmian.

### 20.1 Zakres i kryteria

Reguła: §7.4, akapit „Identyfikatory powtarzalne”. Wszystkie kryteria weryfikuje `tests/Unit/Reconcile/ReconcileEngineRepeatedIdTest.php` (J), o ile nie podano inaczej.

| Kryterium | Weryfikacja (test) |
| --- | --- |
| P13-1 Stałe zlecenie: trzy wpisy z tym samym `EndToEndId` w trzech miesiącach i trzy linie dają trzy pary, zero konfliktów; podstawa `strong_id`, gdy linie niosą identyfikator, `attributes`, gdy go nie niosą; linia następnego miesiąca wczytana przez klej jest `in_transit`, nie konfliktem daty | `..._standing_order_with_the_same_end_to_end_id_pairs_month_by_month`, `..._standing_order_pairs_by_attributes_when_the_lines_carry_no_identifier`, `..._next_months_line_with_the_same_identifier_is_in_transit_not_a_conflict` |
| P13-2 Raty jednej faktury: dwie wpłaty różnych kwot z tą samą RF i dwie linie dają dwie pary; tak samo dwa szczegóły jednej paczki (poziom szczegółów, `batch_complete`) | `..._instalments_with_the_same_structured_reference_pair_by_amount`, `..._instalments_in_one_batch_pair_on_the_detail_level` |
| P13-3 Dwie identyczne raty (kwota, data, RF) i dwie linie: zero par, zero konfliktów, jedna grupa niejednoznaczna 2 + 2; nikt nie trafia do braków | `..._two_identical_instalments_are_ambiguous_and_never_paired` |
| P13-4 Ta sama RF na dwóch liniach Dolibarra i jedna pozycja banku: pasująca atrybutami do jednej daje parę (druga linia w brakach), pasująca do obu daje grupę niejednoznaczną | `..._reference_on_two_ledger_lines_pairs_the_one_that_matches_by_attributes`, `..._two_ledger_lines_with_the_reference_matching_one_position_are_ambiguous` |
| P13-5 Zawężanie: linia niosąca powtórzony identyfikator wygrywa z linią bez identyfikatora; linia z inną wartością tego rodzaju jest wykluczona (`strong_id_contradiction`); pozycja z powtórzonym identyfikatorem paruje się po atrybutach z linią bez identyfikatora | `..._prefers_the_line_that_carries_it_over_a_line_without_one`, `..._never_pairs_with_a_line_carrying_another_one`, `..._identifier_repeated_on_the_bank_side_pairs_with_a_line_without_one` |
| P13-6 Identyfikator powtórzony bez kandydata po atrybutach: obie strony w brakach, bez konfliktu niezgodności; identyfikator niepowtórzony nadal daje `strong_id_attribute_mismatch` (nadpłata §9.1), także wobec linii innego rachunku | `..._with_no_attribute_match_leaves_both_sides_missing_without_conflict`, `..._unique_identifier_with_another_amount_is_still_a_conflict`, `..._matching_identifier_on_a_line_of_another_account_is_still_a_conflict`; UZG-35 i UZG-54 w `ReconcileEngineStrongIdTest` bez zmian |
| P13-7 `AcctSvcrRef` zduplikowany po stronie banku albo Dolibarra to nadal `strong_id_duplicate_bank` / `strong_id_duplicate_ledger`, także gdy pozycje dzielą też RF; każdy rodzaj jest albo niepowtarzalny, albo powtarzalny | `ReconcileEngineStrongIdTest::test_uzg35_same_bank_reference_on_two_bank_positions_bars_both_even_from_attribute_pairing`, `...same_bank_reference_on_two_ledger_lines_bars_both`; `..._duplicated_bank_reference_is_still_a_conflict_even_when_the_positions_share_a_repeatable_identifier`, `..._every_kind_is_either_unique_or_repeatable` |
| P13-8 Determinizm i koszt: wynik scenariuszy P13 nie zależy od kolejności linii ani wpisów; UZG-39 i UZG-40 (generator losuje `EndToEndId` z krótkiej listy, więc powtórzenia są w nim częste) oraz zamknięcie mostka zielone; identyfikator powtórzony na 6000 pozycji i 6000 linii nie robi z przebiegu iloczynu | `..._result_does_not_depend_on_input_order`, `ReconcileEnginePropertyTest` (bez zmian), `..._repeated_on_every_position_does_not_make_the_pass_quadratic` |
| P13-9 (bramka 2) Przy powtórzonej RF niepowtórzony `EndToEndId` wspólny pozycji i linii nadal wskazuje operację: inna kwota, data poza oknem i linia innego rachunku dają konflikt. Ten sam powtórzony identyfikator otwarty po obu stronach daje oznaczenie `strong_id_repeated_no_candidate` na obu; otwarty tylko po jednej (linia następnego miesiąca) nie daje | `test_g2_1_unique_lower_kind_still_identifies_when_the_higher_kind_is_repeated_amount`, `..._date`, `..._foreign_line`; `test_g2_3_repeated_identifier_left_open_on_both_sides_is_flagged_on_both`, `test_g2_3_repeated_identifier_open_on_one_side_only_is_not_flagged` |

Poza zakresem: klej dostarczający identyfikatory linii (D3 część 2), ekran, rejestr. Bez wpisu w `ChangeLog.md`: nic widocznego dla użytkownika (silnika nie woła jeszcze żaden ekran).

### 20.2 Implementacja i decyzje [do potwierdzenia]

- `StrongIds`: stałe `UNIQUE_KINDS` (`acct_svcr_ref`) i `REPEATABLE_KINDS` (`structured_ref`, `end_to_end_id`); `key()` (jeden format klucza indeksu, wcześniej sklejany w dwóch miejscach silnika) i `sharedKeys()`.
- **Zależność od zakresu linii:** o tym, czy identyfikator jest powtórzony, decydują linie, które poda klej (D3 część 2, zakres z §8). Ta sama pozycja może dać konflikt niezgodności przy wąskim zakresie i brak z oznaczeniem przy szerszym (B1-P13-3); klej musi podawać zakres stały dla okresu, a D3 część 2 dostaje to jako kryterium.
- `ReconcileEngine`: `duplicateGroups()` przegląda tylko `UNIQUE_KINDS`; `repeatedIds()` liczy nośniki wartości powtarzalnych wśród otwartych pozycji przebiegu i otwartych linii rachunku (te same zbiory, na których działała dawna reguła duplikatów: `bankCarriers()`, `ledgerCarriers()`); w `candidates()` konflikty niezgodności wymagają, żeby zgodność „wskazywała jedną operację” (choć jedna wspólna wartość niepowtórzona, w dowolnym rodzaju: `StrongIds::sharedKeys()` przegląda wszystkie rodzaje, G2-1); `flagRepeatedLeftOpen()` oznacza obie strony, gdy powtórzony identyfikator zostaje otwarty po obu (G2-3); `linesWorthComparing()` nie sięga po linie przez klucz powtórzony. Relacja identyfikatorów (D11), rozstrzyganie przez `strong_id` i R8 bez zmian.

| Nr | Decyzja | Powód | Odrzucona alternatywa |
| --- | --- | --- | --- |
| D30 | Więcej niż jeden kandydat po atrybutach daje **grupę niejednoznaczną**, nie konflikt | dotychczasowa semantyka §7.3 („kilku kandydatów po którejkolwiek stronie”) i test UZG-34 „identyfikator wskazujący dwie pary niczego nie rozstrzyga”; grupa pokazuje obie strony i rozwiązuje ją `manual_pair`; odsyłacz do natywnego ekranu blokują tak samo konflikty i niejednoznaczności (§10) | konflikt `strong_id_duplicate_*` dla takiej grupy (dosłowne brzmienie decyzji „konflikt dopiero, gdy…”) |
| D31 | „Powtórzony” liczy się statycznie na początku przebiegu, wśród otwartych pozycji i otwartych linii rachunku; zgodność identyfikatora powtórzonego przy niezgodnym atrybucie **nie jest konfliktem**, obie strony trafiają do braków | identyfikator powtórzony nie wskazuje operacji: wpis marcowy i linia lutowa stałego zlecenia to nie „ta sama operacja z inną datą”; reguła da się wyjaśnić jednym zdaniem i nie zależy od kolejności zdejmowania par | reguła resztowa: po zdjęciu par, gdy identyfikator zostaje na jednej pozycji i jednej linii, wraca konflikt niezgodności (pokazałby nadpłaconą ratę z różnicą, ale dawałby fałszywe konflikty dat przy brakującym miesiącu) |
| D32 | Kandydat ze zgodnym identyfikatorem powtórzonym zachowuje podstawę `strong_id` i pierwszeństwo przed linią bez identyfikatora | §7.3: podstawa `strong_id` to „zgodny silny identyfikator i R1–R7”; to jest właśnie zawężenie z decyzji P13 | podstawa `attributes` dla każdej pary z identyfikatorem powtórzonym (traci informację, że linia niesie tę RF) |
| D33 | Linie innego podmiotu, rachunku i waluty nie liczą się do powtórzeń; zgodny niepowtórzony identyfikator na takiej linii to nadal `strong_id_attribute_mismatch` | najmniejsza zmiana: dawna reguła duplikatów też ich nie liczyła; RF na obcym rachunku jest sygnałem błędu księgowania | liczenie obcych linii (RF na dwóch rachunkach przestałaby być widoczna) |
| D34 | Pozycja lub linia niosąca kilka wartości jednego rodzaju: konflikt niezgodności obowiązuje, gdy **choć jedna** wspólna wartość nie jest powtórzona | zachowawczo: konflikt zostawia sprawę otwartą | zniesienie konfliktu, gdy którakolwiek wspólna wartość jest powtórzona |
| D35 | Oznaczenie `strong_id_repeated_no_candidate` na obu stronach, gdy ten sam powtórzony identyfikator zostaje otwarty i w banku, i w Dolibarrze (G2-3) | D31 zostawiało nadpłaconą ratę w brakach bez śladu związku z linią; oznaczenie go pokazuje, nie blokując odsyłacza do natywnego ekranu | konflikt (wraca fałszywy konflikt przy brakującym miesiącu stałego zlecenia); oznaczanie każdej otwartej strony z powtórzonym identyfikatorem (szum przy linii następnego miesiąca) |

### 20.3 Dowody Red

Testy napisane przed zmianą kodu, na kodzie z `9705252`:

```
vendor/bin/phpunit --filter ReconcileEngineRepeatedId --testdox
 ✘ P13 standing order with the same end to end id pairs month by month
 ✘ P13 standing order pairs by attributes when the lines carry no identifier
 ✘ P13 next months line with the same identifier is in transit not a conflict
 ✘ P13 instalments with the same structured reference pair by amount
 ✘ P13 instalments in one batch pair on the detail level
 ✘ P13 two identical instalments are ambiguous and never paired
 ✘ P13 reference on two ledger lines pairs the one that matches by attributes
 ✘ P13 two ledger lines with the reference matching one position are ambiguous
 ✘ P13 repeated identifier prefers the line that carries it over a line without one
 ✘ P13 repeated identifier never pairs with a line carrying another one
 ✘ P13 repeated identifier with no attribute match leaves both sides missing without conflict
 ✘ P13 identifier repeated on the bank side pairs with a line without one
 ✔ P13 duplicated bank reference is still a conflict on the bank side
 ✔ P13 duplicated bank reference is still a conflict on the ledger side
 ✔ P13 unique identifier with another amount is still a conflict
 ✘ P13 result does not depend on input order
Tests: 16, Assertions: 24, Failures: 13.
```

Powód każdego upadku jest oczekiwany: zamiast par wynik zawierał `strong_id_duplicate_bank` albo `strong_id_duplicate_ledger` z atrybutem `end_to_end_id` lub `structured_ref` (np. stałe zlecenie: jeden konflikt z trzema pozycjami banku i jeden z liniami 41, 42, 43). Trzy testy zielone to strażnicy zachowania, które ma zostać (`AcctSvcrRef`, nadpłata).

Po implementacji pełny zestaw pokazał dokładnie dwa upadki: testy UZG-35 dawnej reguły (`..._same_id_on_two_bank_positions_bars_both_...` na `EndToEndId`, `..._same_id_on_two_ledger_lines_bars_both` na RF). Zostały przepisane na `AcctSvcrRef` (`..._same_bank_reference_on_two_bank_positions_...`, `..._same_bank_reference_on_two_ledger_lines_bars_both`). Z trzech strażników z listy wyżej strażnik strony Dolibarra został wtedy usunięty jako kopia przepisanego testu, a strażnik strony banku dostał nazwę `..._is_still_a_conflict_even_when_the_positions_share_a_repeatable_identifier` (treść bez zmian); dlatego plik ma dziś inne nazwy niż lista Red.

Drugi cykl (koszt, zgłoszenie B1-P13-1):

```
vendor/bin/phpunit --filter does_not_make_the_pass_quadratic
Failed asserting that 81.01419601 is less than 5.0.
Tests: 1, Assertions: 3, Failures: 1.
```

Po poprawce `linesWorthComparing()`: 0,29 s. Testy dodane po implementacji jako strażnicy, bez Red: `..._every_kind_is_either_unique_or_repeatable`, `..._matching_identifier_on_a_line_of_another_account_is_still_a_conflict`.

Trzeci cykl (bramka 2, G2-1 i G2-3), testy napisane przed poprawką:

```
vendor/bin/phpunit --filter 'test_g2_' --testdox tests/Unit/Reconcile/ReconcileEngineRepeatedIdTest.php
 ✘ G2 1 unique lower kind still identifies when the higher kind is repeated amount
   (oczekiwany strong_id_attribute_mismatch, amount, 100; wynik: conflicts = [])
 ✘ G2 1 unique lower kind still identifies when the higher kind is repeated date
   (oczekiwany strong_id_date_outside_window; wynik: conflicts = [])
 ✘ G2 1 unique lower kind still identifies when the higher kind is repeated foreign line
   (oczekiwany strong_id_attribute_mismatch, account; wynik: conflicts = [])
 ✘ G2 3 repeated identifier left open on both sides is flagged on both
   (oczekiwane flags ['strong_id_repeated_no_candidate']; wynik: [])
 ✔ G2 3 repeated identifier open on one side only is not flagged
Tests: 5, Assertions: 7, Failures: 4.
```

Zielony od początku jest strażnik „linia następnego miesiąca bez oznaczenia”.

### 20.4 Bramka 1: przegląd w sesji

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| B1-P13-1 | średnia | Wydajność: po zniesieniu zapory duplikatów wartość wpisana przez bank na każdej pozycji (i niesiona przez linie) dawała iloczyn pozycji i linii: 6000 × 6000 to 81 s | **naprawione**: klucz powtórzony nie dobiera linii o innej kwocie (nie może dać ani kandydata, ani konfliktu); test z Red |
| B1-P13-2 | niska | Zakres liczenia powtórzeń to jeden przebieg (jak dawna reguła duplikatów): RF na samodzielnym wpisie i na szczególe paczki nie są dla siebie „powtórzeniem”. Gdy jedyna linia z tą RF ma inną kwotę niż samodzielny wpis, przebieg wpisów zgłosi `strong_id_attribute_mismatch` | otwarte; skutek zachowawczy (konflikt, nie para); do oceny po próbie na danych |
| B1-P13-3 | niska | Konflikt niezgodności może zniknąć po wczytaniu następnego wyciągu (pierwsza rata wobec linii na całą fakturę: sam styczeń daje konflikt z różnicą, styczeń i luty dają braki po obu stronach do `manual_group`) | zapisane; wynika z D31, oba wyniki zostawiają sprawę otwartą |
| B1-P13-4 | informacja | Pieniądze: żadna para nie powstaje bez R1–R7 (test własności „pary mają równe kwoty, mostek się zamyka” zielony); reguła nie dodaje żadnej drogi do pary, tylko przestaje zamykać pozycje w konflikcie | zapisane |
| B1-P13-5 | informacja | Skutek uboczny: stała wartość wpisywana przez bank zamiast `EndToEndId`, której nie ma w `PLACEHOLDERS` (D23), przestaje zamykać cały wyciąg w konflikcie i degraduje się do parowania po atrybutach | zapisane |
| B1-P13-6 | informacja | Ścieżka importu, tożsamość wpisu, decyzje (`applyBinding`), walidator i mostek bez zmian; `StrongIds::relation()` bez zmian; brak nowych wartości na sztywno (rodzaje w stałych `StrongIds`); bez I/O, logów i IBAN | zapisane |

### 20.5 Kontrola krzyżowa i kontrole

Kontrola krzyżowa z §18.9 (skrypt poza repozytorium, fikstury `melody-meads-ops/probki/fikcyjne/`, tamto repozytorium bez zmian), uruchomiona ponownie po poprawkach bramki 2; wyjście każdego z trzech wariantów porównane `diff` z wyjściem sprzed przyrostu: **identyczne**. Wariant podstawowy: 0 rozbieżności, 12 par, mostek 0. `VARIANT=rf`: dwie pary `strong_id` i `strong_id_attribute_mismatch` z `deltaMinor` 2000, jak w §18.9. `VARIANT=no054`: te same 8 wierszy różnicy wobec tabeli wariantu podstawowego co przed zmianą (paczka bez awiza zostaje jednym wpisem). P13 nie zmienia wariantu RF: każda z trzech RF występuje tam na jednej pozycji banku i jednej linii, więc żadna nie jest powtórzona.

Pełny `vendor/bin/phpunit`: OK, 397 testów, 5453 asercje (po bramce 2). `php -l` zmienionych plików (`ReconcileEngine.php`, `StrongIds.php`, oba pliki testów): czysto. Analizy statycznej i formatera repozytorium nie ma. Instalacji na Dolibarrze nie wymaga (bez zmian deskryptora, SQL, uprawnień i hooków).

### 20.6 Bramka 2: niezależny przegląd jakości

Recenzent Opus, świeży kontekst, tylko odczyt, uruchomiony przez sesję główną na niezatwierdzonym diffie.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | wysoka (pieniądze) | O tym, czy zgodność wskazuje operację, decydował tylko rodzaj zwrócony przez `relation()`. Raty z powtórzoną RF i własnym, niepowtórzonym `EndToEndId` (6100 i 4000 wobec linii 6000 i 4000): nadpłata 100 trafiała do braków bez `strong_id_attribute_mismatch` | **naprawione**: `StrongIds::sharedKeys()` przegląda wszystkie rodzaje; trzy testy z Red (kwota, data poza oknem, linia innego rachunku), §7.4 pkt 5 |
| G2-2 | średnia | R2-B3 (c) w §15 „ten sam silny identyfikator na dwóch liniach … nie ma pary” przeczyło P13 | **naprawione**: (c) zawężone do `AcctSvcrRef`, dodany wariant (d) |
| G2-3 | średnia | D31: nadpłata albo niedopłata raty przy powtórzonym identyfikatorze szła do braków bez sygnału; wynik zależy od zakresu linii z kleju | **naprawione**: oznaczenie `strong_id_repeated_no_candidate` na obu stronach (D35, [do potwierdzenia], §7.4 pkt 6, §12.6), test z Red i strażnik; zależność od zakresu linii zapisana w §20.2 |
| G2-4 | niska | `repeatedIds()` zwracało nieużywane liczby; parametr domknięcia przesłaniał zmienną | **naprawione**: zbiór `klucz => true`, bez domknięcia, PHPDoc poprawiony |
| G2-5 | niska | Mapa testów (§18.3) bez UZG-41 | **dodane** |
| G2-6 | niska | §9.1, pierwszy wiersz: brak zastrzeżenia, że RF jest niepowtórzona | **dodane** |
| G2-7 | niska | §20.3: opis strażników niespójny z listą Red | **ujednolicone** |

## 21. Przyrost D0a: notatka linii bez IBAN kontrahenta (2026-12-17, tryb max; obie bramki, zamknięty)

Decyzja: §16a (D0a, P9), zgoda właściciela na zmianę ścieżki zapisu: kolejka trybu max 2026-12-17, odpowiedź 1. Poziom `deep` (ścieżka zapisu do `llx_bank`). Stan: **zamknięty: obie bramki (§21.5, §21.5a), commit `3099502`, D36 przyjęta przez właściciela 2026-12-18 (§22).** Domknięcie całego D0a: §24.

### 21.1 Zakres i kryteria

| Kryterium | Weryfikacja |
| --- | --- |
| K-1 Notatka linii z importu XML nie zawiera IBAN kontrahenta; zostaje `AcctSvcrRef=<ref>` albo pusta, gdy wpis nie ma referencji | J: `EntryPlanTest::test_plan_xml_single_debit_entry_no_fee` (odwrócona asercja z dawnego wiersza 91), `EntryPlanNoteWithoutIbanTest` |
| K-2 Notatka wiersza CSV nie zawiera IBAN; `Sammlerreferenz=` i `GlaeubigerId=` bez zmian (decyzja o nich otwarta, P9) | J: `EntryPlanTest::test_plan_csv_note_keeps_collector_and_creditor_but_not_iban`, `EntryPlanNoteWithoutIbanTest` |
| K-3 Cały plan importu poza `note`, w tym `import_key` każdej linii, `num_chq`, `owner_other`, `bank_other`, daty, kwoty, podział opłaty i `line_ref` (z surowym IBAN dla HMAC w kleju), jest identyczny jak przed zmianą, więc ponowny import tych samych danych nie tworzy duplikatów; `note` równa oczekiwanej nowej postaci | J: `EntryPlanNoteWithoutIbanTest` — wzorzec `tests/fixtures/note-iban/golden-plan-before-21.json` z kodu `HEAD` sprzed zmiany (§21.3); 15 planów, 16 kluczy: 5 wpisów `camt053_note.xml` (CRDT, DBIT, podział opłaty, wpis bez `AcctSvcrRef` z kluczem złożonym zależnym od IBAN, opłata bez szczegółów), 6 wpisów `remittance/camt053_refs.xml`, 4 wiersze `statement.csv` (z `Sammlerreferenz` i `GlaeubigerId`, bez, bez daty waluty, bez IBAN) |
| K-4 Żaden IBAN kontrahenta z fikstur (8 planów z IBAN) nie trafia do notatki | J: `EntryPlanNoteWithoutIbanTest::test_no_counterparty_iban_of_any_fixture_entry_reaches_a_note` |
| K-5 `writePlan()`/`addline()` bez zmian poza treścią notatki | przegląd diffu: w `BankImport.class.php` zmieniony tylko komentarz przy `accountancycode` |

Poza zakresem: istniejące notatki w `llx_bank.note` (ręczna akcja administratora, §16a, osobny przyrost); znaczenie klucza importu (bez zmian, IBAN nadal wchodzi do `ImportKey::build()` osobnym argumentem); plik tymczasowy wyciągu.

Decyzja D36 (**przyjęta przez właściciela 2026-12-18**): w miejscu IBAN w notatce **nie zostaje nic**. Powód: dopasowanie korzysta z `llx_bankimport_line_ref` (HMAC IBAN, §9) i z klucza importu, nie z notatki; nic w module nie czyta notatki. Odrzucone: pseudonim z `IbanPseudonymizer` (wymagałby pieprzu w czystym planerze, a HMAC i tak jest w `line_ref`; notatkę widzi każdy z prawem odczytu banku, a stały pseudonim pozwala łączyć linie tego samego kontrahenta poza modułem); ostatnie 4 cyfry (dane częściowe bez zastosowania w module, a z nazwą kontrahenta nadal ułatwiają identyfikację rachunku).

### 21.2 Implementacja

- `EntryPlan::planXmlEntry()`: notatka to `AcctSvcrRef=<ref>` albo pusty tekst; usunięty fragment `CounterpartyIBAN=`. `$iban_other` nadal zasila `ImportKey::build()` i `line_ref`.
- `EntryPlan::buildNote()` (CSV): usunięty fragment `CounterpartyIBAN=`; komentarze klasy i metody poprawione.
- `BankImport.class.php`: tylko nieaktualny komentarz przy `accountancycode` („counterparty IBAN lives in the note”).
- Testy: `tests/Support/LiveCamt.php` (odczyt camt jak `loadXml()`, wspólny dla §19 i §21, wydzielony z `RemittanceRefImportInvarianceTest`); `RemittanceRefImportInvarianceTest` porównuje wzorzec §12.5 bez pola `note` (wzorzec sprzed §12.5 zawierał IBAN w notatce REF-0001; notatkę tych samych wpisów sprawdza teraz test §21 na tej samej fiksturze).

### 21.3 Wzorzec sprzed zmiany

`git worktree add --detach <scratch>/wt-head HEAD` (`1f80426`), potem skrypt generatora: najpierw `require` `<worktree>/core/class/EntryPlan.php` (klasa z `HEAD` zdefiniowana przed autoloaderem; generator sprawdza przez refleksję, że plik klasy leży w worktree), następnie autoloader repozytorium, `tests/Support/LiveCamt.php` i `EntryPlanNoteWithoutIbanTest::planAll()`; wynik `json_encode` (pretty) do `golden-plan-before-21.json`. Worktree usunięty po wygenerowaniu. Notatki we wzorcu zawierają `CounterpartyIBAN=` (stan sprzed zmiany); test porównuje je z listą `EXPECTED_NOTES`, a resztę planu wprost ze wzorcem.

### 21.4 Dowody Red

Po odwróceniu asercji i dodaniu testów, przed zmianą `EntryPlan.php`:

```
vendor/bin/phpunit --filter 'EntryPlanTest|EntryPlanNoteWithoutIban|RemittanceRefImportInvariance'
EntryPlanNoteWithoutIbanTest::test_note_has_no_counterparty_iban_and_everything_else_matches_the_golden_plan
  note of plan #0 — Expected 'AcctSvcrRef=NOTE-0001' / Actual 'AcctSvcrRef=NOTE-0001 CounterpartyIBAN=CH1599999000000000002'
EntryPlanNoteWithoutIbanTest::test_no_counterparty_iban_of_any_fixture_entry_reaches_a_note
  plan #0 — '… CounterpartyIBAN=CH1599999000000000002' does not contain "CH1599999000000000002"
EntryPlanTest::test_plan_xml_single_debit_entry_no_fee
  Expected 'AcctSvcrRef=ref-dbit-1' / Actual 'AcctSvcrRef=ref-dbit-1 CounterpartyIBAN=DE00123456780000000001'
EntryPlanTest::test_plan_csv_note_keeps_collector_and_creditor_but_not_iban
  Expected 'Sammlerreferenz=COLL-1 GlaeubigerId=DE98ZZZ00000000001' / Actual '… CounterpartyIBAN=DE00123456780000000077'
Tests: 15, Assertions: 47, Failures: 4.
```

Wszystkie IBAN w testach i fiksturach są fikcyjne (numer rozliczeniowy 99999 albo zera).

### 21.5 Bramka 1: przegląd w sesji (wykonawca)

| Oś | Wynik |
| --- | --- |
| Podwójne linie przy ponownym imporcie | brak zmian: `import_key` każdej z 16 linii wzorca identyczny (K-3), w tym klucz złożony wpisu bez `AcctSvcrRef` i wierszy CSV, który zależy od IBAN; `isAlreadyImported()` nietknięte |
| Ścieżka zapisu | `writePlan()`/`addline()` bez zmian kodu; zmienia się wyłącznie wartość argumentu `note` |
| IBAN w logach | `INSERT` linii logowany przez Dolibarra na poziomie debug nie zawiera już IBAN (notatka bez IBAN; `owner_other` to nazwa, `bank_other` to BIC). Własne `dol_syslog` modułu (wiersze 609, 684, 702, 726, 898, 929) nie zawierają IBAN ani notatki; `writeLineRef()` zapisuje tylko HMAC. Inne miejsca wycieku na ścieżce importu nie znalezione |
| Pozostałe ryzyko (zapisane, poza zakresem) | klucz złożony (`ImportKey`, CSV i wpis bez referencji) to obcięty SHA-1 m.in. z IBAN, daty, nazwy, kwoty i opisu — pseudonimowy, znaczenia klucza nie wolno zmieniać bez właściciela; istniejące notatki z IBAN zostają do akcji administratora (§16a); IBAN rachunku własnego w danych wyciągu nie jest przedmiotem D0a |
| Parser XML, waluta, uprawnienia, CSRF | nietknięte |

Bramka 2: do uruchomienia przez sesję główną (jeden recenzent Opus) przed dodaniem do indeksu.

### 21.5a Bramka 2 (recenzent Opus, tylko odczyt)

0 wysokich i średnich. Recenzent niezależnie odtworzył wzorzec z `HEAD` (`git archive`): identyczny. Klucz importu bez zmian we wszystkich gałęziach (XML z referencją i bez, podział opłaty, CSV); nic w module nie czytało `CounterpartyIBAN=` z notatki.

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | niska | komentarz `RemittanceRef.php:22` o IBAN „feeding the note” | poprawione |
| G2-2 | niska | `ChangeLog.md`: „full IBAN” sugerował, że część zostaje; znaczniki techniczne | poprawione |
| G2-3 | niska | test §19 bez porównania `note` | bez zmian: pokrycie przejął `EntryPlanNoteWithoutIbanTest` |
| G2-4 | info | `fopen` bez sprawdzenia w teście | poprawione |

### 21.6 Kontrole

Pełny `vendor/bin/phpunit`: 400 testów OK (5503 asercje); `php -l` zmienionych i nowych plików PHP czysto. Instalacja na Dolibarrze niepotrzebna (deskryptor, SQL i uprawnienia bez zmian). Test integracyjny zapisu (`writePlan()` na jednorazowym Dolibarrze) **nie istnieje i nie został uruchomiony**; niezmienność zapisu wynika z niezmienności planu (K-3) i braku zmian w `writePlan()` (K-5). Próba na kopii z prawdziwymi danymi nie była wykonywana.

## 22. Decyzje właściciela (2026-12-18)

Właściciel przyjął D30–D35 (§20.2: reguła powtórzonego identyfikatora — grupa niejednoznaczna zamiast
konfliktu, „powtórzony” liczony statycznie, pierwszeństwo `strong_id`, obce linie poza liczeniem,
konflikt przy choć jednej wspólnej wartości niepowtórzonej, oznaczenie `strong_id_repeated_no_candidate`)
oraz D36 (§21.1: w miejscu IBAN w notatce nic nie zostaje). Powód: każda z nich przy wątpliwości
zostawia sprawę otwartą albo ją oznacza, zamiast tworzyć parę; notatki moduł nie czyta, a pseudonim lub
końcówka numeru byłyby danymi osobowymi bez zastosowania.

## 23. Pakiet D4: testy braku zapisów finansowych w trybie „uzgadniaj” (2026-12-18, tryb max)

Zadanie właściciela 2026-12-18 (`melody-meads-ops/kolejki/2026-12-18-przekazanie.md`, linia 2): przygotować testy D4 dowodzące, że w trybie „uzgadniaj” stara ścieżka `writePlan()`/`addline()` jest niedostępna (karta `pakiety/D4.md`, „Dodatkowo”; ADR-0003, Konsekwencje, P0). **Zakres: harness i testy, bez zmiany kodu produkcyjnego.** Blokada z §4.2 i magazyn trybu to D3 część 2 (po N1, schemat P6), a zmiana ścieżki zapisu do tabel banku nie może zapaść bez właściciela (`AGENTS.md`, „Ten projekt”). Dlatego testy blokady są przygotowanym Red: upadają dziś z oczekiwanego powodu i mają się zazielenić bez zmian po D3 części 2.

### 23.1 Kryteria i testy

| Kryterium | Test | Stan dziś |
| --- | --- | --- |
| D4-1 Harness: jednorazowy Dolibarr 24.0.4 na MariaDB 11.4 z modułem aktywowanym jak w ekranie modułów | `tests/harness/up.sh`, `HarnessTest::test_module_is_active_and_its_tables_exist` | zielony |
| D4-2 Migawka nie jest pusta: wykrywa nową linię i `UPDATE` bez zmiany liczby i sumy (np. `updateImportKey`) | `HarnessTest` (3 testy) | zielony |
| D4-3 Kontrola dodatnia: w trybie `import` import camt.053 i CSV zapisuje każdy wpis raz, ponowienie nic; podgląd i `commit` przez HTTP zapisują | `ImportModeWritesTest` (3 testy) | zielony |
| D4-4 `writePlan()` jest jedynym miejscem wywołania `addline`/`updateImportKey`/`new Account` i żadnej klasy płatności (`Paiement*`, `Payment*`, `addPaymentToBank`), księgi ani `AccountLine`; każdy literał tekstowy zaczynający zapytanie modyfikujące jest w inwentarzu (poza `updateImportKey` wyłącznie tabele `bankimport_`); `writePlan()` wołają tylko obie gałęzie `processFile()`. Inwentarz z tokenizera PHP: plik, funkcja, wywołanie | `tests/Unit/WritePathChokePointTest` (4 testy, w tym samosprawdzenie: SQL sklejany z kilku literałów, `INSERT IGNORE`, `PaymentSalary`, funkcja JS w HTML) | zielony, w zestawie domyślnym i w CI |
| D4-5 Rachunek `reconcile` albo `unset`: import camt.053 i CSV oraz ponowienie nie zmieniają tabel finansowych, wynik ma błąd, nie sukces | `ReconcileModeNoFinancialWritesTest::test_import_and_its_retry_write_nothing_financial` (4 przypadki) | **Red** |
| D4-6 Ten sam rachunek, plik uszkodzony: brak zmian, błąd zgłoszony | `ErrorPathWritesNothingTest` (2) | zielony już dziś (ścieżka błędu), w przebiegu domyślnym jako straż |
| D4-7 `writePlan()` sam odmawia (komunikat, nie `skipped`), bez zapisu i bez otwartej transakcji | `…::test_write_plan_itself_refuses_and_writes_nothing` (2) | **Red** |
| D4-8 R2-B4 (a)(b): `import.php` przez HTTP, zalogowany administrator, ważne tokeny: podgląd na rachunku zablokowanym nie parkuje pliku; spreparowany `commit` z podmienionym ukrytym `accountid` nic nie zapisuje | `ImportPageRefusesNonImportAccountTest` (4) | **Red** |

Tryby zablokowane bierze się z polityki: `AccountModeFixture::blockedModes()` = każda stała `MODE_*` z `AccountModePolicy`, dla której `allowsWrite()` jest fałszem (dziś `unset` i `reconcile`).

Migawka (`FinancialSnapshot`) obejmuje tabele z R2-B1 (§15): `llx_bank` (wszystkie, `rappro = 1`, z `num_releve`), `llx_bank_url`, `llx_paiement`, `llx_paiement_facture`, `llx_paiementfourn`, `llx_paiementfourn_facturefourn`, `llx_payment_various`, `llx_accounting_bookkeeping`, `llx_category_bankline`: liczba wierszy, sumy kwot, największy `rowid`, `CHECKSUM TABLE` (każda kolumna każdego wiersza) i saldo każdego rachunku. Brak którejkolwiek tabeli przerywa test (inaczej porównanie byłoby puste). Tabele `llx_bankimport_*` są poza migawką (§3: jedyne dozwolone miejsce zapisu).

Poza zakresem tego przyrostu (zostają w D4/D3 część 2): R2-B1 pełny przebieg ekranu uzgadniania (nie istnieje), R2-B2, R2-B3, R2-B4 (c)–(e), uprawnienie `reconcile` (P5), próba na kopii z danymi rzeczywistymi.

### 23.2 Szew trybu rachunku

`tests/Support/Integration/AccountModeFixture::set()` to jedyne miejsce, w którym testy ustawiają tryb. Dziś tylko sprawdza nazwę trybu (`AccountModePolicy::isKnown`) i niczego nie zapisuje, bo magazynu trybu nie ma (P6, §11 proponuje `llx_bankimport_account_mode`). D3 część 2 zastępuje jego ciało zapisem do magazynu; testy się nie zmieniają (zrobione w 2A: zapis przez `AccountModeStore::change()`, §27.2). **[do potwierdzenia]** Powód: testy opisują zachowanie, nie schemat, więc nie przesądzają P6. Odrzucona alternatywa: tymczasowa stała Dolibarra na tryb — wyglądałaby jak decyzja o schemacie i trzeba by ją migrować.

### 23.3 Harness

- `tests/harness/harness.env`: obrazy (`dolibarr/dolibarr:24.0.4`, `mariadb:11.4`, nadpisywalne zmiennymi `BI_HARNESS_*`), nazwy kontenerów, hasła wyłącznie testowe.
- `tests/harness/up.sh`: zawsze od pustej bazy; moduł zamontowany tylko do odczytu w `htdocs/custom/bankimport`; `install-module.php` wywołuje `activateModule('modBankImport')` i sprawdza tabele modułu. `down.sh` usuwa wszystko. Start ok. 40 s.
- `tests/harness/run-integration.sh`: PHPUnit w kontenerze Dolibarra (`phpunit.integration.xml`, katalog `tests/Integration`, `failOnWarning` jak w zestawie jednostkowym). Dolibarr ładowany przez `auto_prepend_file` (`tests/harness/dolibarr.php`), bo PHPUnit wczytuje bootstrap wewnątrz metody, a `master.inc.php` musi działać w zakresie globalnym. Grupa `pending-d3-part2` była wyłączona zawsze, gdy argumenty nie zawierały `--group`; od 2A (§27) jej testy są w przebiegu domyślnym, a domyślnie wyłączona jest tylko grupa `upgrade` (scenariusz `upgrade.sh`). Baza jest świeża przy każdym `up.sh` i wspólna dla przebiegów do następnego; każdy test zakłada własny rachunek.
- HTTP: `HttpSession` (rozszerzenie curl obecne w obrazie) loguje się jak przeglądarka; `ImportPage` wysyła podgląd i `commit`. Bez nowej zależności Composera.
- **[do potwierdzenia]** Wzorzec harnessu: według zadania właściciela miał nim być `dolibarr-TPOS-offline/test/harness`, ale dostęp do tego repozytorium w tej sesji został odrzucony; harness zbudowano samodzielnie na tych samych obrazach (`dolibarr/dolibarr:24.0.4`, `mariadb:11.4`). Do ujednolicenia nazw i skryptów z TakePOS Next przy najbliższej okazji. Pytanie P8 (§16) dotyczy narzędzia end-to-end przeglądarki; harness używa wyłącznie Dockera i obrazów już używanych w projekcie.

### 23.4 Dowody Red (2026-12-18, przed jakąkolwiek implementacją blokady)

```
tests/harness/run-integration.sh --group pending-d3-part2
FFFFFFFF..FF   Tests: 12, Assertions: 14, Failures: 10   (pierwszy przebieg; po bramce 2: FFFFFFFFFF, 10/10)
ImportPageRefusesNonImportAccountTest::test_upload_on_blocked_account_… (reconcile, unset)
  no preview may be parked for commit — Failed asserting that true is false.
ImportPageRefusesNonImportAccountTest::test_forged_commit_naming_a_blocked_account_… (reconcile, unset)
  bank: {"n":"154",…,"sum_amount":"2409.86…"} -> {"n":"159",…,"sum_amount":"2505.36…"}   (5 linii zapisanych)
ReconcileModeNoFinancialWritesTest::test_import_and_its_retry_… (reconcile/unset × camt.053/csv)
  first run — bank: {"n":"46",…} -> {"n":"50",…}; balances: … -> …   (wszystkie wpisy zapisane)
ReconcileModeNoFinancialWritesTest::test_write_plan_itself_refuses_… (reconcile, unset)
  bank: n +1 (writePlan() zapisał linię)
```

Powód każdej porażki jest oczekiwany: dzisiejszy kod nie zna trybu rachunku i zapisuje. Dwa zielone przypadki pierwszego przebiegu to plik uszkodzony (D4-6), po bramce 2 przeniesiony do przebiegu domyślnego. D3 część 2 dopisze w D4-8 asercję czytelnego komunikatu odmowy (R2-B4), gdy ten komunikat powstanie; dziś test sprawdza tylko brak parkowania i brak zapisu.

### 23.5 Znalezisko poboczne

**Zamknięte w §34.** Na PHP 8.5 (obraz Dolibarra 24.0.4) `fgetcsv()` bez argumentu `$escape` (ścieżka importu CSV w `core/class/BankImport.class.php`) zgłaszało deprecację (domyślna wartość się zmieni). Kod produkcyjny, ścieżka importu CSV: poza zakresem, do osobnego przyrostu (zachowanie przy ucieczce znaków nie może się zmienić po cichu).

### 23.6 Kontrole

- `vendor/bin/phpunit` (zestaw domyślny, PHP 8.3): 404 testy zielone (+4 `WritePathChokePointTest`).
- `tests/harness/run-integration.sh` na świeżym harnessie: 9 testów zielonych, 1 deprecacja z §23.5; `--group pending-d3-part2`: 10 testów, 10 czerwonych.
- `php -l` wszystkich plików PHP na `php:8.0-cli` (jak CI): czysto; `bash -n` skryptów harnessu: czysto (shellcheck niedostępny).
- Stan z 2026-12-18, nieaktualny od §37 (dziś w CI): testy integracyjne nie są w CI (wymagają Dockera i ok. 2 GB obrazów). Propozycja dla właściciela: osobne zadanie CI uruchamiane ręcznie albo przy zmianie `core/`, `import.php`, `sql/`.
- Brak zmian kodu produkcyjnego, deskryptora i SQL: instalacja modułu nie była potrzebna jako dowód zmiany, ale każdy przebieg harnessu ją wykonuje.

## 24. Pakiet D0a: domknięcie (2026-12-18, tryb max)

Karta `melody-meads-ops/pakiety/D0a.md`: „poprawne `phpmin`, brak jawnego IBAN w notatkach i logach; przed użyciem prawdziwych danych”, warunek ukończenia „przegląd zaliczony”.

### 24.1 Co jest zrobione i czym udowodnione

| Element | Dowód |
| --- | --- |
| `phpmin` = PHP 8.0 w deskryptorze, `composer.json`, dokumentacji i plikach językowych | `4f87146`; bramka 2 bez wysokich (§14) |
| Kontrola składni na PHP 8.0 (deklarowane minimum) i 8.2 w CI, testy na 8.1 i 8.3 | `1f80426`; CI zielone (raport `docs/night-reports/2026-12-17-max-2.md`) |
| Nowe notatki linii (camt.053 i CSV) bez IBAN kontrahenta; plan importu i klucz importu bez zmian | `3099502`; obie bramki (§21); D36 przyjęta (§22) |
| Logi modułu bez IBAN | sprawdzone ponownie 2026-12-18: wywołania `dol_syslog` w `core/` — w rzeczywistości siedem: `BankImport.class.php:609, 684, 702, 726, 929` i trigger `:85` zawierają tylko nazwę metody, `lasterror()` i `fk_bank`, a `:898` stały komunikat o braku pieprzu; `import.php` i `admin/setup.php` nie logują. `INSERT` linii, który Dolibarr loguje na poziomie debug, ma notatkę bez IBAN (§21.5) |

### 24.2 Co zostaje (nie da się zamknąć bez właściciela)

1. **B-4: ręczna akcja administratora czyszcząca istniejące notatki** (§16a: tylko ręcznie, z podglądem liczby wierszy, nigdy przy aktualizacji). Zmienia opublikowane dane w tabeli rdzenia `llx_bank`, więc według kolejki 2026-12-17 (odpowiedź 1) i przekazania 2026-12-18 to **przyrost nadzorowany**. Przygotowane kryteria dla tej sesji, do potwierdzenia przy starcie:

   | Kryterium | Weryfikacja |
   | --- | --- |
   | B4-1 Czysta funkcja zamienia notatkę dawnej postaci na postać, którą dziś tworzy import: usuwa ` CounterpartyIBAN=<IBAN>` na końcu albo całą notatkę `CounterpartyIBAN=<IBAN>`; reszta bajt w bajt | J: każda notatka z wzorca `tests/fixtures/note-iban/golden-plan-before-21.json` daje dokładnie `EXPECTED_NOTES` z `EntryPlanNoteWithoutIbanTest` (wzorzec sprzed zmiany i oczekiwanie po zmianie już są w repozytorium) |
   | B4-2 Notatki bez wzorca, z tekstem dopisanym przez człowieka po IBAN albo z wzorcem w środku nie są zmieniane, tylko liczone osobno jako „do ręcznego przejrzenia” | J |
   | B4-3 Podgląd: liczba linii do zmiany i do przejrzenia, osobno na rachunek, wyłącznie w podmiocie użytkownika (`getEntity('bank_account')`), bez wyświetlania IBAN | I na harnessie |
   | B4-4 Wykonanie tylko po potwierdzeniu, z tokenem CSRF i uprawnieniem administratora; zmienia wyłącznie `llx_bank.note` tych linii; `FinancialSnapshot` różni się tylko sumą kontrolną `llx_bank`, liczby, kwoty, `rappro`, `num_releve` i `import_key` bez zmian | I na harnessie (§23.3) |
   | B4-5 Drugie uruchomienie nic nie zmienia; aktualizacja modułu nie uruchamia akcji | I |
   | B4-6 Ślad: kto, kiedy, ile linii (bez treści notatek) | I |

   Harness z §23 usuwa dotychczasową przeszkodę („test integracyjny zapisu nie istnieje”, §21.6): B-4 może mieć Red i Green na prawdziwym `llx_bank`.
2. **Pola CSV `Sammlerreferenz=` i `GlaeubigerId=`** (P9, otwarte): rekomendacja bez zmian — zostawić (identyfikator wierzyciela SEPA i referencja zbiorcza opisują firmę wierzyciela i paczkę, nie rachunek osoby).
3. **Rozjazd minimum Dolibarra** (poza kartą D0a, znaleziony 2026-12-17): `SETUP_GUIDE.md` i `build/module_descriptor.json` mówią 16.0.0, README, INSTALL i pliki językowe 23.0, deskryptor modułu nie deklaruje `need_dolibarr_version`. Która wersja jest prawdziwa, rozstrzyga właściciel (rekomendacja: 23.0, bo tylko na niej moduł był sprawdzany, plus harness na 24.0.4); potem jedna poprawka dokumentów i deklaracja w deskryptorze. **Zamknięte 2026-12-24 w §37 i §38** (24.0.2, decyzja sesji głównej).

D0a jest więc domknięty w części, która nie wymaga właściciela. Karta w melody-meads-ops może przejść na „w toku: zostaje B-4 (nadzorowany) i P9 pola CSV”; zmienia ją sesja główna.

### 23.7 Bramki (2026-12-18)

Bramka 1 (sesja): testy nie trafiają do paczki wydania (`release.yml` wyklucza `tests`), kontenery bez portów na hoście, moduł zamontowany tylko do odczytu, hasła wyłącznie testowe, kod produkcyjny bez zmian. Bez wysokich i średnich.

Bramka 2 (recenzent Opus, tylko odczyt, niezatwierdzony diff): 0 wysokich.

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | średnia | inwentarz SQL gubił zapytanie sklejane `$sql = "UPDATE ..."; $sql .= " SET ..."` i `INSERT IGNORE` | poprawione: literały z tokenizera, samosprawdzenie z oboma przypadkami |
| G2-2 | średnia | lista klas zapisu bez `Payment*` (`addPaymentToBank`) i `new Account` | poprawione |
| G2-3 | średnia | brakująca tabela w migawce porównywała się jako równa | poprawione: wyjątek |
| G2-4 | średnia | lista zablokowanych trybów w trzech miejscach | poprawione: `AccountModeFixture::blockedModes()` z polityki |
| G2-5 | niska | test pliku uszkodzonego w grupie Red, bez asercji błędu | poprawione: `ErrorPathWritesNothingTest` w przebiegu domyślnym |
| G2-6 | niska | D4-8 nie sprawdza komunikatu odmowy | odłożone do D3 części 2 (§23.4) |
| G2-7 | niska | wartości harnessu (`http://localhost`, `mysql`, ścieżka `install.lock`, lista tabel, kraj zastępczy) w kilku miejscach | poprawione: `harness.env`, `HarnessFixtures::MODULE_TABLES`, kraj z `BI_HARNESS_COUNTRY_CODE` |
| G2-8 | niska | przypisanie do funkcji myliło funkcje JS w HTML; klucz bez nazwy wywołania | poprawione: tokenizer pomija `T_INLINE_HTML`, klucz plik::funkcja::wywołanie |
| G2-9 | niska | `--filter` wyłączał wykluczenie grupy Red | poprawione |
| G2-10 | niska | brak `failOnWarning` w zestawie integracyjnym | poprawione |
| G2-11 | niska | „osiem” wywołań `dol_syslog` (jest siedem), `:898` opisany błędnie | poprawione (§24.1) |
| G2-12 | niska | „izolowana baza na przebieg” nieprawdziwe | poprawione (§13.7, §23.3) |
| G2-13 | niska | `AGENTS.md` („Weryfikacja specyficzna”) mówi, że harness jest „do zbudowania” | bez zmian: zasady zmienia właściciel; propozycja w raporcie |
| G2-14 | info | liczby linii zależały od domyślnego `BANKIMPORT_SPLIT_FEES` | poprawione: podział opłat wyłączony jawnie |
| G2-15 | info | „D4”/„D6” myli się z decyzjami D4/D6 z §18.2 | poprawione: „Pakiet D4”, „Pakiet D0a” w nagłówkach |

## 25. Analiza: co z D3 część 2 naprawdę zależy od N1 (2026-12-19, tryb max, bez implementacji)

**Status: [do potwierdzenia].** Sesja analityczna na polecenie sesji głównej; kod, testy, SQL i deskryptor bez zmian. Pytanie: skoro priorytetem jest narzędzie uniwersalne, które elementy D3 część 2 (baza, ekrany, blokada w `writePlan()`, grupa `pending-d3-part2`) naprawdę czekają na próbę na plikach firmy (N1), a które da się zbudować i udowodnić na fiksturach fikcyjnych zgodnych ze standardem ISO 20022. Przeczytane: `AGENTS.md`, `CLAUDE.md`, dokument stanu, ta specyfikacja, raporty 18.12 i 19.12, karty `pakiety/D3.md`, `N1.md`, `D4.md`, `D0b.md`, kontrakt K1, `odbior-ebics.md` w miejscach odwołań do D3, kod ścieżki zapisu i testy integracyjne. Archiwum dowodów nie było czytane; harness nie był uruchamiany (nic się nie zmieniło).

### 25.1 Wniosek

1. **Żaden element D3 część 2 nie jest technicznie zablokowany przez N1.** Magazyn trybu, blokada serwerowa i zazielenienie grupy `pending-d3-part2` nie dotykają żadnej niewiadomej N1; zależą wyłącznie od decyzji właściciela (§25.7).
2. Niewiadome N1 (P3, D5, P11, wersja formatu) to **fakty o jednym banku**. Narzędzie uniwersalne musi obsłużyć każdy wariant dopuszczony przez standard, a czysta logika części 1 już reaguje na nie zachowawczo: wariant, którego nie umie rozstrzygnąć, zostaje otwarty (brak, grupa niejednoznaczna, awizo niedopięte), nigdy nie daje błędnej pary. N1 nie rozstrzyga więc poprawności, tylko: strojenie wartości domyślnych, potwierdzenie przepisu tożsamości przed pierwszym publicznym wydaniem, odbiór na danych rzeczywistych (N2, ręczna część D4) i ocenę, ile pracy narzędzie oszczędza.
3. **Jedyne dane trwałe, których postać zależy od niewiadomej N1, to tożsamość wpisu zapisana w decyzjach** (P3: stabilność `AcctSvcrRef`). Założenie da się uczynić odwracalnym: wersja przepisu tożsamości, współrzędne źródła przy decyzji i dowód przechowywany bajt w bajt (§25.2, W-5).
4. Rzeczywiste blokady to decyzje, nie dane: P6 „budowa schematu po N1” (§16a), zakaz zmiany ścieżki zapisu bez właściciela (`AGENTS.md`, „Ten projekt”), status [do potwierdzenia] tej specyfikacji (plan: D2 po N1), P5 (numer uprawnienia, D0b), P8 (narzędzie end-to-end).
5. Od razu, bez żadnej decyzji, może ruszyć tylko przyrost 2P (czysta logika, §25.4). Reszta czeka na słowo właściciela, nie na N1.

### 25.2 Niewiadome N1 i czym je zastąpić

| Nr | Niewiadoma (źródło) | Na co wpływa | Stan dziś | Zastąpienie |
| --- | --- | --- | --- | --- |
| N-1 | Stabilność `AcctSvcrRef` między nakładającymi się eksportami (P3, §12.4) | tożsamość wpisu (`EntryIdentity.php:116-123`), a przez nią decyzje i odcisk wyciągu | referencja stabilna → jedna pozycja (`ReconcileEngineMatchingTest::test_same_entry_in_overlapping_exports_is_one_bank_position`); niestabilna → dwie pozycje o tych samych atrybutach, czyli grupa niejednoznaczna bez pary i różnica mostka (wniosek z R8 i D17; testem przypina to dopiero 2P-4) | **założenie odwracalne**: wersja przepisu w tożsamości (wzorzec już jest: `StatementFingerprint::RECIPE`, `StatementFingerprint.php:42`), decyzja niesie współrzędne źródła (dowód, wyciąg, numer wpisu i szczegółu), więc po zmianie przepisu tożsamości przelicza się z archiwum; żadne publiczne wydanie z rejestrem decyzji przed potwierdzeniem w N1 |
| N-2 | Poziom, na którym bank nadaje referencje: wpis czy szczegół (P3) | tożsamość szczegółu, parowanie paczek | obsłużone oba (D9; szczegół po własnej referencji albo po pozycji) | nic; wariant w macierzy fikstur (2P) |
| N-3 | Klucz łączący camt.054 z camt.053 (P3, §9.3) | dopinanie szczegółów | `AcctSvcrRef`, inaczej `NtryRef`, plus kwota, znak, data i jednoznaczność; brak trafienia = awizo niedopięte, wynik bez zmian (UZG-59) | nic; dopięcie jest wyliczane przy każdym przeliczeniu, więc nowa reguła po N1 to czysta logika bez migracji (pod warunkiem W-5 B) |
| N-4 | Obecność `TxsSummry` (P3) | kontrole liczności i sum | `skipped`, nie porównanie z zerem (UZG-22) | nic |
| N-5 | Kwoty i sumy z nadmiarowymi zerami (D5) | `Money::toMinor()`, `invalid_amount` | odrzucane, także gdy nadmiar to zera | **standard zamiast N1**: `Sum` ma w schemacie typ dziesiętny bez waluty, a zapisy `681.25` i `681.250` to w XML ta sama liczba; narzędzie uniwersalne powinno przyjmować zera końcowe i odrzucać cyfry niezerowe (W-9) — **zrobione w §26.3** |
| N-6 | Wersja camt (.04 czy .08) | parser | obie obsłużone (UZG-10…12) | nic |
| N-7 | Okno dat i `transitDays` (P11) | liczba fałszywych braków i niejednoznaczności | stałe domyślne 5/5/5 (`MatchRules.php:24-26`), wartości z `MatchRules` | **konfiguracja**: stałe Dolibarra modułu; N1 może zmienić tylko wartości domyślne |
| N-8 | Jakie silne identyfikatory niosą prawdziwe linie Dolibarra (P4, K1) | odsetek par `strong_id` | brak identyfikatora = parowanie po atrybutach; nigdy błędna para | nic dla poprawności; czytnik RF według K1 jako osobny, opcjonalny przyrost (zależy od K1, nie od N1) |
| N-9 | Rachunek opisany w pliku bez IBAN (`Acct/Id/Othr/Id`) — nie było na liście N1, wychodzi z wymogu uniwersalności | `account_match`, `mixed_accounts` | parser czyta tylko `Acct/Id/IBAN` (`CamtParser.php:225`); rachunek bez IBAN ma identyfikator `null` | uzupełnić w 2P (ISO dopuszcza oba warianty) — **zrobione w §26.1** |
| N-10 | Wynik miesiąca wzorcowego, czas pracy ręcznej, które narzędzia budować (cel karty N1) | wartość produktu, odbiór N2 i D4 na kopii | — | nie do zastąpienia; zostaje po N1 (§25.5) |

### 25.3 Elementy D3 część 2

| Element | Zależy od N1? | Dowód | Propozycja |
| --- | --- | --- | --- |
| E1 Magazyn trybu rachunku i historia zmian (`llx_bankimport_account_mode`, `llx_bankimport_mode_log`) | **nie** | kolumny nie zawierają niczego z pliku banku (§11); nośnik i trzy kolumny publiczne ustalił właściciel w K1-Q1 (`kontrakty/K1-takeposnext-bankimport.md` §2.2, M1); powód odroczenia P6 w §16a mówi o `AcctSvcrRef` i dopięciu camt.054, czyli o innych tabelach | przyrost 2A; wymaga W-1 |
| E2 Blokada w `writePlan()`, `processFile()`, `import.php` (§4.2) | **nie** | `BankImport.class.php:803-817` (pierwsza instrukcja to deduplikacja, potem `begin()`), `:224`; `import.php:110-177`, ukryte `accountid` `:368`; polityka gotowa (`AccountModePolicy.php`) | przyrost 2A; wymaga W-2 (zmiana ścieżki zapisu) i W-3 |
| E3 Zazielenienie grupy `pending-d3-part2` (10 testów) | **nie** | testy żądają tylko: zapisu trybu w szwie (`AccountModeFixture.php:38-44`), odmowy `processFile()` z błędem, odmowy `writePlan()` komunikatem bez transakcji, braku `tokenfile` i braku zapisu po spreparowanym `commit` (`ReconcileModeNoFinancialWritesTest.php`, `ImportPageRefusesNonImportAccountTest.php`); żaden nie czyta pliku trybu „uzgadniaj” | wynik 2A; kryterium 2A-2 |
| E4 Wybór trybu na stronie ustawień, reguły zmiany (UZG-04, P2) | **nie** | `admin/setup.php:57, 71-72` (dziś jedna stała); P2 rozstrzygnięte (§16a) | 2A |
| E5 Odczyt trybu przez inne moduły (§4.4) | **nie** | K1 M1: drugi moduł czyta tabelę zapytaniem `SELECT`; interfejsem jest tabela | 2A: test przypina nazwy kolumn i wartości do stałych `AccountModePolicy` |
| E6 Uprawnienie `reconcile` (§4.3, P5) | **nie** (zależy od D0b) | `modBankImport.class.php:51-55`: numer = numer modułu + kolejny; `pakiety/D0b.md` nie rozpoczęty | 2E; W-6 |
| E7 Archiwum dowodu: plik bajt w bajt i `llx_bankimport_evidence` (UZG-60) | **nie** | skrót SHA-256, rozmiar, typ i wersja komunikatu: nic zależnego od banku; `$this->dirs` puste (`modBankImport.class.php:40`) | 2C; wymaga W-1; odblokowuje D6-3 (`odbior-ebics.md` §7.1, §15) |
| E8 Rejestr wyciągów: nagłówki, odcisk, ciągłość (P12) | **częściowo** | odcisk zawiera `AcctSvcrRef` i `NtryRef` wpisów (`StatementFingerprint.php:53-75`); przy niestabilnych referencjach (N-1) ponowny eksport tego samego okresu da `statement_content_conflict` zamiast `duplicate` | 2C; zachowanie przy błędnym założeniu jest bezpieczne (konflikt do decyzji człowieka, nic nie nadpisane), przepis ma wersję; W-4 (nowa tabela zamiast zmiany opublikowanej) |
| E9 Tabele wpisów i szczegółów (`entry`, `entry_source`, `entry_detail`, §11) | **tak, jeśli są źródłem prawdy** | klucz unikalny (`fk_account`, `identity`) utrwala przepis tożsamości (N-1), `entry_detail.fk_evidence` utrwala dopięcie camt.054 (N-3) | W-5: w v1 ich nie budować; pozycje banku wylicza się z archiwum przy każdym przeliczeniu (silnik już scala nakładające się eksporty w pamięci). Wtedy zależność znika; tabela pochodna może dojść później bez migracji |
| E10 Rejestr decyzji, cofnięcia, unieważnienie wyzwalaczem (UZG-61, UZG-62) | **częściowo** | decyzja wskazuje stronę banku tożsamością (`PriorAssignment.bankIdentity`, §12.6), a ta zależy od N-1; reszta (dopisywanie, migawki linii, wyzwalacz `interface_99_modBankImport_LineRef.class.php:71`) nie | 2D; założenie odwracalne z N-1 (kryterium 2D-3 dowodzi przeliczenia po zmianie przepisu) |
| E11 `account_match` (UZG-27) | **nie** | reguła porównania nie zależy od banku; luka N-9 zamknięta w §26.1 | czysta klasa w 2P (zrobiona, §26.1), podpięcie w 2B |
| E12 Czytnik linii Dolibarra: podmiot, okno dat, kwoty `double` → jednostki minimalne, saldo `Account::solde()` (§7.1, §8, §12.1) | **nie** | wyłącznie tabele rdzenia; `accountExists()` bez filtra podmiotu (`BankImport.class.php:207-215`) pokazuje, czego klej ma nie powtórzyć | 2B |
| E13 Silne identyfikatory linii: RF faktur według K1, `llx_bankimport_line_ref`, `num_chq` (P4) | **nie** (zależy od K1) | K1 jest szkicem K1/2; brak pola `tpn_payment_ref` = pusta lista (K1 §1.4) | po 2B, osobny mały przyrost po potwierdzeniu K1; P4 według rekomendacji „nie” |
| E14 `ReconcileService` (sklejenie parsera, kontroli, dopinania, silnika) | **nie** | wszystkie składniki są czyste i zielone (§18); kontrola krzyżowa na fikcyjnym miesiącu bez rozbieżności (§18.9) | 2B (bez zapisu), 2C i 2D dokładają rejestr |
| E15 Ekran wyniku `reconcile.php` (UZG-64) | **nie** | model kanoniczny nie niesie nazwy kontrahenta ani tytułu (§12.2), więc ekran nie ma czym opisać pozycji; odczyt tych pól siedzi w `EntryPlan::planXmlEntry()` | 2E; W-7 (wspólny odczyt opisu pozycji), W-8 |
| E16 Odsyłacz do natywnego ekranu, numer wyciągu, „potwierdzone natywnie” (UZG-65…67) | **nie** | zależy od zachowania rdzenia 24.0.4 (§10), sprawdzalnego na harnessie istniejącym `HttpSession` | 2F |
| E17 Konfiguracja reguł parowania (R6, §8) | **częściowo** | tylko wartości domyślne (N-7) | stałe Dolibarra modułu w 2B; N1 koryguje wartości domyślne |
| E18 Instalacja i aktualizacja z 0.0.18 (UZG-68) | **nie** (część ręczna na kopii: tak) | tabele tworzy `_load_tables()` przy aktywacji (`modBankImport.class.php:89`); aktualizacja plików bez ponownej aktywacji zostawia moduł bez tabeli trybu | część I w 2A (kryteria 2A-4, 2A-7); część R z właścicielem po N1 |
| E19 Brak IBAN w tabelach modułu i logach (UZG-63) | **nie** | D2 i B1-10 w §18; fikstury mają IBAN fikcyjny | 2C i 2G |
| E20 Odbiór R2-B1…R2-B4 (UZG-69, pakiet D4) | **częściowo** | na harnessie z danymi fikcyjnymi w całości wykonalny; „na kopii” z danymi rzeczywistymi wymaga S2 i N1 | 2G na harnessie; próba na kopii po N1 |
| E21 Jedna wartość limitu rozmiaru pliku, przełączenie importu na wspólny parser (P7) | **nie** | §12.7; zmiana ścieżki importu | bez zmian: po D4, decyzja właściciela |

Profil CSV w trybie „uzgadniaj” zostaje poza v1 (§2); CSV występuje w tych przyrostach tylko jako drugi kanał blokowanego importu (testy D4-5).

### 25.4 Przyrosty „teraz”

Wszystkie na danych fikcyjnych. Kolejność wynika z zależności; każdy przyrost to jedna sesja, obie bramki, Red zapisany w tej specyfikacji.

| Przyrost | Zakres | Poziom | Wymaga | Po |
| --- | --- | --- | --- | --- |
| **2P** Zgodność ze standardem w czystej logice | wersja przepisu w `EntryIdentity`; rachunek bez IBAN (`Othr/Id`); czysta klasa `AccountMatch`; macierz wariantów standardu jako fikstury i testy; po W-9 także zera końcowe | `deep` (kwoty, tożsamość) | nic (jak część 1: czyste klasy, decyzje odwracalne [do potwierdzenia]) | — |
| **2A** Magazyn trybu i blokada serwerowa | dwie tabele, odczyt i zapis trybu z historią, blokada w trzech punktach §4.2, wybór trybu w ustawieniach, teksty, dziennik zmian; ciało `AccountModeFixture::set()` | `deep` (schemat, ścieżka zapisu, aktualizacja modułu) | W-0 (§3–§4), W-1, W-2, W-3 | — |
| **2B** Klej tylko do odczytu | czytnik linii i salda, `ReconcileService` liczący wynik z podanych treści plików, `account_match`, konfiguracja reguł; bez zapisu i bez punktu wejścia HTTP | `deep` (kwoty Dolibarra → jednostki minimalne, podmiot) | W-0 | 2P |
| **2C** Archiwum dowodu i rejestr wyciągów | katalog dokumentów modułu, tabela dowodów, nagłówki wyciągów z odciskiem, wczytanie idempotentne, ciągłość | `deep` (schemat, dane trwałe, prywatność) | W-0, W-1, W-4 | 2A, 2B |
| **2D** Rejestr decyzji | tabele decyzji i ich linii, zapis decyzji z §7.6, cofnięcie, unieważnienie przez wyzwalacz i przy nieaktualnej migawce | `deep` (dane trwałe, współbieżność; najtrudniejszy z listy) | W-0, W-1, W-5 | 2C |
| **2E** Ekran wyniku | `reconcile.php`, uprawnienie, menu, teksty, opis pozycji banku | `deep` (uprawnienia, CSRF, deskryptor) | W-6, W-7, W-8 | 2D (ekran samego wyniku bez decyzji: po 2C) |
| **2F** Odsyłacz do natywnego uzgodnienia | odsyłacz z §10, proponowany numer wyciągu, stan „potwierdzone natywnie” z odczytu | `standard` | W-8 | 2E |
| **2G** Odbiór D4 na harnessie | R2-B1…R2-B4 w całości na danych fikcyjnych, UZG-63 | `deep` | — | 2F |

Kryteria akceptacji (I = harness Dolibarra, J = jednostkowy, K = kontraktowy, E = HTTP na harnessie):

**2P**

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2P-1 | Tożsamość zawiera nazwaną wersję przepisu; zmiana stałej zmienia każdą tożsamość; `of()` i `forStatement()` nadal równe; klej może odczytać wersję | J |
| 2P-2 | Plik z rachunkiem opisanym przez `Othr/Id` parsuje się bez błędu; identyfikator jest dostępny w pamięci i nie występuje w `toArray()` ani w `json_encode` (jak IBAN, D2); `mixed_accounts` rozróżnia takie rachunki | J |
| 2P-3 | `AccountMatch`: ten sam identyfikator w różnym zapisie (spacje, wielkość liter) `ok`; inny identyfikator albo waluta `mismatch`; brak identyfikatora po którejkolwiek stronie blokuje z nazwanym powodem; rekord w kształcie §6 i bez wartości identyfikatora | J |
| 2P-4 | Macierz wariantów, każdy z testem i wynikiem zapisanym w specyfikacji: referencje tylko na wpisie, tylko na szczególe, brak referencji; nakładające się eksporty z tą samą i z różną referencją tej samej operacji (różna: grupa niejednoznaczna, zero par, różnica mostka); brak `TxsSummry`; księgowanie zbiorcze z awizem dopinanym po `AcctSvcrRef`, po `NtryRef` i bez trafienia; `BookgDt/DtTm`; status w trzech postaciach; okres złożony z wyciągów dziennych; wyciąg wielowalutowy | J |
| 2P-5 | Po W-9: `681.250` w walucie o wykładniku 2 daje 68125, `681.251` daje `invalid_amount`, dla kwot wpisów i dla sum podsumowania | J |
| 2P-6 | Po W-10: fikstury statyczne przechodzą walidację schematem ISO 20022 swojej wersji | J (stan: §26.4 — mechanizm zrobiony, walidacja na schematach ISO nieuruchomiona) |

**2A**

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2A-1 | Aktywacja tworzy obie tabele, ponowna aktywacja jest bezpieczna; kolumny `fk_account`, `entity`, `mode` i wartości `mode` równe stałym `AccountModePolicy` (K1); plik SQL z komentarzem o K1 | I |
| 2A-2 | `tests/harness/run-integration.sh --group pending-d3-part2`: 10 z 10 zielone; testy bez zmian poza ciałem `AccountModeFixture::set()` i dopisaną asercją komunikatu odmowy (G2-6, §23.4); potem grupa wchodzi do przebiegu domyślnego | I, E |
| 2A-3 | Przebieg domyślny zielony: w trybie `import` import zapisuje każdy wpis raz (`ImportModeWritesTest`); UZG-02 | I, E |
| 2A-4 | UZG-06: brak tabeli trybu albo błąd zapytania = odmowa importu i podglądu z komunikatem wskazującym ponowną aktywację modułu; zero zapisów | I |
| 2A-5 | UZG-04: `reconcile` tylko dla rachunku z `canBeConciliated()`; zmiana wymaga administratora i tokenu; każda zmiana dopisuje wiersz historii; `reconcile → import` odmówione (P2) | I, E |
| 2A-6 | UZG-05: rachunek innego podmiotu nie jest na liście, nie da się mu ustawić trybu identyfikatorem podanym wprost, a import na nim jest odmawiany | I |
| 2A-7 | Aktualizacja: baza w stanie sprzed przyrostu z zaimportowanymi liniami; po podmianie kodu i ponownej aktywacji `FinancialSnapshot`, `llx_bankimport_statement` i `llx_bankimport_line_ref` bez zmian, każdy rachunek `unset`; po wyborze `import` ponowny import tego samego pliku daje same pominięcia | I |
| 2A-8 | `WritePathChokePointTest`: inwentarz zapytań rośnie wyłącznie o tabele trybu; `writePlan()` pozostaje jedynym miejscem zapisu rdzenia; tryb czytany raz na żądanie i rachunek, nie na wpis | K, J |
| 2A-9 | Teksty w plikach językowych; punkt w „Niewydane”: po aktualizacji administrator wybiera tryb każdego używanego rachunku; wersja bez zmian | przegląd |

**2B**

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2B-1 | Fikcyjny miesiąc na harnessie (rachunek i linie utworzone API Dolibarra w fiksturze testu): wynik usługi równy tabeli oczekiwań (pary, braki po obu stronach, grupa niejednoznaczna, w drodze, paczka pełna i częściowa, mostek z różnicą 0) | I |
| 2B-2 | Kwoty linii z bazy dają te same jednostki minimalne co zaokrąglenie Dolibarra, dla wartości granicznych, ujemnych i największych dozwolonych (D25) | I |
| 2B-3 | UZG-27: plik innego rachunku albo waluty odrzucony przed parowaniem; identyfikator rachunku nie trafia do bazy ani do logu na poziomie debug | I |
| 2B-4 | Rachunek innego podmiotu podany wprost: odmowa; linie obcego rachunku nigdy nie wchodzą do wejścia silnika | I |
| 2B-5 | UZG-03 dla kleju: zero zapytań modyfikujących poza `bankimport_` i zero wywołań zapisu rdzenia w plikach kleju; po przeliczeniu `FinancialSnapshot` bez zmian | K, I |
| 2B-6 | Brak bufora: zmiana kwoty linii między dwoma przeliczeniami zmienia wynik drugiego | I |
| 2B-7 | Okno dat i `transitDays` z konfiguracji modułu, wartości domyślne z `MatchRules`; brak liczby w kodzie kleju | J, I |

**2C**

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2C-1 | UZG-60: plik w katalogu dokumentów modułu pod nazwą ze skrótu, bajt w bajt; ponowne wczytanie nie dodaje wierszy ani plików | I |
| 2C-2 | Ten sam wyciąg z innego pliku: dodatkowe źródło, bez nowego wyciągu; ten sam rachunek i okres z inną treścią: `statement_content_conflict`, nic nie nadpisane | I |
| 2C-3 | Przerwanie między zapisem pliku a wierszami: ponowne wczytanie doprowadza rejestr do tego samego stanu | I |
| 2C-4 | Nagłówki są danymi pochodnymi: usunięcie wierszy nagłówków i przeliczenie z archiwum odtwarza je co do wartości | I |
| 2C-5 | Ciągłość liczona z rejestru; przerwa w jednej walucie nie wpływa na drugą; żadna tabela modułu nie zawiera identyfikatora rachunku z pliku (UZG-63 dla tego przyrostu) | I |
| 2C-6 | `FinancialSnapshot` bez zmian; istniejące tabele modułu z trybu `import` bez zmian | I |

**2D**

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2D-1 | UZG-61: decyzje tylko dopisywane; cofnięcie to nowy wiersz; stan na dowolną chwilę odtwarzalny z historii | I |
| 2D-2 | UZG-62: usunięcie linii w Dolibarrze dopisuje unieważnienie i nie blokuje usunięcia nawet przy błędzie modułu | I |
| 2D-3 | Odwracalność N-1: decyzje zapisane pod przepisem tożsamości n, po podmianie przepisu na testowy n+1, są odnajdywane przez współrzędne źródła i obowiązują dalej dla tych samych pozycji; pozycja, której nie da się wskazać jednoznacznie, daje `stale_assignment`, nie cichą zmianę | I |
| 2D-4 | Każda decyzja z §7.6 przechodzi przez `ManualDecisionValidator` i ponowne przeliczenie w chwili zapisu; nieaktualna propozycja jest odrzucana | I |
| 2D-5 | Dwie równoczesne decyzje sięgające po tę samą linię albo pozycję: obowiązuje jedna, druga jest odrzucona (R9) | I |
| 2D-6 | Uprawnienie i token; R2-B3; `FinancialSnapshot` bez zmian | I, E |

**2E, 2F, 2G:** UZG-64 i R2-B4 (c)(d) dla 2E; UZG-65…67 i R2-B4 (e) dla 2F; UZG-63, UZG-69 (część I) i R2-B1…R2-B3 w pełnym przebiegu dla 2G. Kryteria szczegółowe pisze sesja przyrostu po decyzjach W-6…W-8.

### 25.5 Przyrosty „po N1”

| Przyrost | Co wnosi N1 | Poziom |
| --- | --- | --- |
| **N-A** Strojenie wartości domyślnych okna dat i `transitDays` (P11) | liczby fałszywych braków i niejednoznaczności na prawdziwym miesiącu | `standard` |
| **N-B** Potwierdzenie przepisu tożsamości i odcisku (P3) | czy `AcctSvcrRef` jest stabilny i na którym poziomie; wynik: bez zmian albo przepis 2 z przeliczeniem decyzji (mechanizm z 2D-3). **Brama przed publicznym wydaniem (D5) zawierającym rejestr decyzji** | `deep` |
| **N-C** Reguła dopięcia camt.054, jeśli bank łączy inaczej niż §9.3 | rzeczywisty klucz; czysta logika, bez migracji | `deep` |
| **N-D** Miesiąc wzorcowy (N2), R2-B1…R2-B4 na kopii z danymi rzeczywistymi, ręczna część UZG-68 i UZG-69 | odbiór z właścicielem; wyniki poza repozytorium | nadzorowany |

Po N1 nie zostaje żadna budowa schematu ani ekranu.

### 25.6 Harness

| Harness | Stan | Dla |
| --- | --- | --- |
| `CamtFixtureBuilder` z przełącznikami wariantów (poziom referencji, brak `TxsSummry`, `DtTm`, `Othr/Id`, zera końcowe) | rozszerzenie istniejącego (`tests/Support/CamtFixtureBuilder.php`) | 2P |
| Schematy ISO 20022 do walidacji fikstur | brak; W-10 | 2P-6 |
| Jednorazowy Dolibarr 24.0.4 (`tests/harness/`), `FinancialSnapshot`, `HttpSession` | jest (§23) | 2A…2G |
| Wariant aktualizacji: instancja aktywowana na drzewie commita sprzed przyrostu (osobne drzewo robocze Git montowane zamiast bieżącego), potem podmiana montowania i ponowna aktywacja | brak | 2A-7, potem każdy przyrost ze schematem |
| Rachunek drugiego podmiotu w fiksturze (wiersz `llx_bank_account` z innym `entity`) | brak | 2A-6, 2B-4 |
| `LedgerFixture`: linie bankowe i uzgodnienia tworzone API Dolibarra z tabeli scenariusza; tabela oczekiwań fikcyjnego miesiąca | brak (`MatchInputBuilder` jest tylko dla czystego silnika) | 2B, 2D, 2G |
| Migawka tabel modułu i katalogu dokumentów oraz wyszukanie wzorca identyfikatora rachunku w zrzucie bazy i logu debug | brak | 2C, 2G |
| Strona ustawień i ekran wyniku przez `HttpSession` (logowanie, token, formularze) | częściowo (`ImportPage`) | 2A-5, 2E, 2F |

Testy integracyjne nie były wtedy w CI (§23.6; od §37 są); po 2A grupa blokady staje się strażą ścieżki zapisu, więc pytanie o CI z raportu 18.12 zyskuje na wadze.

### 25.7 Decyzje wymagające właściciela

**Przyjęte przez właściciela 2026-12-19: W-0…W-10 według rekomendacji** (zapis sesji głównej; `AGENTS.md` „Decyzje właściciela”). Skutek W-5: sformułowanie w `odbior-ebics.md` §7.4 do poprawienia w przyroście 2C lub 2D.

| Nr | Decyzja | Rekomendacja | Odrzucona alternatywa |
| --- | --- | --- | --- |
| W-0 | Zatwierdzenie tej specyfikacji w zakresie potrzebnym przyrostom „teraz” (plan przewiduje D2 po N1) | zatwierdzić §3–§4 dla 2A od razu; §5–§11 w brzmieniu tej sekcji przed 2B–2D | czekać z całością na N1 |
| W-1 | Zmiana decyzji P6 z 2026-12-17 („budowa schematu po N1”) | budować teraz: tabele trybu (żadnej zależności od N1), dowody i nagłówki wyciągów, decyzje z wersją przepisu; warunek: publiczne wydanie z rejestrem decyzji dopiero po N-B | zostawić: stoją 2A…2G, a z nimi D6-3, C3, H2 i H3 |
| W-2 | Zgoda na zmianę ścieżki zapisu (`writePlan()`, `processFile()`, `import.php`): blokada dodaje wyłącznie odmowy, w trybie `import` nic się nie zmienia | zgoda; przyrost 2A w trybie max, bo Red jest gotowy, a kontrola dodatnia istnieje | przyrost nadzorowany |
| W-3 | Zachowanie po aktualizacji z 0.0.18 (§4.1, §17 pkt 1): każdy rachunek zaczyna jako `unset` i import stoi do wyboru trybu | tak, bez migracji danych; komunikat i punkt w dzienniku zmian | automatyczne `import` dla rachunków z liniami modułu (moduł sam rozstrzygałby, kto zapisuje na rachunku) |
| W-4 | Nagłówki wyciągów trybu `reconcile` w **nowej** tabeli (kwoty w jednostkach minimalnych, dowód, okres, odcisk), bez zmiany opublikowanej `llx_bankimport_statement` i bez ruszania zapisu „usuń i wstaw” importu; P12: łańcuch sald trybu `reconcile` z nowej tabeli, stara czytana tylko dla ciągłości przy przejściu `import → reconcile` | tak | §11: rozszerzenie opublikowanej tabeli i zmiana zapisu importu (migracja plus zmiana ścieżki importu) |
| W-5 | Tabele wpisów i szczegółów w v1 | **B: nie budować**; pozycje banku wyliczane z archiwum przy każdym przeliczeniu, decyzja niesie tożsamość, wersję przepisu, współrzędne źródła i migawkę strony banku. Skutek: zależność od N1 ograniczona do jednej kolumny, mniej danych osobowych w bazie. Wymaga poprawki sformułowania w zatwierdzonej `odbior-ebics.md` §7.4 (źródło dodatkowe na poziomie wyciągu) | A: §11 bez zmian (utrwala przepis tożsamości i dopięcie camt.054 przed N1) |
| W-6 | P5: uprawnienie `reconcile` | dodać w 2E jako kolejny numer modułu; D0b migruje oba uprawnienia razem | czekać na D0b (ekran stoi) |
| W-7 | Opis pozycji banku na ekranie (kontrahent, tytuł): wydzielenie odczytu z `EntryPlan::planXmlEntry()` do wspólnego pomocnika; teksty tylko w pamięci | tak, osobnym krokiem jak §12.5, z testem niezmienności planu importu | ekran bez opisów; drugi odczyt tych samych pól (duplikacja) |
| W-8 | P8: testy end-to-end | poziom HTTP istniejącym `HttpSession`, bez nowej zależności; przeglądarka dopiero, gdy coś zależy od JavaScriptu | nowe narzędzie przeglądarkowe od razu |
| W-9 | D5 (przyjęte 2026-12-17 „do sprawdzenia w N1”): zera końcowe ponad wykładnik waluty | przyjmować jako tę samą wartość, cyfry niezerowe odrzucać; rozstrzyga standard, nie plik jednego banku | zostawić ścisłość do N1 |
| W-10 | Schematy ISO 20022 jako pliki testowe w repozytorium (paczka wydania wyklucza `tests`) | tak, jeśli warunki ich rozpowszechniania na to pozwalają; inaczej walidacja opcjonalna ze ścieżki podanej zmienną środowiskową | bez walidacji schematem |

### 25.8 Decyzje sesji [do potwierdzenia] i ograniczenia analizy

- Podział na przyrosty 2P, 2A…2G i ich kolejność. Powód: 2A zamyka ryzyko P0 (podwójny zapis) niezależnie od reszty; 2B dowodzi wyniku przed jakimkolwiek schematem rejestru. Odrzucona alternatywa: jeden przyrost „baza i ekrany”.
- `account_match` przy braku identyfikatora rachunku po którejkolwiek stronie blokuje parowanie (2P-3). Powód: `skipped` wpuściłby plik obcego rachunku. Odrzucona alternatywa: ostrzeżenie.
- Reguły parowania w v1 jako stałe Dolibarra modułu, bez nadpisania dla rachunku (§7.2 przewiduje je „z możliwością”). Powód: nadpisanie wymaga kolumn albo tabeli, a nikt go jeszcze nie potrzebuje.
- Niesprawdzone w tej sesji: typy kwot w plikach XSD (N-5 opiera się na zapisie z D5 i na regułach liczb dziesiętnych XML; potwierdza 2P-6); dokumenty Swiss Payment Standards nie były czytane, więc sekcja nie przypisuje im żadnego wymagania; zachowanie natywnego ekranu z §10 znane nadal tylko z kodu rdzenia; harness nie był uruchamiany.

## 26. Przyrost 2P: zgodność ze standardem w czystej logice (2026-12-19, tryb max, `deep`)

Sesja zadaniowa na polecenie sesji głównej (słowa właściciela z 19.12: tryb max, „budujemy narzędzia uniwersalne a nie pod nas”). Zakres: kryteria 2P-1…2P-4 z §25.4. 2P-5 (W-9) i 2P-6 (W-10) dołączone po decyzji właściciela z 2026-12-19 (`94c40d0`), kroki 3 i 4. Bez schematu, bez ścieżki zapisu: `writePlan()`, `processFile()`, `import.php`, SQL i deskryptor bez zmian. Klasy nadal nie są wywoływane przez żaden ekran ani import, więc zmiana nie jest widoczna dla użytkownika i nie dodaje punktu do dziennika zmian.

### 26.1 Krok 1: 2P-1, 2P-2, 2P-3

| Kryterium | Implementacja | Testy |
| --- | --- | --- |
| 2P-1 wersja przepisu tożsamości | `EntryIdentity::RECIPE = 'entry-identity-1'` (publiczna, klej czyta ją wprost) jako pierwsze pole skrótu każdego wpisu; skrót szczegółu zaczyna się od pól wpisu, więc obejmuje ją każda tożsamość | `EntryIdentityTest::test_2p1_*`: nazwa wersji; odtworzenie skrótu każdego z czterech rodzajów (wpis z referencją, wpis złożony, szczegół z referencją, szczegół po pozycji) z `RECIPE` na początku; tożsamości wzorcowe przypięte w `GOLDEN` pod kluczem wersji (zmiana pól bez nowej wersji albo nowa wersja bez nowego wiersza wywraca test). Równość `of()` i `forStatement()`: istniejący `test_g2_1_for_statement_gives_exactly_the_identities_of_single_calls` |
| 2P-2 rachunek bez IBAN | `CamtParser` czyta `Acct/Id/Othr/Id`, gdy nie ma `Acct/Id/IBAN`; pole `CanonicalStatement::accountOtherId` tylko w pamięci (poza `toArray()`); `CanonicalStatement::sameAccountAs()` jedyną definicją porównania plik–plik, używaną przez `MatchInput` (`mixed_accounts`) i `CamtDetailLinker` | `AccountWithoutIbanTest` (5 testów): odczyt, brak pola przy IBAN, brak numeru w `toArray()` i `json_encode`, `mixed_accounts` dla dwóch numerów `Othr` i dla IBAN wobec `Othr`, awizo innego rachunku `Othr` niedopięte |
| 2P-3 `AccountMatch` | nowa czysta klasa `AccountMatch::check(wyciąg, waluta Dolibarra, IBAN Dolibarra, numer rachunku Dolibarra)`; rekord §6 przez `StatementChecks::record()` (upublicznione zamiast kopii), normalizacja przez `StrongIds::normalize()` (upublicznione zamiast kopii) | `AccountMatchTest` (7 testów, 15 przypadków z zestawami danych): ten sam IBAN (także z kreskami i kropkami) i numer `Othr` w innym zapisie `ok`, po obu stronach; interpunkcja w numerze `Othr` znacząca; inny IBAN, inny numer, inna waluta, brak identyfikatora w pliku, brak lub pusty po stronie Dolibarra (dla obu rodzajów) `mismatch` z nazwanym powodem i blokujące; identyfikator przed walutą; rekord bez żadnego identyfikatora rachunku; kształt rekordu równy rekordom `StatementChecks::run()` |

**Znalezisko (naprawione w tym kroku):** `CamtDetailLinker` porównywał rachunek tylko polem `accountIban`, więc dla dwóch rachunków opisanych `Othr/Id` (oba `null`) dopinał awizo jednego rachunku do wyciągu drugiego. Red niżej.

Dowody Red (`vendor/bin/phpunit --no-progress <plik>`, przed kodem produkcyjnym, przy gotowych zmianach `CamtFixtureBuilder` i `MatchInputBuilder` o przełącznik `otherId`):

| Plik | Wynik Red |
| --- | --- |
| `tests/Unit/Reconcile/EntryIdentityTest.php` | Tests: 14, Errors: 3 — `Undefined constant BankImport\Reconcile\EntryIdentity::RECIPE` (trzy nowe testy) |
| `tests/Unit/Reconcile/AccountWithoutIbanTest.php` | Tests: 5, Errors: 2, Failures: 2 — `LogicException: unknown_property: accountOtherId` (×2); „oczekiwano odrzucenia wyciągów dwóch rachunków: inny numer Othr”; linker zwrócił dopięcie `NTF-2` innego rachunku (`linked` niepuste) |
| `tests/Unit/Reconcile/AccountMatchTest.php` | Tests: 4, Errors: 5 — `Class "BankImport\Reconcile\AccountMatch" not found` |

Pierwsza implementacja: jedna porażka zamierzona (`GOLDEN` z wartościami zastępczymi przed policzeniem wzorca); wartości wpisane z wyniku przepisu 1, potem pełny zestaw zielony. Kontrola siły testów (mutacje, każda cofnięta): `sameAccountAs()` bez `Othr/Id` 2 porażki; tożsamość złożona bez `RECIPE` 2; `AccountMatch` bez odmowy przy braku identyfikatora Dolibarra 3; bez normalizacji zapisu 3.

Decyzje sesji [do potwierdzenia]:

| Nr | Decyzja | Powód | Odrzucona alternatywa |
| --- | --- | --- | --- |
| D2P-a | Wersja przepisu `entry-identity-1` jest pierwszym polem skrótu; wszystkie tożsamości zmieniły wartość względem D3 części 1 | żadna tożsamość nie jest jeszcze nigdzie zapisana (brak tabel), więc zmiana nic nie unieważnia; od teraz każda zmiana przepisu jest świadoma (test `GOLDEN`) | wersja tylko obok tożsamości, poza skrótem: stary i nowy przepis mogłyby dać ten sam skrót dla różnych pozycji |
| D2P-b | Z `Othr` czytany jest tylko `Id`; `SchmeNm` i `Issr` nie są czytane ani porównywane | ten sam rachunek przysłany dwoma kanałami (camt.053 i camt.054) może raz nieść schemat, a raz nie; porównanie schematu odrzucałoby dopięcie i mieszało rachunek sam ze sobą | porównanie `Id` razem ze schematem i wystawcą |
| D2P-c | Porównanie plik–plik (`sameAccountAs()`) dokładne, bez normalizacji, jak dotąd dla IBAN; `AccountMatch` normalizuje zapis obu stron, bo po stronie Dolibarra numer wpisuje człowiek: IBAN do postaci kanonicznej istniejącego `IbanPseudonymizer::canonicalize()` (same litery i cyfry), `Othr/Id` przez `StrongIds::normalize()` (bez białych znaków, wielkie litery; interpunkcja zostaje, bo to dowolny tekst) | plik banku ma jeden zapis; nadmierna zgodność plik–plik byłaby błędem niebezpiecznym, zbędna odmowa — bezpiecznym | normalizacja także plik–plik |
| D2P-d | `AccountMatch` porównuje identyfikatory tego samego rodzaju: IBAN z IBAN, `Othr/Id` z numerem rachunku Dolibarra; brak identyfikatora potrzebnego rodzaju po stronie Dolibarra to `ledger_account_id_missing` | wyprowadzenie BBAN z IBAN zależy od kraju i banku; odmowa jest bezpieczna i ma nazwany powód | porównanie krzyżowe (numer krajowy wycięty z IBAN) |
| D2P-e | Rekord `account_match` niesie jeden powód; identyfikator sprawdzany przed walutą; przy niezgodności waluty `expected` = waluta Dolibarra, `actual` = waluta pliku; identyfikator rachunku nigdy w rekordzie | kody walut nie są danymi osobowymi i pomagają zrozumieć odmowę; numer rachunku nie może trafić do logu ani bazy (UZG-63) | rekord z dwoma powodami; rekord bez kodów walut |
| D2P-f | `StrongIds::normalize()`, `StatementChecks::record()` i `IbanPseudonymizer::canonicalize()` upublicznione | zasada bez duplikacji: jedna normalizacja identyfikatorów i jeden przepis na rekord kontroli | kopia w `AccountMatch` |

Bramka 1 (przegląd w sesji): poprawność `sameAccountAs()` (pusta lista wyciągów, IBAN wobec `Othr`, dwa razy brak identyfikatora — zgodność plik–plik, którą blokuje dopiero `AccountMatch` powodem `file_account_id_missing`); prywatność (numer tylko w polu prywatnym, kody błędów stałe); podwójne linie, uprawnienia, CSRF i ścieżka zapisu nie dotyczą (czysta logika, brak punktu wejścia). Bez nowych zgłoszeń poza znaleziskiem w linkerze.

Bramka 2 (jeden recenzent Opus, tylko odczyt, niezatwierdzony diff kroku 1):

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2P-1 | średnia | Tekst specyfikacji poza §26 (§6, UZG-27, D10, D20, N-9, E11) mówił o porównaniu samym IBAN | poprawione w tym kroku |
| G2P-2 | niska | Liczby testów w §26.1 niezgodne; „pusty numer Dolibarra” sprawdzony tylko dla IBAN | poprawione; dopisany zestaw `Dolibarr z numerem pustym` |
| G2P-3 | niska | Dwie normalizacje IBAN: istniejący `IbanPseudonymizer::canonicalize()` usuwa każdy znak spoza liter i cyfr, `AccountMatch` tylko białe znaki (zbędna odmowa dla `CH42-9999-…`); komentarz „jedyna normalizacja” nieprawdziwy | poprawione z Red: gałąź IBAN używa upublicznionego `canonicalize()`, komentarz poprawiony; test `test_2p3_iban_with_any_separator_matches_but_the_other_identifier_keeps_its_punctuation` (Red: `account_id_mismatch` zamiast `ok`) |
| G2P-4 | niska | Nazwa `account_match` dwa razy jako tekst (`BLOCKING_CHECKS`, `AccountMatch::CHECK`) | zostawione: test `test_2p3_record_has_the_shape_of_the_other_statement_checks` pilnuje zgodności, a odwołanie w `BLOCKING_CHECKS` wymagałoby cyklicznego `require_once` między klasami |
| G2P-5 | niska | Komentarz `sameAccountAs()` twierdził, że walutę porównują wywołujący | poprawione |
| G2P-6 | niska | `MatchInputBuilder` z samym `otherId` budował wyciąg z IBAN i `Othr` naraz; dwie gałęzie `Othr` w `CamtFixtureBuilder` | poprawione |
| G2P-7 | informacja | Komentarze wyliczające wywołujących i opisujące klej w czasie teraźniejszym | poprawione |
| G2P-8 | informacja | Normalizacja po stronie pliku niechroniona testem | dopisany `test_2p3_file_side_notation_is_normalized_too` (zielony od razu: utrwala zachowanie) |
| G2P-9 | informacja | Zrzut `print_r`/`var_dump` wyciągu pokazuje `accountIban` i `accountOtherId` (istniejące, B1-10) | poprawione z Red: `CanonicalStatement::__debugInfo()` zwraca `toArray()`; test `test_2p2_debug_dump_of_a_statement_shows_no_account_identifier` (Red: zrzut zawierał numer). `var_export` nadal pokazuje pola prywatne; zakaz zrzucania modelu do logu z B1-10 obowiązuje dalej |

Kontrole kroku 1: `vendor/bin/phpunit` (PHP 8.3) OK, 494 testy; `php -l` zmienionych plików na 8.3 czysto (lint na 8.0 robi CI po pushu); formatera i analizy statycznej repozytorium nie ma w `composer.json` (dokument stanu), więc nie zostały uruchomione.

### 26.2 Krok 2: 2P-4, macierz wariantów standardu

`tests/Unit/Reconcile/StandardVariantMatrixTest.php`: każdy wariant przechodzi cały czysty przebieg w kolejności, którą przyjmie klej w 2B — plik XML z `CamtFixtureBuilder` → `CamtParser` → `AccountMatch::check()` dla wyciągów i awiz (dokumenty innego rachunku albo waluty odpadają przed dopięciem, jak zakłada `CamtDetailLinker`) → `CamtDetailLinker` → `StatementChecks::run()` (do silnika tylko wyciągi bez kontroli blokującej) → `ReconcileEngine::match()`. Kod produkcyjny bez zmian.

| Wariant | Test (`test_2p4_…`) | Wynik |
| --- | --- | --- |
| Referencje tylko na wpisie (`Ntry/AcctSvcrRef`, szczegół bez `Refs`) | `references_only_on_the_entry` | para na poziomie wpisu, `strong_id` rodzaju `acct_svcr_ref`; tożsamość pozycji równa tożsamości wpisu z tą samą referencją i innymi atrybutami, czyli liczona z referencji |
| Referencje tylko na szczególe (`TxDtls/Refs`, wpis bez `AcctSvcrRef`) | `references_only_on_the_detail` | wpis bez referencji, szczegół z `AcctSvcrRef` i `EndToEndId`; para wpisu `strong_id` rodzaju `end_to_end_id` (linia z `EndToEndId`) albo `acct_svcr_ref` (linia z referencją szczegółu: N-2, referencja szczegółu zastępuje referencję wpisu jednoszczegółowego) |
| Brak referencji | `no_references_at_all_pairs_by_attributes` | pary `attributes` (także obciążenie, data w oknie); `duplicate_reference` `skipped` |
| Nakładające się eksporty, ta sama referencja (inny `NtryRef` w każdym eksporcie) | `overlapping_exports_with_the_same_reference_are_one_position` | jedna pozycja, jedna para, zero grup, zero konfliktów, mostek 0 |
| Nakładające się eksporty, różna referencja tej samej operacji (N-1) | `overlapping_exports_with_different_references_of_one_operation_stay_open` | linia bez referencji: dwie pozycje, **grupa niejednoznaczna 2 + 1, zero par, różnica mostka = kwota operacji (12000)**. Linia z referencją `B-1` z pierwszego importu (przypadek typowy): para `strong_id` z pozycją `B-1`, pozycja `B-1-X` w `missingInLedger` z oznaczeniem `strong_id_contradiction`, różnica mostka 12000. W obu przypadkach żadnej błędnej pary; w drugim wynik podsuwa dopisanie linii, której nie ma, a ostrzega przed tym tylko mostek i oznaczenie |
| Nakładające się eksporty bez żadnych referencji (dopisane: wynika z N-1 i N-2) | `overlapping_exports_without_references_merge_by_attributes_and_ordinal` | tożsamość złożona nie zawiera wyciągu, więc ten sam dzień w dwóch eksportach scala się (atrybuty i numery kolejne bliźniaków zgodne); bliźniaki zostają grupą niejednoznaczną 2 + 2 jak w jednym eksporcie; mostek 0 |
| Rozłączne eksporty tego samego dnia, w każdym jeden z dwóch identycznych wpisów bez referencji (dopisane po bramce 2) | `disjoint_exports_each_with_one_twin_merge_and_lose_one_operation` | **oba wpisy dostają tę samą tożsamość złożoną i scalają się: jedna operacja znika z wyniku**; grupa niejednoznaczna 1 pozycja + 2 linie, różnica mostka −5000. Błędnej pary nie ma, a mostek ujawnia brak, ale lista pozycji jest niepełna. Utrwalone testem, nie poprawione (niżej) |
| Brak `TxsSummry` | `missing_transaction_summary_is_skipped_not_blocking` | `entry_count`…`net_entry` `skipped`, brak blokady, para |
| Księgowanie zbiorcze, awizo dopięte po `AcctSvcrRef` | `collective_booking_takes_its_details_from_the_notification` (zestaw „po AcctSvcrRef”; `NtryRef` awiza celowo inny) | dopięcie, dwie pary na poziomie szczegółów `strong_id`, `batch_complete` |
| …po `NtryRef` (wyciąg bez `AcctSvcrRef`) | ten sam test, zestaw „po NtryRef” | jak wyżej |
| …bez trafienia | `collective_booking_without_a_notification_hit_stays_whole` | awizo `no_match`; wpis 600,00 w `missingInLedger`, linie szczegółów w `missingInStatement`, zero par (paczka nie jest dzielona bez szczegółów) |
| `BookgDt/DtTm` zamiast `Dt` | `booking_date_given_as_date_time_uses_its_date_part` | data z części daty, bez przeliczania strefy (`2026-01-15T23:30:00-11:00` → 15 stycznia, choć w UTC to 16); para |
| Status w trzech postaciach (tekst .04, `Cd` .08, `Prtry` .08) | `entry_status_in_all_three_forms_gives_the_same_model` | ten sam model `toArray()` i ta sama para |
| Okres złożony z wyciągów dziennych | `period_made_of_daily_statements` | trzy wyciągi jednego pliku, `continuity` `ok`, trzy pary, mostek 0 |
| Wyciąg wielowalutowy (dwa `Stmt` jednego IBAN: CHF i EUR) | `multi_currency_statement_only_the_account_currency_reaches_the_engine` | `AccountMatch` dla rachunku CHF: CHF `ok`, EUR `currency_mismatch` (blokuje); do silnika trafia tylko CHF (wynik bez wykluczeń). Druga zapora: bez `AccountMatch` silnik wyklucza wpis EUR (`currency_mismatch`, R1) i wynik jest ten sam |

Dowód Red: **brak — testy charakteryzujące**, zielone przy pierwszym uruchomieniu (14 testów, 85 asercji; po bramce 2: 15 testów, 104 asercje, także zielone od razu), bo opisują zachowanie części 1, które okazało się zgodne z oczekiwaniem z §25.2 dla każdego wariantu. Pierwsze uruchomienie upadło z winy testu (metoda pomocnicza `run()` kolidowała z `TestCase::run()`; nazwa zmieniona). Próba z nakładającymi się eksportami bez referencji dała najpierw różnicę mostka −5000 z błędu fikstury (saldo otwarcia drugiego eksportu); poprawiona fikstura, nie kod. Zamiast Red — kontrola siły testów (mutacje kodu produkcyjnego, każda cofnięta): status bez `Prtry` 1 porażka; data bez `DtTm` 1; tożsamość wpisu zawsze złożona 1 (pierwsza wersja testu „ta sama referencja” tego nie wykrywała, bo oba eksporty miały ten sam `NtryRef` — test wzmocniony innym `NtryRef`, co jest też bliższe praktyce banków); tożsamość złożona zależna od wyciągu 1; linker bez klucza `NtryRef` 1; brak `TxsSummry` liczony jak zero 1.

Wnioski dla N1 i 2B (bez zmian kodu):

- Ryzyko N-1 (zmienna referencja tej samej operacji) nie daje błędnej pary w żadnym sprawdzonym wariancie: wynikiem jest grupa niejednoznaczna albo pozycja z oznaczeniem `strong_id_contradiction`, zawsze z różnicą mostka. Przy linii z referencją z poprzedniego importu wynik podsuwa jednak dopisanie linii, której nie ma — ekran 2E musi pokazać oznaczenie i mostek obok takiej pozycji.
- **Ryzyko tożsamości złożonej (nowe, do N-B):** numer kolejny liczy tylko wpisy o identycznych atrybutach, więc dwa eksporty dają tyle pozycji, ile jest bliźniaków w eksporcie liczniejszym. Rozłączne eksporty tego samego dnia z jednym bliźniakiem każdy (wyciągi w ciągu dnia) scalają dwie operacje w jedną; ujawnia to tylko mostek i linia bez pozycji. Wyciąg dzienny i miesięczny camt.053 obejmują cały dzień, więc pełne eksporty tego nie wywołują. Kod bez zmian, bo każda poprawka zmienia przepis tożsamości (np. okres wyciągu w tożsamości złożonej rozdziela też uczciwie nakładające się eksporty bez referencji, czyli zamienia utratę na zdublowanie): decyzja należy do N-B razem z P3; do tego czasu zachowanie przypina test.

Bramka 1 kroku 2: przegląd fikstur (fikcyjne, salda i sumy spójne), brak zmian kodu produkcyjnego; znalezisko o eksportach bez referencji (scalanie po atrybutach) zapisane w tabeli.

Bramka 2 kroku 2 (jeden recenzent Opus, tylko odczyt; błędów w kodzie produkcyjnym nie znalazł):

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2P-10 | średnia | Wariant wielowalutowy nie dowodził, że EUR nie trafia do silnika (silnik sam go wyklucza) | poprawione: asercja braku wykluczeń na ścieżce z `AccountMatch` |
| G2P-11 | średnia | Wniosek „ryzyko N-1 zawsze daje grupę niejednoznaczną” nieprawdziwy dla linii z referencją z poprzedniego importu | dopisany przypadek (para `strong_id` + `strong_id_contradiction`), wniosek zawężony |
| G2P-12 | średnia | Kierunek ryzyka eksportu przeciętego w ciągu dnia odwrotny: rozłączne eksporty scalają bliźniaki i gubią operację | dopisany test utrwalający, wniosek poprawiony, decyzja odłożona do N-B |
| G2P-13 | niska | `+01:00` nie dowodzi braku przeliczania strefy | `-11:00` (w UTC inny dzień) |
| G2P-14 | niska | Porównanie tożsamości pary z `B::identity()` tautologiczne | porównanie z wpisem o tej samej referencji i innych atrybutach |
| G2P-15 | niska | Kolejność przebiegu w teście inna niż zakłada `CamtDetailLinker` (`account_match` przed dopięciem) | poprawione w pomocniku i opisie |
| G2P-16 | niska | Rodzaj identyfikatora pary nie sprawdzany; ścieżka referencji szczegółu (N-2) niesprawdzona | asercje `strongIdType`, dopisany przypadek linii z referencją szczegółu |
| G2P-17 | niska | Kwoty awiza powtórzone liczbami | wyliczane z `NOTIFIED_DETAILS` i `COLLECTIVE` |
| G2P-18 | niska | Liczba asercji w specyfikacji (84 zamiast 85) | poprawione |
| G2P-19 | informacja | Wersja 04 z pominięciem pomocnika; podwójne `link()`; „Statementy”; `parse()` podobne do `CamtParserTest::parseOk` | pomocnik z wersją, słowo poprawione; podwójne `link()` zostawione (czytelność asercji); wspólny pomocnik dopiero przy trzeciej kopii |

### 26.3 Krok 3: 2P-5, zera końcowe (W-9)

Decyzja właściciela W-9 przyjęta 2026-12-19 (`94c40d0`, `AGENTS.md` „Decyzje właściciela”), więc krok dołączony do przyrostu. `Money::toMinor()`: część ułamkowa dłuższa niż wykładnik waluty jest skracana do wykładnika, jeśli nadmiar to same zera; cyfra niezerowa w nadmiarze nadal daje `invalid_amount`. Limit `MAX_MINOR` liczony po skróceniu (zera nie obchodzą limitu). Jedyny wywołujący to `CamtParser`, więc reguła obejmuje naraz kwoty wpisów, szczegółów, salda i sumy `TxsSummry`; ścieżka importu (`StatementSummary`, `EntryPlan`) nie używa `Money` i jest bez zmian.

| Kryterium | Test |
| --- | --- |
| 2P-5 `681.250` (CHF) → 68125; `681.251` → `invalid_amount`; kwoty wpisów i sumy podsumowania | `TrailingZerosTest`: 6 zestawów „ta sama wartość” (wykładnik 0, 2, 3, kwota zero, kwota największa), 5 zestawów „cyfra niezerowa” (wykładnik 0, 2 i 3; zielone od razu: utrwalają zachowanie zachowane), wyciąg z trzecim miejscem we wszystkich kwotach (saldo, `TxsSummry/Sum`, `TtlNetNtry`, wpis, szczegół) czytany bez błędu i z kontrolami bez blokady, ten sam wyciąg z cyfrą `1` daje `invalid_amount` w ścieżkach wpisu, szczegółu, salda i sumy |

Dowód Red (`vendor/bin/phpunit --no-progress tests/Unit/Reconcile/TrailingZerosTest.php`, przed zmianą `Money`): Tests: 12, Errors: 6, Failures: 1 — `InvalidArgumentException: invalid_amount` dla `681.250`, `681.25000`, `0.000` (CHF), `1500.000` (JPY), `1.0050` (BHD), `9999999999.990`; test parsera dostał listę błędów `invalid_amount` zamiast pustej. Mutacja „każdy nadmiar skracany” (cofnięta): 8 porażek.

Zmieniony istniejący test: `CamtParserRejectionTest::test_invalid_amounts_in_detail_balance_and_summary_are_located` miał w szczególe `10.000` jako kwotę błędną; po W-9 to kwota poprawna, więc szczegół dostał `10.001` (ten sam sens testu: lokalizacja błędu kwoty szczegółu). Kontrola krzyżowa z §18.9 obcinała zera z eksportu `double(24,8)` przed wywołaniem `toMinor()`; teraz nie byłoby to potrzebne dla zer, ale zaokrąglenie kwot `llx_bank` w kleju zostaje funkcjami Dolibarra (§12.1).

Bramka 1 kroku 3: reguła nie zmienia żadnej wartości po cichu (skracany jest wyłącznie nadmiar złożony z samych zer), limit po skróceniu, jedyny wywołujący `CamtParser`, ścieżka importu bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 0 średnich; poprawność potwierdzona dla wykładników 0, 2, 3, zera, limitu i długich ciągów zer. Uwagi poprawione: G2P-20 (niska) nieaktualny numer wiersza `Money.php:90` w N-5 — usunięty; G2P-21 (niska) D5 i §16a nadal kazały sprawdzać zera w N1 — dopisane rozstrzygnięcie W-9; G2P-22 (informacja) komentarz w `Money` mógł sugerować przyjmowanie każdej postaci `xs:decimal` — doprecyzowany; G2P-23 (informacja) §12.1 bez limitu `MAX_MINOR` (sprzed zmiany) — dopisany; G2P-24 (informacja) brak cyfry niezerowej przy wykładniku 3 — dopisany zestaw `1.0051` BHD.

### 26.4 Krok 4: 2P-6, walidacja schematem ISO 20022 (W-10)

W-10 (przyjęte 2026-12-19): schematy w repozytorium, **jeśli warunki ich rozpowszechniania na to pozwalają; inaczej walidacja opcjonalna ze ścieżki podanej zmienną środowiskową**. Warunków nie udało się sprawdzić: `www.iso20022.org` jest poza polityką sieci tej sesji (pobranie XSD: odmowa pośrednika 403; agent pobierający stronę warunków: błąd DNS). Bez potwierdzonych warunków schematy nie trafiają do publicznego repozytorium, więc zrobiona jest gałąź zastępcza W-10.

- `tests/Support/Iso20022Schema.php`: katalog schematów ze zmiennej `BANKIMPORT_ISO20022_XSD_DIR`; plik wybierany z przestrzeni nazw elementu głównego (`urn:iso:std:iso:20022:tech:xsd:camt.053.001.08` → `camt.053.001.08.xsd`); człon przestrzeni nazw musi mieć postać identyfikatora komunikatu (bez wyjścia poza katalog); walidacja `DOMDocument::schemaValidate()` bez sieci dzięki własnemu programowi ładującemu encje, który wpuszcza tylko pliki z katalogu schematów (`LIBXML_NONET` nie działa w `schemaValidate()`); wynik to lista błędów z numerem wiersza; brak pliku schematu, obca przestrzeń nazw, ostrzeżenie PHP i każdy błąd libxml (także pominięty import przy wyniku „poprawny”) to błąd, nie zaliczenie.
- `tests/Unit/Reconcile/Iso20022SchemaValidationTest.php`: walidacja wszystkich fikstur statycznych `tests/fixtures/reconcile/` (bez dwóch celowo zepsutych) i wyjścia `CamtFixtureBuilder` dla camt.053 i camt.054 w wersjach 04 i 08 (9 przypadków) — **pomijane bez zmiennej**, z komunikatem; mechanizm (wybór pliku, zgłoszenie błędu z wierszem, brak schematu, obca przestrzeń nazw, dokument niepoprawny składniowo) sprawdzany zawsze na własnym, minimalnym schemacie zastępczym zapisanym w katalogu tymczasowym.
- Dowód Red: `vendor/bin/phpunit --no-progress tests/Unit/Reconcile/Iso20022SchemaValidationTest.php` przed dodaniem klasy pomocniczej: `Error: Class "BankImport\Tests\Support\Iso20022Schema" not found` w każdym teście. Potem: Tests: 11, Skipped: 9, dwa testy mechanizmu zielone. Po bramce 2: Tests: 13, Skipped: 9; z `BANKIMPORT_ISO20022_XSD_DIR=/nonexistent` każdy z 9 przypadków upada z `schema_missing` (zły katalog nie daje zaliczenia).
- **Nieuruchomione: walidacja fikstur na prawdziwych schematach ISO 20022.** Kryterium 2P-6 jest więc udowodnione tylko w części mechanizmu. Polecenie dla właściciela (albo sesji z dostępem do `www.iso20022.org`): pobrać `camt.053.001.04.xsd`, `camt.053.001.08.xsd`, `camt.054.001.04.xsd`, `camt.054.001.08.xsd` do jednego katalogu i uruchomić `BANKIMPORT_ISO20022_XSD_DIR=<katalog> vendor/bin/phpunit --filter test_2p6`. Ryzyko: `CamtFixtureBuilder` i fikstury statyczne mogą nie być w pełni zgodne ze schematem (kolejność elementów, pola obowiązkowe); wtedy test wskaże wiersz, a poprawka dotyczy fikstur, nie kodu produkcyjnego. Niesprawdzona zostaje też uwaga z §25.8 o typach kwot w XSD (podstawa W-9).
- Decyzja sesji [do potwierdzenia] D2P-g: bez schematów w repozytorium do czasu sprawdzenia warunków ISO 20022; powód: publikacja cudzych plików bez potwierdzonej licencji jest nieodwracalna (repozytorium publiczne). Odrzucona alternatywa: dołączyć schematy od razu. Jeśli właściciel potwierdzi warunki, wystarczy dodać pliki i ustawić katalog domyślny w `Iso20022Schema::directory()`.

Bramka 1 kroku 4: tylko kod testowy; brak sieci i danych spoza repozytorium; dane fikcyjne. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2P-25 | średnia | `LIBXML_NONET` nie działa w `schemaValidate()`: schemat z importem `http://…` próbował sieci, a nieudany import dawał zaliczenie; zdanie „bez sieci” nieprawdziwe | poprawione z Red (`test_2p6_schema_importing_anything_outside_its_directory_fails_without_network`: zaliczenie i ostrzeżenie sieci) — program ładujący encje tylko z katalogu schematów, przywracany do domyślnego; ostrzeżenia PHP i błędy libxml pozostałe po wyniku „poprawny” są błędami. `libxml_get_external_entity_loader()` istnieje dopiero od PHP 8.2, a zestaw biegnie też na 8.1, więc przywracany jest program domyślny (nikt w repozytorium go nie zmienia) |
| G2P-26 | niska | Człon przestrzeni nazw trafiał do ścieżki bez sprawdzenia (`../..`) | poprawione z Red: wzorzec identyfikatora komunikatu |
| G2P-27 | niska | Asercja dokumentu niepoprawnego składniowo przechodziła przy dowolnym błędzie | sprawdzany numer wiersza |
| G2P-28 | niska | Zmiana katalogu fikstur usunęłaby je z walidacji po cichu | dostawca danych rzuca wyjątek, gdy nie znajdzie fikstur albo plików celowo zepsutych |
| G2P-29 | niska | Brak testu przywrócenia stanu libxml | dopisany (zielony od razu) |
| G2P-30 | informacja | Katalog zastępczy mógłby wyciec przy drugim wywołaniu w jednym teście | asercja jednego katalogu na test |
| G2P-31 | informacja | Wzorzec zapisu i przywrócenia stanu libxml podobny do `CamtParser::load()` | zostawione: wyrocznia testu nie może zależeć od kodu badanego, a parser celowo ukrywa komunikaty libxml |

## 27. Przyrost 2A: magazyn trybu rachunku i blokada serwerowa (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; decyzje W-0…W-3 przyjęte przez właściciela 2026-12-19, §25.7). Zakres: kryteria 2A-1…2A-9 z §25.4. Wersja modułu bez zmian (0.0.18). Kroki 1–4 zatwierdzone kolejno na gałęzi `claude/d3cz2-2a`, na `main` dopiero po obu bramkach.

### 27.1 Krok 1: reguły zmiany trybu i schemat (J)

- `AccountModePolicy::changeRefusal($from, $to, $canBeConciliated, $everReconcile)`: tryb docelowy musi być dokładnie jedną ze stałych; `reconcile` tylko dla rachunku z `Account::canBeConciliated() > 0`; `import` nigdy dla rachunku, który jest albo był w trybie `reconcile`. `modes()` zwraca listę stałych dla ekranu.
- `sql/llx_bankimport_account_mode.sql` (PK `fk_account`, publiczne kolumny K1 `fk_account`, `entity`, `mode`, komentarz „K1, nie zmieniać bez nowej wersji K1”), `sql/llx_bankimport_mode_log.sql` i `.key.sql` (indeks `fk_account`).
- Dowód Red (`vendor/bin/phpunit --filter 'AccountModePolicyTest|AccountModeSchemaTest'`, przed kodem): Tests: 10, Errors: 6 — `Class "BankImport\AccountModeStore" not found` (2), `Undefined constant …REFUSE_NOT_CONCILIABLE`, `Call to undefined method …changeRefusal()`, `Undefined constant …REFUSE_UNKNOWN_MODE`, `Call to undefined method …modes()`.

### 27.2 Krok 2: magazyn, blokada w trzech punktach, fikstura (I)

- `core/class/AccountModeStore.php` (klej z bazą, poza `Reconcile/`, które pozostaje czyste): `read()` zwraca stałą `MODE_*` albo stan problemu `unreadable` / `account_unavailable` (żaden nie jest trybem, więc polityka traktuje go jak `unset`: zamknięcie domyślne z konstrukcji); rachunek widoczny tylko w `getEntity('bank_account')`; `change()` w jednej transakcji blokuje wiersz rachunku (`FOR UPDATE`), czyta tryb, stosuje politykę, zapisuje tryb i wiersz historii; ten sam tryb = brak zapisu; `accounts()` podaje ekranowi dozwolone zmiany.
- `BankImport::importRefusal()`: jedna implementacja blokady, tryb czytany raz na obiekt (żądanie) i rachunek; pierwsza instrukcja `writePlan()` (przed deduplikacją i transakcją), `processFile()` przed parsowaniem, `import.php` w `upload` (bez podglądu i bez parkowania pliku) i w `commit` (tryb z bazy, nie z ukrytego pola; zaparkowany plik usuwany).
- `AccountModeFixture::set()` zapisuje przez `AccountModeStore::change()` (ta sama droga co ekran ustawień).
- Dowód Red: na początku sesji na świeżym harnessie `--group pending-d3-part2`: Tests: 10, Failures: 10 (jak §23.4). Nowe testy (`AccountModeStoreTest`, `ImportBlockTest`) przed blokadą: `Error: Undefined constant BankImport::IMPORT_REFUSED_KEY`, a testy magazynu na instancji bez nowych tabel: `unreadable` zamiast trybu. Uczciwie: ciało `AccountModeStore` powstało przed jego testami integracyjnymi; reguły, które decydują, mają Red w kroku 1 (J).
- Znalezisko: `activateModule()` dla modułu już aktywnego nic nie robi (wraca przed `init()`, gdy stała `MAIN_MODULE_BANKIMPORT` jest ustawiona), więc „ponowna aktywacja” to wyłączenie i włączenie modułu. Tak mówi komunikat odmowy i pomocnik testów `HarnessFixtures::reactivateModule()`.
- Wynik: przebieg domyślny `tests/harness/run-integration.sh` 33 testy zielone (w tym 10 z dawnej grupy `pending-d3-part2`, bez zmian poza ciałem fikstury i asercją komunikatu odmowy G2-6); `vendor/bin/phpunit` 541 zielonych (9 pomijanych).

### 27.3 Krok 3: wybór trybu na stronie ustawień (I, E)

- `admin/setup.php`: sekcja „tryb każdego rachunku” (rachunki podmiotu, tryb bieżący, formularz tylko z dozwolonymi zmianami z `AccountModeStore::accounts()`), ostrzeżenie o rachunkach bez trybu, komunikat odmowy z pliku językowego. Strona wymaga administratora (jak dotąd) i definiuje `CSRFCHECK_WITH_TOKEN`, więc każde żądanie z akcją wymaga ważnego tokenu niezależnie od poziomu `MAIN_SECURITY_CSRF_WITH_TOKEN` instancji.
- Testy HTTP `SetupPageModeTest` (5): administrator z tokenem zmienia tryb i zostawia wiersz historii; bez tokenu i ze złym tokenem nic; użytkownik bez administratora nic (z kontrolą, że strona działa dla administratora); `reconcile → import` odmówione z komunikatem; rachunek innego podmiotu niewidoczny i niezmienialny identyfikatorem.
- Dowód Red (przed sekcją w `setup.php`): Tests: 5, Failures: 3 — rachunek nie na liście, kontrola administratora, brak komunikatu odmowy; dwa testy (bez tokenu, inny podmiot) zielone od początku jako straże.

### 27.4 Krok 4: aktualizacja z wcześniejszego drzewa na harnessie (2A-7)

- `tests/harness/upgrade.sh [ref]` (domyślnie `v0.0.18`, `BI_HARNESS_UPGRADE_FROM`): Dolibarr bez modułu (`BI_HARNESS_MOUNT_MODULE=0 up.sh`), starsze drzewo z `git archive` jako moduł w `htdocs/custom/bankimport`, bieżące drzewo w `/opt/bankimport-next`; `upgrade-seed.php` aktywuje starszy moduł i importuje fikstury D4 jego własnym kodem (rachunek camt.053 i rachunek CSV), zapisuje migawkę finansową, sumy kontrolne istniejących tabel modułu i liczby zaimportowanych wpisów; potem nowe pliki zastępują stare **bez ponownej aktywacji** i biegnie `run-integration.sh --group upgrade` (grupa wyłączona z przebiegu domyślnego).
- `UpgradeTest` (jeden test, kroki w kolejności na jednej instancji): przed ponowną aktywacją import odmawia komunikatem `unreadable` (2A-4 w prawdziwym scenariuszu) i nic się nie zmienia; wyłączenie i włączenie modułu bez błędów; `FinancialSnapshot` i tabele modułu istniejące przed aktualizacją bez zmian (liczba wierszy i `CHECKSUM TABLE`), nowe tabele są, puste; każdy rachunek `unset` w `accounts()` i w `read()`, import odmawia do wyboru trybu (W-3); po wyborze `import` ponowny import tych samych plików daje same pominięcia (klucze importu bez zmian), migawka bez zmian.
- Wynik: z `v0.0.18` (wydanie; bez `llx_bankimport_line_ref`, które powstaje przy aktywacji) zielony, 24 asercje; z `283c138` (`main` przed 2A, z `line_ref`) zielony, 25 asercji.
- Red: test powstał po kodzie, więc sprawdzony mutacją: „brak wiersza = `import`” (odrzucona alternatywa W-3) w `AccountModeStore::read()` — pierwsza wersja testu ją przepuściła (sprawdzała tylko `accounts()`), po dopisaniu asercji `read()` i odmowy importu mutacja upada (`read account 1`); mutacja cofnięta.

### 27.5 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2A-1 | `AccountModeSchemaTest` (J: kolumny publiczne, komentarz K1, `mode` mieści każdą stałą, indeks historii); `AccountModeStoreTest::test_2a1_*` (I: kolumny w bazie, zapisane wartości równe stałym `AccountModePolicy`, `entity` rachunku, wyłączenie i włączenie modułu bez błędów z zachowaniem trybu i historii); `install-module.php` sprawdza obie tabele przy każdym `up.sh` | zielone |
| 2A-2 | dawna grupa `pending-d3-part2` (10 testów `ReconcileModeNoFinancialWritesTest`, `ImportPageRefusesNonImportAccountTest`): Red 10/10 na początku sesji, zielone po kroku 2; zmienione wyłącznie ciało `AccountModeFixture::set()`, asercja komunikatu odmowy (G2-6) i opisy klas; atrybut grupy usunięty, testy w przebiegu domyślnym; `run-integration.sh` wyłącza teraz domyślnie tylko grupę `upgrade` | zielone |
| 2A-3 | `ImportModeWritesTest` (3) w trybie `import`: każdy wpis raz, ponowienie same pominięcia, podgląd i `commit` przez HTTP zapisują; UZG-02 przez `test_write_plan_itself_refuses_and_writes_nothing` (bez transakcji) i sfałszowany `commit` | zielone |
| 2A-4 | `ImportBlockTest::test_2a4_*` (tabela trybu ukryta: `processFile()` i podgląd HTTP odmawiają komunikatem `unreadable`, który każe wyłączyć i włączyć moduł; zero zapisów); `UpgradeTest` w prawdziwym scenariuszu aktualizacji | zielone |
| 2A-5 | `AccountModeStoreTest::test_uzg04_*` (reguły, historia, `reconcile → import` także przez `unset` i przy trybie wpisanym z pominięciem magazynu, `reconcile` tylko dla `canBeConciliated()`); `SetupPageModeTest` (administrator i token, brak i zły token, użytkownik bez administratora odrzucony przez `accessforbidden()`, nie przez token; odmowa z komunikatem) | zielone |
| 2A-6 | `AccountModeStoreTest::test_uzg05_*`, `ImportBlockTest::test_2a6_*`, `SetupPageModeTest::test_2a6_*`: rachunek innego podmiotu nie jest na liście, `read()` = `account_unavailable`, zmiana identyfikatorem odmówiona z komunikatem, import odmówiony, zero zapisów | zielone |
| 2A-7 | `tests/harness/upgrade.sh` z `v0.0.18` i z `283c138`, `UpgradeTest` (§27.4) | zielone |
| 2A-8 | `WritePathChokePointTest`: inwentarz zapytań rośnie wyłącznie o `AccountModeStore::change` (INSERT ×2, UPDATE — tabele trybu) i `new Account` tylko do odczytu w `AccountModeStore::changeRefusal`; `writePlan()` nadal jedynym miejscem `addline`/`updateImportKey`, wołanym tylko z dwóch gałęzi `processFile()`. `ImportBlockTest::test_2a8_*`: po pierwszym odczycie tabela znika, a ten sam obiekt dalej importuje do tego rachunku (brak odczytu na wpis), inny rachunek jest czytany od nowa | zielone |
| 2A-9 | teksty w `langs/en_US` i `langs/de_DE`; `ChangeLog.md` „Niewydane” (dwa punkty: tryby; po aktualizacji wyłączyć i włączyć moduł i wybrać tryb); `INSTALL.md` krok „Modus je Bankkonto wählen” z akapitem o aktualizacji; wersja 0.0.18 bez zmian | przegląd |

Kontrole końcowe: `vendor/bin/phpunit` (PHP 8.3) 541 zielonych, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 39 zielonych; `tests/harness/upgrade.sh v0.0.18` i `283c138` zielone; `php -l` całego repozytorium na `php:8.0-cli` czysto; `bash -n` skryptów harnessu czysto (shellcheck niedostępny). Deprecacje w przebiegu integracyjnym: `fgetcsv()` (§23.5) i dwie z deskryptora (niżej); wszystkie usunięte w §34.

### 27.6 Decyzje sesji [do potwierdzenia]

- **D2A-a** `reconcile → unset` dozwolone (K1 §2.2 każe nim oddać rachunek drugiemu modułowi), a `import` zablokowany na zawsze dla rachunku, który był w trybie `reconcile` (historia: `mode_to` albo `mode_from`). Powód: bez tego droga `reconcile → unset → import` obchodzi P2. Odrzucona alternatywa: zakaz wyjścia z `reconcile` (łamie K1).
- **D2A-b** Wybór `unset` zapisuje jawny wiersz `unset` (nie usuwa wiersza). Powód: jedna postać dla czytelnika K1 i ślad w historii. Odrzucona alternatywa: usunięcie wiersza.
- **D2A-c** Kolumna `entity` = podmiot rachunku w chwili zmiany. Odrzucona alternatywa: podmiot zalogowanego administratora (przy rachunku współdzielonym różniłby się od rachunku).
- **D2A-d** Reguły zmiany w magazynie, uprawnienie administratora na stronie; `AccountModeStore::change()` nie sprawdza uprawnień sam. Powód: jedno miejsce wywołania; przyszły punkt wejścia (2E) musi sprawdzić uprawnienie. Odrzucona alternatywa: przekazywanie `User` z wymogiem `admin` do magazynu (fikstury testów musiałyby to obchodzić).
- **D2A-e** `CSRFCHECK_WITH_TOKEN` na stronie ustawień (token wymagany niezależnie od konfiguracji instancji). Odrzucona alternatywa: poleganie na `MAIN_SECURITY_CSRF_WITH_TOKEN`.
- **D2A-f** Formularz importu nadal pokazuje wszystkie rachunki; rachunek nie w trybie `import` dostaje odmowę z komunikatem po wysłaniu. Odrzucona alternatywa: filtrowanie listy (cicha znikająca pozycja bez wyjaśnienia).
- **D2A-g** Wiersze trybu i historii zostają po usunięciu rachunku w Dolibarrze (retencja poza v1, §11). Ryzyko pomijalne: identyfikatory rachunków nie są używane ponownie.
- **D2A-h** Scenariusz aktualizacji domyślnie z wydania `v0.0.18` (stan użytkowników), dodatkowo uruchomiony z `283c138`.

### 27.7 Bramki

Bramka 1 (sesja; od repozytorium na zewnątrz): blokada zamknięta domyślnie w trzech punktach (każdy stan poza `import`, także błąd odczytu i rachunek poza podmiotem, odmawia), `writePlan()` odmawia przed deduplikacją i transakcją, brak podwójnych linii przy ponownym imporcie i nakładających się wyciągach bez zmian (klucze importu nietknięte, `UpgradeTest`), zgodność rachunku i podmiotu (filtr `getEntity('bank_account')` w jednym pomocniku), uprawnienia i CSRF na stronie ustawień, SQL tylko z rzutowanymi liczbami i `escape()`, brak IBAN w nowych tabelach i logach (logowany jest tylko `lasterror()`), parser bez zmian. Poprawione w bramce 1: filtr podmiotu budowany w dwóch metodach → `inCurrentEntity()`. Bez wysokich i średnich.

Bramka 2 (jeden recenzent Opus, tylko odczyt, diff `283c138`..drzewo robocze): 0 wysokich.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2A-1 | średnia | test użytkownika bez administratora mógł przejść, bo token został odrzucony, a nie uprawnienie | poprawione: asercja strony `accessforbidden()` i braku odmowy CSRF |
| G2A-2 | niska | P2 opierało się tylko na `mode_to = 'reconcile'`; tryb wpisany z pominięciem magazynu dało się „wyprać” przez `unset` | poprawione z Red (`test_uzg04_reconcile_written_outside_the_store_still_blocks_import`: `null` zamiast `reconcile_to_import`): liczy się też `mode_from` |
| G2A-3 | niska | test 2A-6 przez HTTP i test tokenu sprawdzały tylko „nic się nie zmieniło” | 2A-6: asercja komunikatu odmowy; test tokenu zostaje strażą (opisane w §27.3) |
| G2A-4 | niska | przedrostki kluczy językowych trybu wpisane kilka razy | poprawione: `AccountModeStore::MODE_REFUSED_KEY`, `MODE_LABEL_KEY` |
| G2A-5 | niska | dwa klucze z tym samym tekstem dla rachunku poza podmiotem | poprawione: jeden klucz (`BANKIMPORT_ImportRefused_account_unavailable`) na obu stronach |
| G2A-6 | niska | `accountExists()` bez filtra podmiotu obok nowej kontroli | odłożone: zachowanie sprzed przyrostu, rachunek obcego podmiotu i tak dostaje odmowę z `importRefusal()`; ujednolicenie przy 2B (czytnik rachunku z podmiotem, E12) |
| G2A-7 | niska | komunikat „zmieniono” także przy zmianie na ten sam tryb | poprawione: tylko gdy tryb przed zmianą był inny |
| G2A-8 | niska | niesprawdzone przywrócenie tabeli w `finally` | poprawione: wyjątek |
| G2A-9 | niska | pomocnicze zapytania testów powielone w dwóch testach | poprawione: `AccountModeFixture::storedMode()`, `history()`, `HarnessFixtures::accountRef()` |
| G2A-10 | niska | `accounts()` robi N+1 zapytań | zostawione: strona ustawień, kilka rachunków; `canBeConciliated()` z rdzenia zamiast powielania reguły |
| G2A-11 | niska | okrężna asercja w `UpgradeTest` | poprawione |
| G2A-12 | info | zbędne drugie `setAccountId()` w `upload` | poprawione |
| G2A-13 | info | komentarz CSRF nieprecyzyjny; pełna nazwa klasy zamiast `use` | poprawione |
| G2A-14 | info | opis `UNREADABLE` tylko dla `read()` | poprawione |
| G2A-15 | info | wynik `commit()` niesprawdzany; zagnieżdżona transakcja | poprawione: błąd `commit()` = `unreadable`; w opisie: wywoływać poza otwartą transakcją |
| G2A-16 | info | `upgrade-seed.php` działa dzięki kolejności ładowania | dopisany komentarz |

### 27.8 Znaleziska poboczne

- `activateModule()` dla modułu już aktywnego nic nie robi; ponowna aktywacja po aktualizacji plików to wyłączenie i włączenie (komunikaty, `INSTALL.md`, `ChangeLog.md`).
- **Zamknięte w §34.** Deskryptor tworzył dynamiczne właściwości `$license` i `$special` (`modBankImport.class.php`), deprecacja na PHP 8.2+ widoczna, gdy test tworzy deskryptor; zmiana deskryptora poza zakresem, do osobnego drobnego przyrostu.
- Harness: Docker Hub zwracał 429; obrazy pobrane z `mirror.gcr.io` i oznaczone nazwami z `harness.env`. Composer w tym środowisku instaluje pakiety ze źródeł (`vendor/*/.git`), a obraz Dolibarra blokuje `proc_open`, więc PHPUnit w kontenerze upada; obejście: usunąć katalogi `.git` z `vendor/`.

### 27.9 Następny krok

2B (klej tylko do odczytu, §25.4) w nowej sesji. Kontrakt K1: tabela trybu istnieje (publiczne kolumny bez zmian względem K1 §1.5), karta K1 w `melody-meads-ops` mówi jeszcze „tabela jeszcze nie istnieje” — do aktualizacji przez sesję główną.

## 28. Przyrost 2B: klej tylko do odczytu (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-0 przyjęte 2026-12-19). Zakres: kryteria 2B-1…2B-7 z §25.4 oraz odłożone G2A-6 (`accountExists()` bez filtra podmiotu, §27.7). Bez zapisu, bez punktu wejścia HTTP, bez schematu; wersja modułu bez zmian (0.0.18).

### 28.1 Krok 1: czysta orkiestracja (J)

- `Money::toMinorSigned()`: zapis dziesiętny z jednym opcjonalnym minusem → jednostki minimalne (dla kwot Dolibarra po zaokrągleniu, 2B-2); reszta reguł jak `toMinor()`.
- `CalendarDate::shift()`: przesunięcie daty o dni kalendarzowe samą arytmetyką kalendarza (bez zegara i strefy; `gmdate` jest w `Reconcile/` zakazane).
- `MatchRules::fromSettings()`: reguły z surowych tekstów stałych modułu `BANKIMPORT_RECONCILE_DAYS_BEFORE`, `…_DAYS_AFTER`, `…_TRANSIT_DAYS` (`MatchRules::SETTINGS`); brak albo pusty tekst = wartość domyślna z `MatchRules`, `transitDays` bez własnej wartości = `daysAfter` (§8); wartość spoza 0…`MAX_SETTING_DAYS` (366) = odmowa `invalid_settings`, nie cicha wartość domyślna. `ledgerFrom()`/`ledgerTo()`: okno linii [początek − `daysBefore`, koniec + `daysAfter` + `transitDays`].
- `LedgerSource` (interfejs strony Dolibarra: `lines(od, do)`, `balanceAt(dzień)`), `LedgerAccount` (podmiot, rachunek, waluta, IBAN i numer tylko w pamięci, zrzut bez numerów), `ReconcileOutcome` (wynik z `toArray()`).
- `ReconcileService::run(LedgerAccount, LedgerSource, treści plików, ustawienia)`: parser każdego pliku; dla każdego wyciągu i awiza `StatementChecks::run()` plus `AccountMatch::check()` (`account_match` jest kontrolą blokującą §6, więc wyciąg obcego rachunku albo waluty nie bierze udziału w parowaniu, UZG-27); ciągłość z wyciągów tego rachunku; `CamtDetailLinker` na wyciągach i awizach bez blokady; okres z `FrToDt` (bez `FrToDt`: daty księgowania); reguły; linie i saldo raz, w oknie reguł; `MatchInput` i silnik. Odmowy: `no_usable_statement`, `invalid_settings`, `ledger_unreadable`, `mixed_accounts`; odmowa zachowuje kontrole policzone przed nią. Wynik nie zawiera numeru rachunku (UZG-63).
- `ReconcilePurityContractTest` rozpoznaje teraz także interfejsy (pierwszy interfejs w `Reconcile/`); nowe klasy podlegają kontraktowi czystości bez wyjątków.
- Dowód Red (`vendor/bin/phpunit --filter 'MoneyTest|CalendarDateTest|MatchRulesSettingsTest|ReconcileServiceTest'`, przed kodem): Tests: 91, Errors: 42, Failures: 9 — `Interface "BankImport\Reconcile\LedgerSource" not found` (17), `Call to undefined method …Money::toMinorSigned()` (8), `…CalendarDate::shift()` (8), `…MatchRules::fromSettings()` (5), `…ledgerFrom()`, `Undefined constant …MatchRules::SETTINGS` (2); porażki: odrzucenia `toMinorSigned` i przypadki `shift` z dostawców danych. Po kodzie: `vendor/bin/phpunit` 596 zielonych, 9 pomijanych.
- Poprawka tekstu §8: okno wczytywanych linii to [początek − `daysBefore`, koniec + `daysAfter` + `transitDays`] (linia może poprzedzać księgowanie o `daysBefore`, R6); §8 miał zamienione `daysBefore` i `daysAfter`. Przy wartościach domyślnych 5/5 bez różnicy.

### 28.2 Krok 2: klej Dolibarra (I, K)

- `core/class/DolibarrLedger.php` (klej z bazą, poza czystym `Reconcile/`), implementuje `LedgerSource`:
  - `open($db, $accountId)`: tryb z `AccountModeStore::read()` (rachunek bieżącego podmiotu; `account_unavailable`, `unreadable`), tylko tryb `reconcile` (§4.1: `unset` i `import` → `not_reconcile_mode`), potem `Account::fetch()` (rdzeń także filtruje `getEntity('bank_account')`) → `LedgerAccount` z walutą, IBAN (`iban_prefix`) i numerem rachunku;
  - `lines(od, do)`: `SELECT` z `llx_bank` wyłącznie `fk_account` tego rachunku, `dateo` w oknie, przy każdym wywołaniu (bez bufora); podmiot i waluta linii z rachunku; kwota `price2num(kwota, Money::exponent(waluta))` (zaokrąglenie Dolibarra do wykładnika waluty) i `Money::toMinorSigned()`; kwota poza `Money::MAX_MINOR` albo linia bez daty = `ledger_unreadable` (nic nie jest obcinane);
  - `balanceAt(dzień)`: `Account::solde(1, dol_mktime(DolibarrLedger::DAY_ANCHOR_HOUR, 0, 0, …, 'tzserver'))` (rdzeń porównuje `dateo <= idate(chwila)`; południe w strefie serwera zapisuje ten sam dzień; założenie sprawdzone na Dolibarrze 24.0.4, minimum Dolibarra modułu nadal otwarte, §24.2 pkt 3), błąd rozpoznawany po `errors`, bo `solde()` zwraca −1 także jako saldo;
  - `reconcile($db, $accountId, $treści)`: `open()`, stałe `MatchRules::SETTINGS` przez `getDolGlobalString()`, `ReconcileService::run()`.
- G2A-6: `AccountModeStore::visibleEntity()` jest jedyną definicją „rachunek istnieje dla tego żądania”; `BankImport::accountExists()` używa jej zamiast zapytania bez podmiotu. Skutek: rachunek innego podmiotu w `import.php` dostaje „nieprawidłowy rachunek” już przy wyborze (wcześniej odmowę `account_unavailable` z blokady); blokada w `writePlan()` bez zmian.
- `WritePathChokePointTest`: inwentarz rośnie wyłącznie o `DolibarrLedger::open::new Account` (rachunek do `fetch()` i `solde()`); nowy test `test_2b5_reconcile_glue_reads_only`: w `DolibarrLedger.php` i `Reconcile/` zero zapytań modyfikujących i zero wywołań `addline`, `add_url_line`, `update_conciliation`, `updateImportKey`, `addPaymentToBank`, `writePlan`, `create`, `update`, `delete` (sprawdzony mutacją: dopisane `UPDATE … bank` i `update_conciliation()` w `lines()` wywracają oba testy inwentarza).
- Harness: `tests/Support/Integration/LedgerFixture.php` (rachunek w trybie `reconcile` z fikcyjnym IBAN, linie przez `Account::addline()`, kwota wpisana wprost jak na ekranie linii rdzenia, sumy kontrolne tabel modułu, przechwycenie logu Dolibarra na poziomie debug do osobnego pliku z modułem syslog włączonym tylko w pamięci).
- Dowód Red (`tests/harness/run-integration.sh --filter ReconcileLedgerTest`, przed klejem): Tests: 11, Errors: 10, Failures: 1 — `Class "BankImport\DolibarrLedger" not found` (10) i G2A-6 `accountExists()` dla rachunku innego podmiotu: `Failed asserting that true is false`. Mutacje po zazielenieniu: usunięty filtr `fk_account` w `lines()` — upadają 2B-1, 2B-4, 2B-5 (i 3 inne); pominięta kontrola trybu — upada test trybu.
- Wynik: `tests/harness/run-integration.sh` 50 zielonych (39 + 11), deprecacje tylko znane (§23.5, §27.8); `vendor/bin/phpunit` 597 zielonych, 9 pomijanych; `php -l` całego repozytorium na `php:8.0-cli` czysto.

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2B-1 | `ReconcileLedgerTest::test_2b1_*`: dziewięć linii przez API i wyciąg z siedmioma wpisami; pary L1–L5 (dwie po atrybutach, trzy w paczkach), grupa niejednoznaczna L6+L7, braki w Dolibarrze 30.00 (szczegół paczki częściowej) i −5.00 (opłata), brak w wyciągu L8, w drodze L9, paczki `batch_complete` i `batch_partial`, saldo Dolibarra 304.50 i różnica mostka 0; migawka finansowa bez zmian | zielone |
| 2B-2 | `test_2b2_ledger_amounts_*` (0.01, −0.01, 1234.56, 0.125 → 13, −0.125 → −13, 1.005 → 101, ±9 999 999 999.99; tekst `price2num(…, 'MT')` sprawdzony obok), `test_2b2_amount_beyond_the_limit_*` (odmowa `ledger_unreadable`), `test_2b2_balance_*` (linia z dnia końca wchodzi, z następnego nie); `MoneyTest::test_2b2_*` (J) | zielone |
| 2B-3 | `test_2b3_*`: plik innego IBAN i plik innej waluty → `no_usable_statement`, `account_match` z powodem, brak wyniku silnika; log debug (działa: zawiera `Account::fetch`) bez IBAN pliku i rachunku; migawka finansowa i sumy kontrolne tabel modułu bez zmian; `ReconcileServiceTest::test_2b3_*` (J) | zielone |
| 2B-4 | `test_2b4_*`: rachunek innego podmiotu → `account_unavailable` z `reconcile()` i `open()`; linie sąsiedniego rachunku tego samego podmiotu nie występują w wyniku | zielone |
| 2B-5 | `WritePathChokePointTest` (K), `test_2b5_a_run_writes_nothing` (I: migawka finansowa i sumy kontrolne tabel modułu bez zmian) | zielone |
| 2B-6 | `test_2b6_*`: zmiana kwoty linii między przeliczeniami → para znika, linia z nową kwotą w brakach | zielone |
| 2B-7 | `MatchRulesSettingsTest` (J), `ReconcileServiceTest::test_2b7_*` (J), `test_2b7_rules_come_from_module_constants` (I: domyślne 5, stała `0` zawęża okno, `-1` → `invalid_settings`); w kleju brak liczby reguł | zielone |
| G2A-6 | `test_g2a6_account_exists_only_in_the_current_entity` | zielone |
| tryb | `test_only_an_account_in_reconcile_mode_is_reconciled` (`unset`, `import` → `not_reconcile_mode`) | zielone |

### 28.3 Decyzje sesji [do potwierdzenia]

- **D2B-a** Wartość stałej reguł spoza 0…366 (`MatchRules::MAX_SETTING_DAYS`) albo nie-liczba odmawia przeliczenia (`invalid_settings`), zamiast po cichu wrócić do wartości domyślnej. Powód: wynik liczony na innych regułach, niż ustawił administrator, wyglądałby wiarygodnie. Odrzucona alternatywa: wartość domyślna z ostrzeżeniem w logu.
- **D2B-b** `transitDays` bez własnej stałej równa się `daysAfter`, także skonfigurowanemu (§8: „domyślnie równa `daysAfter`”). Odrzucona alternatywa: stała `DEFAULT_TRANSIT_DAYS` niezależnie od `daysAfter`.
- **D2B-c** Kontrole blokujące (w tym `account_match`) działają na wyciąg i na awizo osobno: obcy albo niezgodny wyciąg jest w wyniku z kontrolami i bez udziału w parowaniu, reszta jest liczona; plik nieczytelny jest w wyniku z kodami błędów. Odmowa całości tylko, gdy nie zostaje żaden wyciąg camt.053. Powód: ISO 20022 dopuszcza w jednym pliku wyciągi kilku rachunków i walut (rachunek wielowalutowy), więc odrzucenie całego pliku uniemożliwiłoby uzgodnienie takiego eksportu. Odrzucona alternatywa: odmowa całości przy pierwszym niezgodnym wyciągu.
- **D2B-d** Okres uzgodnienia to suma `FrToDt` wyciągów biorących udział w parowaniu; wyciąg bez `FrToDt` (pole opcjonalne) wnosi najwcześniejszą i najpóźniejszą datę księgowania swoich wpisów. Odrzucona alternatywa: odmowa dla wyciągu bez `FrToDt`.
- **D2B-e** Okno linii [początek − `daysBefore`, koniec + `daysAfter` + `transitDays`] (poprawka tekstu §8, który miał zamienione `daysBefore` i `daysAfter` względem R6 i silnika).
- **D2B-f** Reguły w 2B tylko jako stałe Dolibarra (ustawiane np. na stronie „Inne ustawienia” rdzenia), bez pól na stronie ustawień modułu; pola dochodzą z ekranem wyniku (2E). Powód: 2B nie ma punktu wejścia HTTP ani widocznego zachowania. Odrzucona alternatywa: pola na `admin/setup.php` już teraz.
- **D2B-g** Linie w 2B nie niosą silnych identyfikatorów (pusta `StrongIds`): czytnik RF według K1 i `llx_bankimport_line_ref` to osobny przyrost E13 (§25.3). Skutek: parowanie linii wyłącznie po atrybutach; nigdy błędna para.
- **D2B-h** Kwota linii albo salda poza `Money::MAX_MINOR` (albo linia bez daty operacji) odmawia przeliczenia (`ledger_unreadable`, szczegół w logu błędów bez numeru rachunku), nic nie jest obcinane. Odrzucona alternatywa: pominięcie linii (mostek i braki byłyby fałszywe).
- **D2B-i** Nazwy: czysta orkiestracja to `Reconcile\ReconcileService` (testowalna bez bazy), klej z bazą to `DolibarrLedger` (§4.2 nazywał klasę klejącą `ReconcileService`; podział na dwie klasy zachowuje czystość `Reconcile/` z kontraktem `ReconcilePurityContractTest`). Odrzucona alternatywa: jedna klasa z bazą i logiką.
- **D2B-j** G2A-6: `accountExists()` z filtrem podmiotu; dla rachunku innego podmiotu `import.php` mówi „nieprawidłowy rachunek” zamiast odmowy trybu. Bez punktu w `ChangeLog.md`: przy jednym podmiocie zachowanie się nie zmienia, a przy wielu taki rachunek i tak nie był na liście wyboru.
- **D2B-k** Saldo przez `Account::solde(1, …)` z chwilą w południe dnia w strefie serwera (`DolibarrLedger::DAY_ANCHOR_HOUR`), błąd rozpoznawany po `errors`. Odrzucona alternatywa: własne `SUM(amount)` z porównaniem dat tekstowo (bez stref, ale duplikat funkcji rdzenia).
- **D2B-l** Linie zaokrąglane każda osobno (`price2num` do wykładnika waluty), saldo jako zaokrąglona suma z `Account::solde()`. Ułamki poniżej jednostki minimalnej zapisane w bazie (np. dwie linie po 0.125) dają różnicę mostka ±1 (`test_2b2_sub_minor_fractions_*`) zamiast ukrytego wyrównania. Powód: różnica jest prawdziwa po stronie Dolibarra, a saldo ma pochodzić z rdzenia (§8). Odrzucona alternatywa: saldo jako suma zaokrąglonych linii (wynik zgodny z listami, niezgodny z saldem widocznym w Dolibarrze).
- **D2B-m** `CalendarDate::shift()` własną arytmetyką kalendarza, bo kontrakt czystości zakazuje w `Reconcile/` `gmdate()`. Do decyzji właściciela (G2B-6): dopuścić w kontrakcie `gmdate()` z jawnym znacznikiem czasu (deterministyczne) i zastąpić algorytm jednym wywołaniem.

### 28.4 Bramki

Bramka 1 (sesja; od repozytorium na zewnątrz): brak zapisu (inwentarz i migawki), filtr podmiotu przez `AccountModeStore` i `Account::fetch()`, linie tylko `fk_account` rachunku, waluta i podmiot linii z rachunku, `account_match` przed parowaniem, brak IBAN w wyniku, zrzucie obiektu, wyjątkach i logu (log debug sprawdzony testem), parser i ścieżka importu bez zmian (poza `accountExists()` z podmiotem, który dodaje tylko odmowy), brak podwójnych linii nie dotyczy (nic nie jest zapisywane), bez HTTP i CSRF. Poprawione w bramce 1: godzina dnia salda jako nazwana stała `DAY_ANCHOR_HOUR` (także w fiksturze), rozkład daty w jednym miejscu (`CalendarDate::parts()`), błąd `Account::fetch()` = `unreadable` zamiast `account_unavailable`. Bez wysokich i średnich.

Bramka 2 (jeden recenzent Opus, tylko odczyt, `git diff origin/main` z drzewem roboczym): 0 wysokich.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2B-1 | średnia | `LedgerFixture::moduleTableChecksums()` powielał `FinancialSnapshot::tableChecksums()` | poprawione: usunięte, testy wołają istniejącą metodę |
| G2B-2 | średnia | każdy wyjątek `MatchInput` zamieniany na `mixed_accounts`, literał powielony | poprawione: stałe `MatchInput::MIXED_ACCOUNTS`, `DUPLICATE_LEDGER_LINE_ID`; odmowa niesie kod wyjątku |
| G2B-3 | średnia | linie zaokrąglane osobno, saldo jako suma: ułamki poniżej jednostki dają różnicę mostka | zapisane jako D2B-l z testem integracyjnym pokazującym zachowanie |
| G2B-4 | średnia | test 2B-5 powielał listę metod zapisu i mógł przejść pusto | poprawione: `CORE_WRITE_METHODS` wspólne dla obu wzorców, asercja odwiedzenia kleju i `ReconcileService.php` |
| G2B-5 | niska | wzorzec stałej `\d{1,3}` zależał po cichu od granicy | poprawione: dowolna liczba cyfr, długość cyfr znaczących i wartość względem `MAX_SETTING_DAYS`; testy zer wiodących i bardzo długiej liczby |
| G2B-6 | niska | liczby algorytmu kalendarza bez nazw | poprawione komentarzem stałych algorytmu; propozycja `gmdate()` do właściciela (D2B-m) |
| G2B-7 | niska | `DolibarrLedger` bez `__debugInfo()`, a trzyma rachunek z IBAN | poprawione |
| G2B-8 | niska | `(string)` przed `price2num()` mogło zgubić cyfry liczby float | poprawione: kwota przekazywana bez rzutowania |
| G2B-9 | niska | test 2B-2 porównywał z `'MT'`, kod zaokrągla do wykładnika waluty | poprawione: porównanie z `price2num(…, Money::exponent())` i asercja wykładnika 2 rachunku harnessu; wykładniki 0 i 3 w `MoneyTest` |
| G2B-10 | niska | `lineIdsIn()` pomijał linie w konfliktach | poprawione; dodatkowo asercja wprost na `lines()` |
| G2B-11 | niska | raport dopięcia składany ręcznie z `DetailLinkResult` | poprawione: `toArray()` bez `statements` |
| G2B-12 | niska | zbyt szeroki `catch` przy regułach | poprawione: tylko `invalid_settings`, reszta przechodzi |
| G2B-13 | niska | powielony odczyt rachunku w fiksturze | poprawione: `fetchAccount()` |
| G2B-14 | niska | urwany komentarz przy `solde()` | poprawione |
| G2B-15 | niska | §28.2 opisywał `dol_mktime(12, …)` | poprawione |
| G2B-16 | info | podwójne przypisanie `$match` | poprawione: `$accountMatch` |
| G2B-17 | info | minimalna wersja Dolibarra dla `solde()` z datą i `price2num()` z liczbą miejsc | zapisane w §28.2 (sprawdzone na 24.0.4; minimum otwarte, §24.2) |
| G2B-18 | info | linie i saldo bez wspólnej migawki | zapisane w opisie `ReconcileService` |
| G2B-19 | info | stałe reguł bez pól na stronie ustawień | D2B-f (pola w 2E) |
| G2B-20 | info | `read()` nie używał `visibleEntity()`; dwa odczyty podmiotu w `import.php` | pierwsze poprawione; drugie zostawione (jedno zapytanie po kluczu) |
| G2B-21 | info | `fail(): void` z `@return never` | zostawione: `never` wymaga PHP 8.1, minimum modułu 8.0 |

### 28.5 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 599 zielonych, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 51 zielonych, deprecacje tylko znane (§23.5, §27.8); `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto. Nieuruchomione: `upgrade.sh` (przyrost nie zmienia schematu ani deskryptora), zestaw `ebics/` (bez zmian w `ebics/`; biegnie w CI), formater i analiza statyczna (brak w `composer.json`). Bez punktu w `ChangeLog.md` (D2B-j: nic nie jest widoczne dla użytkownika). Wersja 0.0.18 bez zmian.

### 28.6 Następny krok

2C (archiwum dowodu i rejestr wyciągów, §25.4) w nowej sesji; E13 (silne identyfikatory linii według K1) jako osobny mały przyrost po potwierdzeniu K1. Do decyzji właściciela: D2B-a…m.

## 29. Przyrost 2C: archiwum dowodu i rejestr wyciągów (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-1, W-4, W-5 przyjęte przez właściciela 2026-12-19, §25.7). Zakres: kryteria 2C-1…2C-6 z §25.4, UZG-60 i UZG-63 dla tego przyrostu, aktualizacja z `v0.0.18` i `7b43f98`. Bez punktu wejścia HTTP (ekran to 2E, rejestracja paczek EBICS to D6-3), bez rejestru decyzji (2D), bez podbicia wersji, bez nowych zależności. Gałąź `claude/d3cz2-2c`.

### 29.1 Model

- **Dowód** (`llx_bankimport_evidence`): jeden wiersz na treść pliku i podmiot (UK `entity`, `sha256`): skrót, rozmiar, typ i wersja komunikatu, kanał (`upload`, `ebics`), kto i kiedy wczytał pierwszy. Plik bajt w bajt w katalogu dokumentów modułu `…/bankimport/evidence/<sha256>`; ścieżka wynika ze skrótu, więc nie jest zapisywana (odrzucona alternatywa z §11: kolumna `storage_path`). Bez `msg_id` i bez czegokolwiek z wnętrza pliku poza typem i wersją (UZG-63; identyfikator komunikatu bywa wolnym tekstem banku).
- **Źródło** (`llx_bankimport_stmt_source`): wyciąg albo awizo numer `statement_index` (pozycja w pliku) dowodu `fk_evidence` zarejestrowany dla rachunku Dolibarra `fk_account` (UK `fk_account`, `fk_evidence`, `statement_index`). To zapis tego, co wczytano i w jakiej kolejności; współrzędne źródła dla decyzji 2D. Według W-5 źródło dodatkowe jest na poziomie wyciągu, nie wpisu.
- **Nagłówek** (`llx_bankimport_stmt_header`, nowa tabela według W-4): jeden wiersz na odcisk i rachunek (UK `fk_account`, `fingerprint`); wartości z pierwszego źródła; kwoty w jednostkach minimalnych (`bigint`); odcisk `StatementFingerprint` z wersją przepisu (`fingerprint_recipe`) i kluczem okresu. Dane pochodne: przebudowywane ze źródeł i archiwum. Konflikt `statement_content_conflict` to dwa nagłówki tego samego rachunku z tym samym kluczem okresu; nic nie jest nadpisywane.
- Opublikowana `llx_bankimport_statement` i zapis importu bez zmian (W-4); stara tabela jest czytana tylko na styku łańcucha sald przy przejściu `import → reconcile` (P12).

### 29.2 Krok 1: czysta logika i schemat (J)

- `Reconcile\StatementRegister::plan(dokument, LedgerAccount, znane odciski)`: wyciągi i awiza rachunku (te, które przechodzą `AccountMatch`), wartości nagłówka (`HEADER_COLUMNS`), odcisk dla klucza rachunku Dolibarra i klasyfikacja `new` / `duplicate` / `statement_content_conflict` (także między wyciągami jednego pliku). Identyfikator wyciągu z IBAN albo `Othr/Id` rachunku z pliku w środku (w zapisie, który `AccountMatch` uznaje za ten sam numer) dostaje `MASK` w miejsce numeru. Awizo bez klucza okresu (nigdy w konflikcie przez okres). Teksty dłuższe niż granice ISO (`FIELD_LIMITS`, równe kolumnom) odmawiają całego pliku (`statement_field_too_long`).
- `StatementFingerprint::RECIPE` publiczna, `restore()` (odcisk z bazy), `withoutPeriod()`.
- `StatementChecks::continuityOfChain()`: ciągłość z wierszy łańcucha w jednostkach minimalnych; `continuity()` z wyciągów przechodzi przez nią (jedna droga do `StatementContinuity`).
- `DolibarrLedger::amountToMinor()` publiczna (kwota `double` z bazy → jednostki minimalne, jedna definicja dla linii, salda i starej tabeli wyciągów), `account()`.
- SQL: `llx_bankimport_evidence`, `llx_bankimport_stmt_source`, `llx_bankimport_stmt_header` z plikami `.key.sql`; `RegisterSchemaTest` (kolumny, klucze, długości równe `FIELD_LIMITS`, kwoty `bigint`, brak kolumn na numer rachunku, `msg_id`, `storage_path`).
- Dowód Red (`vendor/bin/phpunit --filter 'StatementRegisterTest|RegisterSchemaTest|test_2c5'`, przed kodem): Tests: 17, Errors: 17 — `Class "BankImport\Reconcile\StatementRegister" not found` (12), `Class "BankImport\EvidenceRegistry" not found` (4), `Call to undefined method …StatementChecks::continuityOfChain()` (1). Po kodzie: `vendor/bin/phpunit` 616 zielonych, 9 pomijanych.

### 29.3 Krok 2: klej rejestru (I, K)

- `core/class/EvidenceRegistry.php` (klej z bazą i plikami, poza czystym `Reconcile/`):
  - `ingest(rachunek, treść, kanał, użytkownik)`: kanał ze stałych `CHANNELS`; treść musi być komunikatem camt przyjętym przez `CamtParser` (`file_unreadable`); rachunek bieżącego podmiotu w trybie `reconcile` (`DolibarrLedger::open()`: `account_unavailable`, `unreadable`, `not_reconcile_mode`); potem w jednej transakcji: blokada wiersza rachunku (`FOR UPDATE`, jedno wczytanie na rachunek naraz), odciski znane z nagłówków, plan (`no_statement_of_account`, `statement_field_too_long`), dowód po (`entity`, `sha256`), **plik do archiwum przed wierszami** (zapis obok i `rename`, więc nigdy pół pliku; istniejący plik musi mieć skrót równy nazwie, inaczej `archive_mismatch` i nic nie jest nadpisane), wiersz dowodu, źródła nowych pozycji, nagłówki pozycji `new` i `statement_content_conflict`. Każda odmowa przed plikiem nie zostawia ani wiersza, ani pliku; błąd po pliku zostawia sam plik, a ponowne wczytanie dokańcza rejestr (2C-3).
  - `rebuild(rachunek)`: w jednej transakcji usuwa nagłówki rachunku i odtwarza je ze źródeł w kolejności wczytania, czytając każdy plik z archiwum (skrót sprawdzany), z odciskiem liczonym bieżącym przepisem (odcisk źródła poprawiany, gdy przepis się zmienił); brak albo zmiana pliku = `archive_mismatch`, plik, który nie daje już pozycji rachunku = `source_unmatched`, plik odrzucony przez bieżący plan = kod planu; nic nie zmienione (2C-4).
  - `continuity(rachunek)`: łańcuch z nagłówków camt.053 z numerem i oboma saldami, bez nagłówków w konflikcie (która wersja jest prawdziwa, rozstrzyga człowiek); na styku z trybem `import` dla każdej waluty ostatni wyciąg starej tabeli o numerze niższym niż pierwszy zarejestrowany (W-4, P12), kwoty `double` przez `DolibarrLedger::amountToMinor()`; wynik `StatementChecks::continuityOfChain()`. Od 2026-12-25 łańcuch idzie po okresie wyciągu, numer rozstrzyga remis (`odbior-ebics.md` §23).
  - `conflicts(rachunek)`: grupy nagłówków o tym samym kluczu okresu.
  - Loguje wyłącznie błąd bazy albo skrót pliku, nigdy treść ani numer rachunku.
- Deskryptor: `$this->dirs = array('/bankimport/evidence')` — katalog archiwum tworzony przy aktywacji (zostaje przy wyłączeniu, jak tabele).
- `document.php?modulepart=bankimport` nie wydaje plików archiwum: moduł nie ma uprawnienia `read`/`lire`, więc ogólna kontrola Dolibarra odmawia każdemu poza administratorem, a administratorowi plik wydaje, jak pliki każdego modułu (oba przypadki sprawdzone testem).
- `WritePathChokePointTest`: inwentarz rośnie wyłącznie o zapisy `EvidenceRegistry` (INSERT ×3, DELETE i UPDATE w `rebuild`); nowy `test_2c_register_writes_only_its_own_tables`: każdy zapis rejestru nazywa jedną z jego trzech tabel, bez metod zapisu rdzenia i `writePlan()`.
- Harness: PHP w kontenerze (aktywacja, zasiew aktualizacji, testy) jako użytkownik serwera WWW (`BI_HARNESS_PHP_USER=www-data`). **Znalezisko:** aktywacja jako root tworzyła katalog dokumentów modułu należący do roota, przez co `import.php` (serwer WWW) nie mógł utworzyć `bankimport/temp` i podgląd importu przez HTTP upadał (3 testy). Przy aktywacji ze strony modułów (użytkownik serwera WWW) problemu nie ma; administrator aktywujący moduł skryptem jako root musi poprawić właściciela katalogu.
- Dowód Red (`tests/harness/run-integration.sh --filter EvidenceRegistryTest`, przed klejem): Tests: 13, Errors: 13 — `Call to undefined method BankImport\EvidenceRegistry::ingest()` (10), `…::archiveDirectory()` (3). Inwentarz zapisu: Red `test_every_modifying_query_is_inventoried` (5 nowych zapisów) przed dopisaniem do listy.
- Mutacje po zazielenieniu (każda wyłapana, cofnięta): brak maskowania identyfikatora (UZG-63), nagłówki w konflikcie w łańcuchu, brak styku ze starą tabelą (P12), brak kontroli skrótu istniejącego pliku.
- Wynik: `tests/harness/run-integration.sh` 64 zielone (51 + 13), deprecacje tylko znane; `vendor/bin/phpunit` 617 zielonych, 9 pomijanych.

### 29.4 Krok 3: aktualizacja z wcześniejszego drzewa (I)

- `upgrade-seed.php`: drzewo z tabelą trybu (od 2A, np. `7b43f98`) blokuje import rachunku bez trybu, więc zasiew ustawia `import` jego własnym kodem przed importem fikstur; `v0.0.18` bez zmian.
- `UpgradeTest` (jeden test, kroki w kolejności): przed ponowną aktywacją z `v0.0.18` import odmawia (`unreadable`), z `7b43f98` rachunki zostają w `import`, a te same pliki dają same pominięcia; po wyłączeniu i włączeniu modułu `FinancialSnapshot` i tabele istniejące wcześniej bez zmian (liczba wierszy, `CHECKSUM TABLE`), każda tabela modułu jest, nowe puste, **katalog archiwum utworzony przy aktywacji**; tryby: z `v0.0.18` każdy rachunek `unset` (W-3), z `7b43f98` bez zmian; ponowny import po wyborze `import` same pominięcia; nowy rachunek w trybie `reconcile` archiwizuje plik bajt w bajt i rejestruje go raz, bez zmiany tabel finansowych.
- `HarnessFixtures::MODULE_TABLES` wypisuje tabele rejestru literalnie: zasiew czyta tę listę obok starszego drzewa, a `EvidenceRegistry` ładuje klasy, które zderzyłyby się z jego klasami (`Cannot redeclare class BankImport\Amount`); `RegisterSchemaTest` sprawdza nazwy ze stałymi.
- Red: test powstał po kodzie, więc sprawdzony mutacją: pusty `$this->dirs` w deskryptorze (katalog powstawałby dopiero przy pierwszym wczytaniu) — test upada na „archive directory created on activation”; mutacja cofnięta.
- Wynik: `tests/harness/upgrade.sh v0.0.18` zielony (35 asercji), `tests/harness/upgrade.sh 7b43f98` zielony (29 asercji); przebieg domyślny na świeżym harnessie 64 zielone; `vendor/bin/phpunit` 618 zielonych, 9 pomijanych; `php -l` całego repozytorium na `php:8.0-cli` czysto.

### 29.5 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2C-1, UZG-60 | `EvidenceRegistryTest::test_2c1_*` (plik `…/bankimport/evidence/<sha256>` bajt w bajt, skrót pliku = zapisany, wiersz dowodu z rozmiarem, typem, wersją i kanałem; ponowne wczytanie: zero nowych wierszy i plików, `registered=false`), `test_archived_file_that_does_not_match_its_name_*` (plik niezgodny z nazwą nienadpisany, odmowa) | zielone |
| 2C-2 | `test_2c2_same_statement_from_another_file_*` (dokument powtórny DUPL z innym MsgId: drugie źródło, jeden nagłówek z wartościami pierwszego), `test_2c2_same_period_with_other_content_*` (`statement_content_conflict`, pierwszy nagłówek bez zmian, `conflicts()` z obiema pozycjami, oba poza łańcuchem sald) | zielone |
| 2C-3 | `test_2c3_*`: ukryta tabela źródeł → `unreadable` po zapisie pliku, wiersze wycofane; pozostałość pliku tymczasowego; ponowne wczytanie daje nagłówki równe wczytaniu bez przerwy | zielone |
| 2C-4 | `test_2c4_headers_are_rebuilt_*` (usunięte nagłówki i zepsute odciski źródeł → przebudowa odtwarza oba co do wartości), `test_2c4_rebuild_without_the_archived_file_*` (`archive_mismatch`, nic nie zmienione), `test_2c4_rebuild_refuses_a_source_*` (`source_unmatched`) | zielone |
| 2C-5, P12 | `test_2c5_*` (plik wielowalutowy wczytany dla rachunku CHF i rachunku drugiej waluty: przerwa tylko w łańcuchu drugiej), `test_p12_chain_continues_*` (styk ze starą tabelą po przejściu `import → reconcile`: ciągły i z przerwą; identyfikator starej tabeli z IBAN zamaskowany), `test_p12_only_the_direct_predecessor_*` (trzy wyciągi starej tabeli i nakładający się numer: wchodzi tylko bezpośredni poprzednik; mutacje filtra i wyboru wyłapane), `test_reprint_loaded_first_*` (kopia poza łańcuchem, oryginał przejmuje nagłówek, także przy przebudowie), `StatementChecksTest::test_2c5_*` (J) | zielone |
| 2C-5, UZG-63 | `test_uzg63_*`: fikcyjny IBAN (z poprawną sumą kontrolną, inny w każdym przebiegu) w `MsgId` i w identyfikatorach wyciągu i awiza (także ze spacjami); zrzut wszystkich tabel modułu, log debug (przechwycony, zawiera zapytania rejestru) i wyniki bez numeru; `StatementRegisterTest` (maskowanie w trzech zapisach, `Othr/Id`), `RegisterSchemaTest` (brak kolumn na numer rachunku i `msg_id`) | zielone |
| 2C-6 | `test_2c6_*` (`FinancialSnapshot` i sumy kontrolne tabel `import`/trybu bez zmian po wczytaniach, konflikcie, przebudowie i ciągłości), `WritePathChokePointTest::test_2c_register_writes_only_its_own_tables` (K) | zielone |
| odmowy | `test_refusals_write_neither_rows_nor_files`: tryb `import`, inny podmiot, inny rachunek, inna waluta, plik nie-camt, za długi identyfikator, nieznany kanał — zero wierszy i plików; odczyty dla rachunku w trybie `import` odmawiane; `test_headers_of_an_older_fingerprint_recipe_*` (`register_rebuild_needed` do przebudowy); `test_a_load_inside_an_open_transaction_*` (`inside_transaction`) | zielone |
| prywatność archiwum | `test_archive_is_not_served_by_document_php_*` (strona odmowy dostępu, bez treści pliku) | zielone |
| aktualizacja | `UpgradeTest` przez `upgrade.sh v0.0.18` i `upgrade.sh 7b43f98` (§29.4) | zielone |

### 29.6 Decyzje sesji [do potwierdzenia]

- **D2C-a** Trzy tabele: dowód (fakty o pliku), źródło (który wyciąg którego pliku wczytano dla którego rachunku, w kolejności) i nagłówek (pochodny, jeden na odcisk). Powód: nagłówki dają się przebudować z archiwum po zmianie przepisu odcisku (N-B), a kolejność źródeł czyni przebudowę deterministyczną. Odrzucona alternatywa: §11 (`fk_evidence` w nagłówku wyciągu, źródła na poziomie wpisu) — W-5 i niezależność od kolejności.
- **D2C-b** Dowód bez `fk_account`, `msg_id` i `storage_path`: rachunek jest w źródłach (plik może dotyczyć kilku rachunków), ścieżka wynika ze skrótu, `MsgId` bywa wolnym tekstem banku z numerem rachunku. Odrzucona alternatywa: kolumny z §11.
- **D2C-c** Identyfikator wyciągu w nagłówku z numerem rachunku z pliku zamaskowanym (`*` w miejsce IBAN albo `Othr/Id` w zapisie uznawanym przez `AccountMatch`). Numery kolejne (`ElctrncSeqNb`, `LglSeqNb`) nie są maskowane (liczby porządku łańcucha). Odrzucone alternatywy: identyfikator jawny (łamie UZG-63, gdy bank wpisuje IBAN w `Stmt/Id`); brak identyfikatora w bazie (ekran i rekordy ciągłości nie miałyby czym opisać wyciągu).
- **D2C-d** Plik niebędący komunikatem camt, plik bez wyciągu rachunku i plik z tekstem ponad granicę ISO nie są archiwizowane (odmowa przed zapisem). Powód: archiwum trzyma dowody uzgadnianego rachunku, nie dowolne pliki użytkownika. Odrzucona alternatywa: archiwizować wszystko, co wgrano (paczki EBICS `parse_failed` trzyma archiwum odbiornika, `odbior-ebics.md` §6, §7.3).
- **D2C-e** Wyciąg innego rachunku albo waluty z pliku wielorachunkowego nie zostawia śladu w rejestrze; ten sam plik wczytany potem dla drugiego rachunku dopisuje źródła drugiego rachunku do istniejącego dowodu.
- **D2C-f** Awizo camt.054 nie ma klucza okresu (nigdy konflikt przez okres; kilka awiz tego samego dnia jest zwykłe), ale ma nagłówek i źródła (przeliczenie z archiwum potrzebuje listy awiz rachunku).
- **D2C-g** Konflikt treści nie jest zapisanym stanem, tylko wyliczeniem z nagłówków o tym samym kluczu okresu (symetryczny, niezależny od kolejności wczytania); wyciągi w konflikcie nie są ogniwami łańcucha sald, więc przerwa wokół nich jest widoczna do decyzji człowieka. Wynik `ingest()` podaje klasyfikację w chwili wczytania (`StatementFingerprint::classify()`).
- **D2C-h** Wartości nagłówka z pierwszego źródła (w kolejności wczytania), chyba że pierwsze było kopią (`CpyDplctInd`), a później przychodzi oryginał: wtedy oryginał (`StatementRegister::prefers()`, ta sama reguła przy przebudowie). Nagłówek, który ma tylko kopię, nie jest ogniwem łańcucha sald (jego numer bywa zastępczy, 999), więc brak oryginału widać jako przerwę. Odrzucona alternatywa: zawsze pierwsze źródło (fałszywa przerwa po DUPL 999, zgłoszenie G2C-2).
- **D2C-i** Styk z trybem `import` (P12, W-4): na każdą walutę jeden wyciąg starej tabeli — najwyższy numer niższy od pierwszego zarejestrowanego (pierwszego w czasie, `odbior-ebics.md` §23); starsze ogniwa starej tabeli nie są sprawdzane ponownie.
- **D2C-j** Wiersze rejestru i archiwum w podmiocie bieżącym (`$conf->entity`, katalog dokumentów modułu tego podmiotu). Przy rachunku współdzielonym między podmiotami (multicompany) każdy podmiot ma własny rejestr. Odrzucona alternatywa: podmiot rachunku (katalog innego podmiotu nie jest znany bez multicompany).
- **D2C-k** Równoczesne pierwsze wczytanie tego samego nowego pliku dla dwóch rachunków: drugie dostaje `unreadable` (unikalny klucz dowodu), ponowienie się udaje. Wczytania i przebudowy jednego rachunku są szeregowane blokadą wiersza rachunku.
- **D2C-l** Plik zapisany do archiwum, gdy wiersze się wycofały (błąd bazy), zostaje bez wiersza do ponownego wczytania; sprzątania osieroconych plików nie ma (retencja poza v1, §11).
- **D2C-m** Kanał `ebics` jest już w liście kanałów; powiązanie pliku z kontenerem paczki (dowód podrzędny, `odbior-ebics.md` §7.1) dokłada D6-3.
- **D2C-n** Harness uruchamia PHP w kontenerze jako użytkownik serwera WWW (znalezisko w §29.3).
- **D2C-o** Nagłówki liczone innym `StatementFingerprint::RECIPE` blokują wczytanie i listę konfliktów (`register_rebuild_needed`) do przebudowy; przebudowa nie dzieje się sama. Powód: przebudowa przelicza cały rejestr rachunku i może zmienić konflikty, więc ma być osobną, świadomą operacją (punkt wejścia w 2E albo w poleceniu). Odrzucona alternatywa: przebudowa w trakcie wczytania.
- **D2C-p** Wczytanie i przebudowa wywołane w otwartej transakcji odmawiają (`inside_transaction`): zagnieżdżone `rollback()` Dolibarra nie wycofałoby ich wierszy. Wywołujący (2E, D6-3) wołają poza transakcją.
- **D2C-q** Maskowanie obejmuje IBAN pełny, bez kodu kraju (np. polski NRB) i sam BBAN oraz `Othr/Id`; bez minimalnej długości `Othr/Id` (krótki numer zniekształca identyfikator, ale go nie ujawnia). Te same reguły maskują identyfikatory ze starej tabeli importu w rekordach ciągłości (numery rachunku Dolibarra).
- Bez punktu w `ChangeLog.md`: rejestr nie ma jeszcze punktu wejścia (ekran 2E, EBICS D6-3); po aktualizacji jedyną widoczną zmianą jest pusty katalog `bankimport/evidence` w katalogu dokumentów.

### 29.7 Bramki

Bramka 1 (sesja; od repozytorium na zewnątrz): brak podwójnych linii nie dotyczy (rejestr nie pisze do tabel rdzenia; inwentarz i migawki), wczytanie idempotentne i odporne na przerwanie, parser bez zmian (`LIBXML_NONET`, bez encji), zgodność rachunku, waluty i podmiotu przez `DolibarrLedger::open()` i `AccountMatch`, brak HTTP (uprawnienia i CSRF w 2E), `document.php` odmawia, SQL tylko z rzutowanymi liczbami i `escape()`, brak IBAN w tabelach i logu debug (test). Poprawione w bramce 1: osobny kod `source_unmatched` zamiast mylącego `archive_mismatch` przy przebudowie (z testem).

Bramka 2 (jeden recenzent Opus, tylko odczyt, `git diff 7b43f98` z drzewem roboczym): 0 wysokich, 4 średnie.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2C-1 | średnia | maskowanie nie łapało numeru bez kodu kraju (NRB) ani samego BBAN | poprawione z Red (dwa nowe przypadki w `StatementRegisterTest`): `mask()` z trzema formami IBAN |
| G2C-2 | średnia | kopia DUPL z numerem 999 wczytana przed oryginałem wchodziła do łańcucha | poprawione z Red: oryginał zastępuje wartości kopii (`prefers()`, także w przebudowie), kopie poza łańcuchem (D2C-h) |
| G2C-3 | średnia | wczytanie ignorowało `fingerprint_recipe`: po zmianie przepisu powtórzenia wyglądałyby na nowe | poprawione z Red: `register_rebuild_needed` (D2C-o) |
| G2C-4 | średnia | wybór poprzednika ze starej tabeli nieprzetestowany (mutacje przeżywały) | poprawione: test z trzema wyciągami i nakładającym się numerem; trzy mutacje wyłapane |
| G2C-5 | niska | wywołanie w otwartej transakcji zostawiłoby wiersze | poprawione z Red: `inside_transaction` (D2C-p) |
| G2C-6 | niska | deskryptor ładował cały stos klas uzgadniania dla jednej stałej | poprawione: katalog wpisany literalnie, `RegisterSchemaTest` porównuje ze stałą i pilnuje braku `EvidenceRegistry` w deskryptorze |
| G2C-7 | niska | odczyt `llx_bankimport_statement` powielony, nazwa tabeli w trzecim miejscu, własny porządek numerów | poprawione: `StoredStatements` (jeden czytnik i stała, używane przez import i rejestr), `StatementContinuity::seqOrder()` publiczna |
| G2C-8 | niska | zapytanie ciągłości bez `ORDER BY` | poprawione |
| G2C-9 | niska | przebudowa nazywała plik odrzucony przez plan `archive_mismatch`; dwa różne warunki „plik czytelny” | poprawione: kod planu; jeden warunek (`document !== null`, kontrakt `CamtParseResult`) |
| G2C-10 | niska | identyfikator starej tabeli w rekordzie ciągłości niezamaskowany | poprawione z Red: `mask()` numerami rachunku Dolibarra (D2C-q) |
| G2C-11 | niska | test 2C-1 mógł nie ćwiczyć zapisu na harnessie użytym ponownie | poprawione: treść unikalna dla przebiegu |
| G2C-12 | niska | test „nagłówek bez numeru” nic nie dowodził | poprawione: identyfikator z IBAN; plus test `mask()` |
| G2C-13 | niska | nieaktualne zdania w §11 i §29.3 | poprawione |
| G2C-14 | niska | krótki `Othr/Id` zniekształca identyfikator | zostawione świadomie (D2C-q) |
| G2C-15 | info | pozostałości `.tmp-*` po przerwanym zapisie nie są sprzątane; `LOCK_EX` zbędny | `LOCK_EX` usunięty; sprzątanie poza v1 (D2C-l) |
| G2C-16 | info | leniwe ładowanie `DolibarrLedger` bez komentarza | poprawione: komentarz w `open()` |
| G2C-17 | info | kilka wyciągów camt.053 z tym samym okresem (np. kilka przebiegów księgowania dziennie) staje się konfliktem | zapisane jako pytanie do N1/N-B: projekt odcisku z D6-1 (`odbior-ebics.md` §7.4); bezpieczne (nic nie nadpisane), ale głośne |
| G2C-18 | info | literał nazwy tabeli trybu w zasiewie | poprawione: `AccountModeStore::TABLE` |

Dowód Red poprawek (przed kodem): `vendor/bin/phpunit --filter 'StatementRegisterTest|RegisterSchemaTest'` Tests: 21, Errors: 1, Failures: 3 (`StatementRegister::mask()` nie istnieje; przypadki „no country” i „bban”; deskryptor); `tests/harness/run-integration.sh --filter EvidenceRegistryTest` Tests: 18, Errors: 2, Failures: 2 (`Undefined constant …REFUSED_REBUILD_NEEDED`, `…REFUSED_INSIDE_TRANSACTION`; niezamaskowany identyfikator starej tabeli; kopia w łańcuchu). Test poprzednika (G2C-4) zielony od początku, sprawdzony mutacjami. Mutacje po poprawkach: brak filtra „poniżej pierwszego”, wybór najniższego, `<=` zamiast `<`, niezamaskowany identyfikator starej tabeli — każda wyłapana, cofnięte.

### 29.8 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 622 zielone, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 69 zielonych, deprecacje tylko znane (§23.5, §27.8); `tests/harness/upgrade.sh v0.0.18` i `upgrade.sh 7b43f98` zielone; `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto; `bash -n` skryptów harnessu czysto. Nieuruchomione: zestaw `ebics/` (bez zmian w `ebics/`; biegnie w CI), formater i analiza statyczna (brak w `composer.json`), shellcheck (niedostępny). Bez punktu w `ChangeLog.md` (rejestr bez punktu wejścia). Wersja 0.0.18 bez zmian.

### 29.9 Następny krok

2D (rejestr decyzji, §25.4) w nowej sesji: decyzja niesie współrzędne źródła z `llx_bankimport_stmt_source` (dowód, pozycja wyciągu, numer wpisu i szczegółu) i wersję przepisu tożsamości. D6-3 może ruszyć na `EvidenceRegistry::ingest()` z kanałem `ebics` (powiązanie z kontenerem po jego stronie, D2C-m). Punkt wejścia przebudowy (D2C-o) i ekran rejestru: 2E. Do decyzji właściciela: D2C-a…q; pytanie G2C-17 do N1.

## 30. Przyrost 2D: rejestr decyzji (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-0, W-1, W-5 przyjęte przez właściciela 2026-12-19, §25.7). Zakres: kryteria 2D-1…2D-6 z §25.4, UZG-61, UZG-62, decyzje z §7.6, unieważnienie wyzwalaczem i przy nieaktualnej migawce, przeliczenie decyzji po zmianie przepisu tożsamości (N-1), aktualizacja z `v0.0.18` i `78ab994`. Bez punktu wejścia HTTP (ekran i uprawnienie `reconcile` to 2E, W-6), bez 2E i D6-3, bez podbicia wersji, bez nowych zależności. Gałąź `claude/d3cz2-2d`.

### 30.1 Model

- **Decyzja** (`llx_bankimport_decision`, tylko dopisywanie): wiersz pierwotny (`accept`, `reject`, `manual_pair`, `manual_group`, `explained`, §7.6) albo wiersz kończący inny wiersz pierwotny tego rachunku: `revoke` (człowiek) i `invalidate` (moduł; powód `line_deleted` z wyzwalacza albo `stale_assignment` z przeliczenia). Kolumny: rachunek, podmiot, typ, `fk_decision_revoked` (cel wiersza kończącego), `reason`, `note` (obowiązkowy dla `explained`), kto i kiedy. Żaden wiersz nie jest zmieniany ani usuwany; stan na dowolną chwilę to wiersze pierwotne z datą nie późniejszą niż ta chwila, bez tych, które do tej chwili zakończono (`DecisionHistory`).
- **Strona banku decyzji** (`llx_bankimport_decision_bank`, W-5 B): jedna pozycja banku na wiersz (decyzja `manual_group` z kilkoma pozycjami ma kilka wierszy): tożsamość z `EntryIdentity` i wersja przepisu, którym ją policzono; **współrzędne źródła** (dowód, pozycja wyciągu w pliku, `entryIndex` wpisu, `detailIndex` szczegółu albo brak) i **migawka strony banku** (poziom, kwota w jednostkach minimalnych, waluta, data księgowania).
- **Linie decyzji** (`llx_bankimport_decision_line`): linia `llx_bank` z migawką kwoty (jednostki minimalne) i daty operacji (§7.5).
- Bez tabel wpisów i szczegółów (W-5 B): pozycje banku są wyliczane z archiwum przy każdym przeliczeniu.

### 30.2 Przeliczenie z decyzjami

- Zakres przeliczenia to lista dowodów zarejestrowanych dla rachunku (`EvidenceRegistry::contents()`, pliki z archiwum ze sprawdzeniem skrótu); obowiązujące decyzje rachunku idą do `ReconcileService::run()` jako `RecordedDecision`.
- Tożsamość pozycji decyzji: przy bieżącej wersji przepisu tożsamość zapisana; przy innej (N-1, 2D-3) pozycja wskazana współrzędnymi w plikach zakresu (`BankPositions`), z kontrolą migawki strony banku. Migawka niezgodna albo dwie pozycje decyzji wskazujące tę samą tożsamość: decyzja **nierozstrzygnięta**, silnik zgłasza `stale_assignment` i niczego z niej nie stosuje. Plik decyzji spoza zakresu: pozycja poza przeliczeniem, jak przy bieżącym przepisie (linia zajęta, `reconciledElsewhere`).
- Do silnika idą tylko decyzje dotyczące przeliczenia (pozycja w zakresie albo linia w oknie dat); ich linie spoza okna są doczytywane po identyfikatorze (`LedgerSource::linesById()`), bo linia decyzji `manual_pair` może leżeć poza oknem (§7.6), a jej brak w odczycie silnik uznałby za usunięcie.

### 30.3 Zapis

- `DecisionRegister::record()` w jednej transakcji z blokadą wiersza rachunku (`FOR UPDATE`, jak `EvidenceRegistry`): obowiązujące decyzje, przeliczenie zakresu, unieważnienia `stale_assignment` dla decyzji, które przeliczenie uznało za nieaktualne, kontrola (`ManualDecisionValidator`, pozycje z zakresu, linie rachunku, dla `accept` para nadal proponowana, dla `reject` para proponowana albo w jednej grupie niejednoznacznej), zapis. Odmowa nie zapisuje niczego (także unieważnień).
- `revoke()`: tylko obowiązujący wiersz pierwotny tego rachunku. Wyzwalacz `BANKACCOUNTLINE_DELETE`: dla każdej obowiązującej decyzji z usuniętą linią wiersz `invalidate` / `line_deleted`; nigdy nie zwraca błędu (usunięcie linii nie może zależeć od modułu, 2D-2), nie blokuje wiersza rachunku (zakleszczenie wycofałoby usunięcie); gdy mu się nie uda, przeliczenie i tak widzi brak linii (`stale_assignment`), a najbliższy zapis dopisuje unieważnienie.

### 30.4 Analiza Fable i zmiany projektu

Właściciel kazał trudne pytania zlecać Fable. Projekt §30.1–§30.3 (przed kodem) przeszedł jedną analizę Fable (tylko odczyt, pytania o współbieżność i dane trwałe). Zgłoszenia i co z nimi zrobiono:

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| F-1 | wysoka | walidator R9 widział tylko decyzje „dotyczące przeliczenia”: linia spoza okna związana decyzją spoza zakresu dałaby się związać drugi raz | poprawione: walidator dostaje przełożenie **każdej** obowiązującej decyzji (`ReconcileOutcome::assignments`), filtr dotyczy tylko wejścia silnika |
| F-2 | wysoka | szczegół dopięty z camt.054 w paczce równych kwot: inne awizo albo inna kolejność dopięcia daje tę samą tożsamość złożoną i tę samą migawkę dla innego płatnika (także przy bieżącym przepisie) | poprawione: migawka szczegółu niesie skrót treści (`detail_hash`, `BankPositions::detailHash()`), porównywany przy każdym przepisie; niezgodny = decyzja nierozstrzygnięta |
| F-3 | wysoka | utrwalanie każdej `stale_assignment` zamieniałoby przyczyny zależne od zakresu (konflikt tożsamości po nowym eksporcie, paczka bez sumy, pozycja nierozstrzygnięta) w trwałe unieważnienie, zależne od tego, czy ktoś akurat coś zapisał | poprawione: silnik podaje przyczynę po stronie Dolibarra (`attribute` = `ledger_line`: linii nie ma, jest na innym rachunku albo zmieniła kwotę lub datę); tylko ją rejestr utrwala |
| F-4 | wysoka | decyzja innego przepisu spoza zakresu działa jak „gdzie indziej”, a ta sama pozycja może być w zakresie pod nową tożsamością z nakładającego się eksportu: podwójne związanie pozycji | poprawione: decyzja wiążąca jest odmawiana (`decision_recipe_outdated`), dopóki każda obowiązująca decyzja innego przepisu nie daje się umieścić w zakresie |
| F-5 | średnia | blokada musi być pierwszą instrukcją własnej transakcji; bez kluczy obcych; bez klucza unikalnego na celu wiersza kończącego | zgodne z projektem: odmowa `inside_transaction`, brak FK (test schematu), `DecisionHistory` przyjmuje kilka wierszy kończących |
| F-6 | średnia | `linesById()` musi filtrować `fk_account` (linia przeniesiona na inny rachunek) | zrobione, z mutacją |
| F-7 | średnia | walidator musi dostać stan po unieważnieniach, inaczej nieaktualna decyzja blokuje swoją linię | zrobione, z testem i mutacją |
| F-8 | średnia | instrukcje wyzwalacza w punkcie zapisu (`SAVEPOINT`), jedno `INSERT … SELECT` | zrobione; PostgreSQL nie jest w harnessie, więc 2D-2 sprawdzone tylko na MariaDB; istniejące `DELETE` z `line_ref` w tym samym wyzwalaczu ma tę samą ekspozycję na PostgreSQL (bez zmian, poza zakresem) |
| F-9 | niska | ponowne użycie identyfikatora linii po restarcie starszego MySQL przy nieudanym wyzwalaczu „ożywia” decyzję | zostawione (D2D-j) |
| F-10 | niska | linie doczytane po identyfikatorze po końcu okna trafiają do list w drodze albo braków, gdy ich decyzja jest nieaktualna albo jest odrzuceniem | zostawione (D2D-k); mostek bez wpływu |

### 30.5 Krok 1: czysta logika, schemat, klej (J)

- `Reconcile\DecisionHistory`: wiersze pierwotne i kończące, stan na chwilę (`effective()`), kto może być zakończony (`endRefusal()`), historia w złym kształcie = wyjątek, nie zgadywanie.
- `Reconcile\RecordedDecision`: decyzja z rejestru (strona banku: tożsamość, przepis, współrzędne, migawka ze skrótem treści szczegółu; linie z migawką).
- `Reconcile\BankPositions`: pozycje przeliczenia ze współrzędnymi (ta sama reguła co w silniku: `ReconcileEngine::entryExclusion()`), `translate()` decyzji na przypisania silnika (§30.2).
- `PriorAssignment::$resolved`; silnik: decyzja nierozstrzygnięta = `stale_assignment` bez zastosowania; przyczyna po stronie Dolibarra w `attribute` = `ledger_line` (`ReconcileEngine::STALE_LEDGER_LINE`; zmiana oczekiwania jednego istniejącego testu UZG-37 z `null` na `ledger_line`).
- `ReconcileService::run(…, decisions)`: klucze plików z wejścia (w kleju identyfikatory dowodów), `BankPositions`, przełożenie wszystkich decyzji (`assignments`), decyzje nieumieszczone (`unplaced`), do silnika tylko dotyczące przeliczenia, linie decyzji spoza okna przez `LedgerSource::linesById()`.
- SQL: `llx_bankimport_decision`, `llx_bankimport_decision_bank`, `llx_bankimport_decision_line` z kluczami; bez kluczy obcych i bez klucza unikalnego na `fk_decision_revoked` (`RegisterSchemaTest`).
- Klej: `DecisionRegister` (`record()`, `revoke()`, `result()`, `history()`, `effective()`, `invalidateLine()`), `EvidenceRegistry::contents()` (pliki zakresu z archiwum), `DolibarrLedger::run()` i `linesById()` (zawsze z `fk_account`), wspólna cecha `RegisterSql` (zapytania, blokada wiersza rachunku, chwila, log błędu) dla obu rejestrów; wyzwalacz woła `invalidateLine()` w `try/catch (\Throwable)`.
- Dowód Red (przed kodem): `vendor/bin/phpunit --filter 'DecisionHistoryTest|BankPositionsTest|ReconcileServiceDecisionsTest|test_2d3'` Tests: 36, Errors: 22, Failures: 14 (`Class … BankPositions not found` ×9, `RecordedDecision` ×15, `DecisionHistory` ×10, silnik bez `resolved` ×1); po klasach czystych przed zmianą usługi 2 porażki (`proposed` zamiast `confirmed`, brak `stale_assignment`); schemat: `--filter RegisterSchemaTest` Tests: 10, Errors: 5 (`Class "BankImport\DecisionRegister" not found`); inwentarz zapisu: `test_every_modifying_query_is_inventoried` z 4 nowymi zapisami przed dopisaniem.

### 30.6 Krok 2: harness (I)

- `tests/Integration/DecisionRegisterTest.php` (12 testów) i `tests/harness/decision-race.php` (jedna strona wyścigu: czeka na plik startu, zapisuje decyzję, wynik plikiem zapisanym obok i przemianowanym). `UpgradeTest` dostaje krok 2D (decyzja `explained` po aktualizacji, odczyt, cofnięcie, migawka finansowa bez zmian); `HarnessFixtures::MODULE_TABLES` wypisuje trzy nowe tabele.
- Uczciwie: klej powstał przed testami integracyjnymi (jak w 2C). Red: na harnessie bez nowych tabel (moduł nieaktywowany ponownie) Tests: 12, Errors: 1, Failures: 10. Mutacje po zazielenieniu, każda wyłapana i cofnięta: M1 bez `FOR UPDATE` (test blokady i wyścig dwóch procesów), M2 wyzwalacz bez unieważnienia (2D-2), M3 walidator widzi unieważnione (zmieniona linia), M4 utrwalanie każdej nieaktualności (2D-3), M5 `linesById()` bez `fk_account` (2D-4, obca linia), M6 bez odmowy starego przepisu (2D-3), M7 bez kontroli pozycji wykluczonej, M8 bez kontroli linii podanej dwa razy (pierwsza wersja przypadku `[l60, l60]` mutację przepuszczała, bo i tak łamała liczność; wzmocniona do `[l60, l60, l40]`).

### 30.7 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2D-1, UZG-61 | `DecisionHistoryTest` (J: stan na chwilę, kolejność wierszy bez znaczenia, kto może być zakończony, podwójne zakończenie); `test_2d1_*` (I: wiersz decyzji niezmieniony po cofnięciu, cofnięcie nowym wierszem, strona banku zostaje, stan na trzy chwile); `WritePathChokePointTest::test_2d_decision_register_only_appends_to_its_own_tables` (K: tylko `INSERT`, tylko własne tabele) | zielone |
| 2D-2, UZG-62 | `test_2d2_deleting_a_line_invalidates_its_decision` (usunięcie przez `AccountLine::delete()`: `invalidate` / `line_deleted`; linia bez decyzji niczego nie zmienia); `test_2d2_deletion_succeeds_even_when_the_register_fails` (ukryta tabela decyzji: linia i tak usunięta, transakcja rdzenia zamknięta, potem `stale_assignment` z `ledger_line` i unieważnienie przy następnym zapisie) — tylko MariaDB (F-8) | zielone |
| §7.4 nieaktualna migawka | `test_changed_line_makes_the_decision_stale_and_the_next_write_ends_it` (odczyt nic nie zapisuje; nowa decyzja bierze linię nieaktualnej) | zielone |
| 2D-3, N-1 | `BankPositionsTest` (J: współrzędne, nakładające się eksporty, inny przepis po współrzędnych, niezgodna migawka i skrót treści szczegółu, dwie pozycje w jednej tożsamości, poza zakresem), `ReconcileServiceDecisionsTest::test_2d3_*`, `ReconcileEngineAssignmentTest::test_2d3_*`; `test_2d3_decisions_of_another_recipe_*` (I: decyzja zapisana „pod poprzednim przepisem” obowiązuje dla tej samej pozycji, niezgodna = `stale_assignment`, wiążąca decyzja odmówiona do cofnięcia nierozstrzygniętej). Przepis n+1 symulowany wierszami przepisanymi na inną wersję i tożsamość: stała `RECIPE` jest jedna, a dla rejestru to ta sama sytuacja | zielone |
| 2D-4 | `test_2d4_*` (nieaktualna i nieproponowana propozycja, kwota, znak, suma grupy, pozycja spoza zakresu, wykluczona, obca linia, liczność, linia dwa razy, notatka; odmowa nic nie zapisuje; poprawne `accept`, `manual_group`, `explained`) | zielone |
| 2D-5, R9 | `test_2d5_a_second_decision_*` (ta sama linia, ta sama pozycja), `test_2d5_a_write_waits_for_the_account_lock` (druga sesja trzyma wiersz rachunku: zapis odmawia po czasie oczekiwania, nic nie zapisane), `test_2d5_two_processes_at_once_leave_one_decision` (4 rundy dwóch procesów: jedna decyzja, druga `competing_assignment`; bez blokady upada) | zielone |
| 2D-6 | `test_2d6_*` (`FinancialSnapshot` i inne tabele modułu bez zmian, brak IBAN w tabelach decyzji), `test_refusals_*` (inny zakres, pusty zakres, inny podmiot, otwarta transakcja, tryb `unset`); R2-B3 (a): `test_r2b3_*`. **Uprawnienie i token: 2E** (D2D-i) | zielone |
| aktualizacja | `upgrade.sh v0.0.18` i `upgrade.sh 78ab994`: nowe tabele po wyłączeniu i włączeniu modułu, puste, istniejące bez zmian, decyzja po aktualizacji | zielone |

### 30.8 Decyzje sesji [do potwierdzenia]

- **D2D-a** Trzy tabele: decyzja, strona banku (osobna tabela, bo `manual_group` łączy kilka pozycji z jedną linią), linie. Odrzucona alternatywa: §11 (`fk_entry` w decyzji; wymaga tabel wpisów, W-5).
- **D2D-b** Koniec decyzji to nowy wiersz `revoke` (człowiek) albo `invalidate` z powodem (moduł); cofnięcia się nie cofa (nowa decyzja zamiast tego). Odrzucona alternatywa: kolumna „obowiązuje” zmieniana w miejscu.
- **D2D-c** Unieważnienie przy nieaktualnej migawce zapisuje tylko udany `record()` i tylko dla przyczyny po stronie Dolibarra (F-3); odczyt nigdy nie pisze; odmowa wycofuje także unieważnienia. Odrzucone: zapis przy odczycie; utrwalanie każdej `stale_assignment`.
- **D2D-d** Tożsamość decyzji innego przepisu: współrzędne w zakresie z migawką; poza zakresem zostaje stara tożsamość („gdzie indziej”); decyzje wiążące odmawiane, dopóki taka decyzja nie da się umieścić (F-4). Odrzucona alternatywa: osobna operacja przepisania tożsamości (dopisanie nowych decyzji) — do rozważenia w N-B, gdy przepis naprawdę się zmieni.
- **D2D-e** `accept` tylko dla pary proponowanej; `reject` dla pary proponowanej albo dwóch stron jednej grupy niejednoznacznej (odrzucenie kandydatki rozstrzyga niejednoznaczność). Odrzucona alternatywa: `reject` dowolnej pary (zbędne zapisy) albo tylko proponowanej (nie da się rozwiązać grupy bez `manual_pair`).
- **D2D-f** Zakres przeliczenia wybiera wywołujący (lista dowodów rachunku; ekran 2E). Odrzucona alternatywa: zawsze całe archiwum rachunku (okres całej historii, koszt rośnie bez końca).
- **D2D-g** Do silnika tylko decyzje dotyczące przeliczenia, ich linie spoza okna doczytywane; walidator R9 widzi wszystkie (F-1).
- **D2D-h** Wyzwalacz bez blokady rachunku, w punkcie zapisu, jednym `INSERT … SELECT`, w `try/catch`; `fk_user` = kto usunął linię. Siatką bezpieczeństwa jest wykrycie braku linii przy przeliczeniu.
- **D2D-i** Bez punktu wejścia HTTP i bez sprawdzania uprawnień w rejestrze (jak D2A-d); część „uprawnienie i token” kryterium 2D-6 przechodzi do 2E razem z uprawnieniem `reconcile` (W-6). R2-B3 (b)–(d) wymagają silnych identyfikatorów linii (E13), więc w 2D tylko (a); pełne R2-B3 w 2G.
- **D2D-j** (F-9) Ponowne użycie identyfikatora linii przy nieudanym wyzwalaczu może „ożywić” decyzję; zostawione (migawka bez `datec`).
- **D2D-k** (F-10) Linie decyzji doczytane spoza okna mogą trafić do list w drodze albo braków; zostawione, mostek bez wpływu.
- **D2D-l** Notatka do 255 znaków (dłuższa odmawiana, nie obcinana), obowiązkowa dla `explained`; to tekst człowieka — moduł sam nie zapisuje w niej numeru rachunku, ekran 2E może o tym przypominać.
- **D2D-m** Wiersze decyzji w podmiocie bieżącym (jak D2C-j).
- **D2D-n** Pozycja wykluczona przez silnik (wpis niezaksięgowany, w innej walucie, zerowy) nie może być stroną żadnej decyzji (`excluded_bank_item`, G2D-1).
- Bez punktu w `ChangeLog.md`: rejestr nie ma jeszcze punktu wejścia (2E); po aktualizacji jedyną zmianą są trzy puste tabele.

### 30.9 Bramki

Bramka 1 (sesja; od repozytorium na zewnątrz): brak zapisu do tabel rdzenia (inwentarz, migawki), brak podwójnych linii nie dotyczy, parser bez zmian, rachunek, waluta i podmiot przez `DolibarrLedger::open()`, `AccountMatch` i `linesById()` z `fk_account`, brak HTTP (uprawnienia i CSRF w 2E), SQL z rzutowanymi liczbami i `escape()`, brak IBAN w tabelach i logach (logowany jest błąd bazy i identyfikator linii). Poprawione w bramce 1: jedno miejsce otwarcia rachunku (`open()`), stała punktu zapisu wyzwalacza, wspólna cecha `RegisterSql` zamiast kopii pomocników SQL.

Bramka 2 (jeden recenzent Opus, tylko odczyt, `git diff 78ab994` z drzewem roboczym): 0 wysokich, 3 średnie.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2D-1 | średnia | `BankPositions` powielał regułę pozycji silnika i z nią się rozjeżdżał (szczegóły wpisu wykluczonego) | poprawione z testem: `ReconcileEngine::entryExclusion()` wspólne; `record()` odmawia pozycji wykluczonej (`excluded_bank_item`, D2D-n); mutacje wyłapane |
| G2D-2 | średnia | wyjątek z rejestru w wyzwalaczu przerwałby usunięcie linii | poprawione: `try/catch (\Throwable)` z logiem |
| G2D-3 | średnia | wyzwalacz ładował cały stos klas uzgadniania przy każdym usunięciu linii | poprawione: `DecisionRegister` na górze ładuje tylko `DecisionHistory` i `RegisterSql`, resztę `open()` |
| G2D-4 | niska | `history()` powielał odczyt historii | poprawione: jeden czytnik |
| G2D-5 | niska | `record()` i `result()` powielały przebieg zakresu | poprawione: `runScope()` |
| G2D-6 | niska | `LEVEL_*` powielone; `REASON_STALE` wpisane | `LEVEL_*` aliasy silnika; `REASON_STALE` zostaje wpisane (wyzwalacz nie ładuje silnika), równość pilnowana testem |
| G2D-7 | niska | `TYPES` wypisane ręcznie | poprawione: `[...PRIMARY_TYPES, ...ENDING_TYPES]` |
| G2D-8 | niska | chwila SQL wpisana w wyzwalaczu | poprawione: `RegisterSql::sqlNow()`; kopie w `AccountModeStore` i `BankImport` poza zakresem |
| G2D-9 | niska | `outdatedOutsideScope()` przekładał decyzje drugi raz | poprawione: `ReconcileOutcome::$unplaced` |
| G2D-10 | niska | linia podana dwa razy omijała kontrolę liczności | poprawione z testem i mutacją |
| G2D-11 | niska | `array_merge` w pętli | poprawione |
| G2D-12 | niska | liczby bez nazw w teście wyścigu, nieatomowy zapis wyniku, sprzątanie poza `finally` | poprawione |
| G2D-13 | info | akapit między znacznikami `@property-read` | poprawione |
| G2D-14 | info | `contents()` otwiera rachunek drugi raz w `record()` | zostawione: dwa odczyty po kluczu na zapis |
| G2D-15 | info | test „tylko dopisywanie” widzi słowo na początku literału | opisane w teście |

### 30.10 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 666 zielonych, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 81 zielonych, deprecacje tylko znane (§23.5, §27.8); `tests/harness/upgrade.sh v0.0.18` i `upgrade.sh 78ab994` zielone; `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto; `bash -n` skryptów harnessu czysto. Nieuruchomione: PostgreSQL (brak w harnessie; F-8), zestaw `ebics/` (bez zmian; CI), formater i analiza statyczna (brak w `composer.json`), shellcheck. Wersja 0.0.18 bez zmian.

### 30.11 Następny krok

2E (ekran wyniku, uprawnienie `reconcile` W-6, opis pozycji W-7, punkt wejścia decyzji z tokenem i przebudowy D2C-o) w nowej sesji. Do decyzji właściciela: D2D-a…n; pytanie N-B (przepis tożsamości) bez zmian — mechanizm przeliczenia gotowy (2D-3).

## 31. Przyrost 2E: ekran wyniku z decyzjami (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-6, W-7, W-8 przyjęte przez właściciela 2026-12-19, §25.7). Zakres: UZG-64, R2-B4 (c)(d), część „uprawnienie i token” z 2D-6 (D2D-i), punkt wejścia przebudowy rejestru (D2C-o), opis pozycji banku (W-7), aktualizacja z `v0.0.18` i `9f80c3f`. Poza zakresem: odsyłacz do natywnego ekranu, numer wyciągu i „potwierdzone natywnie” (2F), D6-3, pola reguł na stronie ustawień (D2E-h). Bez podbicia wersji (0.0.18), bez nowych zależności. Gałąź `claude/d3cz2-2e`.

### 31.1 Projekt

- **Uprawnienie** `bankimport` / `reconcile`, numer `numero + 1` (104002, W-6), domyślnie nienadane (`rights[][3] = 0`); opis z pliku językowego (`Permission104002`). Odczyt wyniku, wczytanie pliku, decyzje, cofnięcie i przebudowa wymagają tego uprawnienia; tryb rachunku nadal tylko administrator (§4.3). Natywne „Uzgodnij” zostaje przy `banque`/`consolidate` (2F).
- **Menu** lewe w module Bank: „Uzgadnianie wyciągów” → `/custom/bankimport/reconcile.php`, widoczne tylko z uprawnieniem `reconcile`. Uprawnienie i menu powstają przy aktywacji, więc po aktualizacji moduł trzeba raz wyłączyć i włączyć (jak w 2A).
- **`reconcile.php`** (klej HTTP, bez logiki domeny): `CSRFCHECK_WITH_TOKEN`, więc każde żądanie POST i każde żądanie z parametrem `action` wymaga ważnego tokenu niezależnie od konfiguracji instancji; kontrola uprawnienia przed jakąkolwiek akcją (`accessforbidden()`). Widok (GET bez `action`): wybór rachunku spośród rachunków bieżącego podmiotu w trybie `reconcile`, lista dowodów wczytanych dla rachunku (zakres przeliczenia z pól wyboru; domyślnie wszystkie, D2E-c), wynik `DecisionRegister::result()` i obowiązujące decyzje. Akcje (POST z tokenem, potem przekierowanie na widok): `upload` (`EvidenceRegistry::ingest()`, kanał `upload`, limit `BankImport::MAX_FILE_SIZE`), `decide` (`DecisionRegister::record()`: typ, pozycje banku, linie, notatka), `acceptall` (każda para proponowana przez `record(accept)`), `revoke`, `rebuild` (`EvidenceRegistry::rebuild()`, tylko przy `register_rebuild_needed`). Rachunek zawsze przez `DolibarrLedger::open()` (podmiot, tryb), więc rachunek innego podmiotu albo nie w trybie `reconcile` daje odmowę z komunikatem i żadnych danych.
- **Opis pozycji banku (W-7):** odczyt tekstu z `EntryPlan::planXmlEntry()` wydzielony do czystego `EntryText` (`ofDetail()` dla jednego `TxDtls` z kierunkiem, `combine()` jak dotąd: pierwsza niepusta nazwa, IBAN i BIC, teksty sklejone `|`, w braku `AddtlNtryInf`). `EntryPlan` woła go bez zmiany wyniku (test niezmienności planu na wszystkich fiksturach XML z wzorcem wygenerowanym z `9f80c3f`). Parser trybu czyta przez `ofDetail()` nazwę kontrahenta i tekst każdego szczegółu oraz `AddtlNtryInf` wpisu **tylko w pamięci**: poza `toArray()`, więc tożsamości, odciski i skróty treści szczegółu się nie zmieniają; IBAN i BIC kontrahenta nie wchodzą do modelu (od H2-W1, §35, rachunek kontrahenta wchodzi tylko w pamięci, dla fasady odczytu; BIC nadal nie). `BankPositions::description()` składa opis pozycji (wpis: `combine()` szczegółów; szczegół: własny).
- **Bez numeru rachunku na ekranie i w logach (UZG-63):** identyfikatory wyciągów w wyniku `ReconcileService` maskowane regułą `StatementRegister::mask()` numerami rachunku każdego wyciągu z plików i rachunku Dolibarra (dotąd wynik niósł `statementId` z pliku bez maskowania — znalezisko, §31.5); teksty opisu na ekranie dodatkowo maskują każdy poprawny IBAN (suma kontrolna ISO 13616) i numer rachunku Dolibarra. Rachunek na ekranie: numer referencyjny i nazwa Dolibarra, nigdy IBAN.
- **Kwoty:** `Money::toDecimal()` (jednostki minimalne → zapis dziesiętny z wykładnikiem waluty), wyświetlane przez `price()` z walutą.
- **Teksty:** wszystkie z plików językowych; kody odmów, błędów, kontroli, konfliktów, oznaczeń, powodów wykluczenia, typów decyzji i stanów mają klucze w `en_US` i `de_DE` (test kontraktowy wylicza stałe klas).

### 31.2 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2E-1 | Deskryptor: uprawnienie `reconcile` = numer modułu + 1, klasa `bankimport`, domyślnie nienadane; menu do `reconcile.php` z warunkiem uprawnienia; po aktywacji wiersz w `llx_rights_def` i menu | J, I |
| 2E-2 | R2-B4 (c): użytkownik bez uprawnienia `reconcile` dostaje odmowę dostępu przy widoku i przy każdej akcji (z ważnym tokenem); nic nie zapisane. Użytkownik bez administratora z nadanym uprawnieniem widzi wynik | E |
| 2E-3 | R2-B4 (d): rachunek innego podmiotu albo rachunek nie w trybie `reconcile` podany wprost: komunikat odmowy, brak danych wyniku, akcje nic nie zapisują | E |
| 2E-4 | CSRF: każda akcja bez tokenu albo ze złym tokenem nic nie zapisuje (tabele modułu, archiwum) | E |
| 2E-5 | UZG-64: na fikcyjnym miesiącu ekran pokazuje kontrole, pary, grupę niejednoznaczną, konflikty, braki po obu stronach, pozycje w drodze, paczki i mostek z kwotami; opis pozycji (nazwa i tekst kontrahenta); brak nieprzetłumaczonych kluczy na stronie | E |
| 2E-6 | Decyzje przez HTTP: przyjęcie pary, przyjęcie wszystkich jednoznacznych, odrzucenie, para i grupa ręczna, wyjaśnienie z notatką, cofnięcie; odmowa rejestru (np. nieaktualna propozycja, brak notatki) pokazana komunikatem z pliku językowego i nic nie zapisuje | E |
| 2E-7 | W-7: plan importu bez zmian na wszystkich fiksturach XML (wzorzec z `9f80c3f`); `EntryText` sam; teksty modelu kanonicznego poza `toArray()`, `json_encode` i zrzutem obiektu; tożsamości i skróty szczegółów bez zmian | J |
| 2E-8 | UZG-63 dla ekranu: IBAN rachunku (także w identyfikatorze wyciągu i w tekście płatności) i IBAN kontrahenta nie występują na stronie ani w logu debug po wczytaniu, widoku i decyzji; wynik `ReconcileService` bez numeru rachunku | J, E |
| 2E-9 | Wczytanie pliku przez ekran: plik zarchiwizowany i zarejestrowany; plik innego rachunku albo nie-camt odrzucony komunikatem; ponowne wczytanie bez nowych wierszy z informacją | E |
| 2E-10 | D2C-o: przy nagłówkach innego przepisu odcisku ekran pokazuje odmowę i przycisk przebudowy; przebudowa z tokenem przywraca wynik | E |
| 2E-11 | R2-B1 dla ekranu: `FinancialSnapshot` bez zmian po pełnym przebiegu HTTP; `WritePathChokePointTest`: `reconcile.php` bez zapisów rdzenia i bez zapytań SQL | E, K |
| 2E-12 | Aktualizacja z `v0.0.18` i `9f80c3f`: po wyłączeniu i włączeniu modułu uprawnienie i menu istnieją, dane bez zmian; `ChangeLog.md` „Niewydane”, `PERMISSIONS.md`, `INSTALL.md`; wersja bez zmian | I, przegląd |

### 31.3 Decyzje sesji [do potwierdzenia]

- **D2E-a** Uprawnienie `reconcile` domyślnie nienadane (fail-closed); administrator nadaje je w uprawnieniach użytkowników. Odrzucona alternatywa: nadane domyślnie jak `import`.
- **D2E-b** Jedno uprawnienie na odczyt wyniku i decyzje (§4.3). Odrzucona alternatywa: osobne „czytaj” i „decyduj” (nikt jeszcze nie potrzebuje).
- **D2E-c** Zakres przeliczenia na ekranie: domyślnie wszystkie dowody rachunku, zawężany polami wyboru. Odrzucona alternatywa: tylko ostatni plik (pozycje w drodze i nakładające się eksporty wymagają sąsiednich wyciągów). **Zmienione 2026-12-25:** domyślnie ostatnie 12 miesięcy z sąsiednimi wyciągami (§39.5).
- **D2E-d** Akcje przez POST z przekierowaniem na widok (odświeżenie nie powtarza decyzji). Odrzucona alternatywa: wynik akcji w tej samej odpowiedzi.
- **D2E-e** „Przyjmij wszystkie jednoznaczne” zapisuje każdą parę osobnym `record(accept)` (każda z własnym przeliczeniem i kontrolą R9); liczby przyjętych i odrzuconych w komunikacie. Odrzucona alternatywa: jedna zbiorcza decyzja (nowy typ, zmiana schematu).
- **D2E-f** Opis pozycji tylko w pamięci, z pliku z archiwum przy każdym widoku; IBAN i BIC kontrahenta nie wchodzą do modelu (od H2-W1, §35, rachunek kontrahenta wchodzi tylko w pamięci, dla fasady odczytu; BIC nadal nie). Każdy poprawny IBAN w tekście jest maskowany na ekranie. Odrzucona alternatywa: tekst bez maskowania (IBAN w tytule płatności bywa wpisany przez płatnika).
- **D2E-g** Rachunek poza zasięgiem (inny podmiot, inny tryb) daje komunikat odmowy na stronie, a nie `accessforbidden()`; brak uprawnienia daje `accessforbidden()`. Powód: komunikat mówi, co zrobić (tryb wybiera administrator).
- **D2E-h** Reguły parowania nadal tylko jako stałe (D2B-f); ekran pokazuje reguły użyte w przeliczeniu. Pola na stronie ustawień poza 2E.
- **D2E-i** (G2E-2) „Przyjmij wszystkie” przyjmuje najwyżej `ReconcileScreen::ACCEPT_ALL_LIMIT` (50) par na żądanie i prosi o powtórzenie dla reszty: każda para to osobne przeliczenie. **Sprostowanie 2026-12-25 (WY-2):** sam limit par nie ograniczał czasu żądania, bo czas pary rośnie z zakresem; ogranicza go dopiero budżet czasu z §39.3. Odrzucona alternatywa: wiele par w jednym przeliczeniu rejestru (zmiana `DecisionRegister`, do rozważenia, gdy limit będzie uciążliwy).
- **D2E-j** (G2E-7) Wysyłka pliku na ekranie sprawdza sama błąd wysyłki, `is_uploaded_file()` i limit `BankImport::MAX_FILE_SIZE` (jedna wartość limitu); `BankImport::validateFile()` importu zostaje bez zmian (zwraca teksty bez pliku językowego i sprawdza typy CSV; jego przebudowa zmienia ścieżkę importu, P7/E21).
- **D2E-k** Maskowanie IBAN w tekście tylko dla zapisu wielkimi literami w całości albo grupami oddzielonymi pojedynczą spacją; IBAN małymi literami albo sklejony z literami przed nim nie jest rozpoznawany (rzadkie; tekst płacącego).

### 31.4 Krok 1: opis pozycji (W-7), kwoty i maskowanie (J)

- Wzorzec planu importu `tests/fixtures/entry-text/golden-plan-before-2e.json` wygenerowany z niezmienionego kodu `9f80c3f` (ponownie 2026-12-25 po wymianie fikstur `camt053_fees_eur.xml` i `camt053_quarter_chf.xml`, tym samym kodem; 102 plany: 8 fikstur XML, każdy wpis z podziałem opłat i bez; nowa fikstura `entry-text/camt053_texts.xml` z wariantami: `InitgPty`, `BIC` zamiast `BICFI`, `AddtlTxInf`, dwa bloki `NtryDtls`, `Dbtr` i `Cdtr` naraz przy obciążeniu, `AddtlNtryInf`, tytuł ponad 255 znaków). `EntryTextImportInvarianceTest` przechodzi przed zmianą i po niej (test charakteryzujący).
- `EntryText::ofDetail()`, `combine()` (odczyt przeniesiony z `EntryPlan::planXmlEntry()` razem z `xmlText()`), `maskIbans()` (każdy poprawny IBAN: kraj z rejestru ISO 13616, długość kraju, suma kontrolna; referencja RF o tej samej sumie kontrolnej zostaje); `StatementRegister::MASK` = `EntryText::MASK`.
- `CanonicalDetail::$counterpartyName`, `$remittanceText`, `CanonicalEntry::$additionalInfo` tylko w pamięci (poza `toArray()`, `__debugInfo()` obu klas); `CamtParser` czyta je przez `EntryText::ofDetail()`; `BankPositions::description()`.
- `Money::toDecimal()`.
- **Znalezisko (UZG-63):** wynik `ReconcileService` niósł identyfikator wyciągu z pliku bez maskowania (`statements[].statementId`, `stmt` kontroli, rekordy ciągłości, raport dopięcia camt.054); gdy bank wpisuje IBAN w `Stmt/Id`, numer rachunku trafiłby na ekran. Poprawione: pola identyfikatorów maskowane numerami rachunku Dolibarra i każdego wyciągu z plików (`ReconcileService::ID_FIELDS`). Wejście silnika bez zmian (porządek wyciągów i tożsamości nie zależą od maskowania).
- Dowód Red (przed kodem): `vendor/bin/phpunit --filter 'EntryTextTest|…'` — `Failed opening required …/core/class/EntryText.php`; bez tego pliku `--filter 'EntryDescriptionTest|test_2e5_to_decimal|EntryTextImportInvariance'` Tests: 16, Errors: 13, Failures: 2 (`Undefined property counterpartyName`, `Call to undefined method …BankPositions::description()`, `…Money::toDecimal()` ×10; porażki: identyfikator `CH4299999000000000001-2026-01` w wyniku przeliczenia, wyjątek zakresu). Po kodzie: `vendor/bin/phpunit` 694 zielone, 9 pomijanych; `tests/harness/run-integration.sh` 81 zielonych.

### 31.5 Krok 2: uprawnienie, menu, ekran, teksty (I, E, K)

- Deskryptor: uprawnienie `reconcile` (numer modułu + 1, domyślnie nienadane, opis `Permission104002`), menu lewe „Uzgadnianie wyciągów” z warunkiem `hasRight('bankimport', 'reconcile')`.
- `ReconcileScreen` (wspólne z testami: uprawnienie, strona, przedrostki kluczy językowych, `displayText()` = `StatementRegister::mask()` numerami rachunku Dolibarra + `EntryText::maskIbans()`), `DolibarrLedger::labels()` (etykiety linii tylko tego rachunku), `EvidenceRegistry::loaded()` (pliki rachunku z wyciągami, identyfikatory zamaskowane jak w nagłówkach).
- `reconcile.php` według §31.1: sprawdzenie uprawnienia przed wszystkim, `CSRFCHECK_WITH_TOKEN`, akcje tylko POST z przekierowaniem, bez własnego SQL.
- Teksty: 194 klucze w `en_US` i tyle samo w `de_DE` (sekcje, komunikaty, wszystkie kody).
- Testy: `ReconcilePageTest` (10, HTTP przez `HttpSession`), `HttpDebugLog` (log debug żądań WWW: moduł syslog włączany w bazie na czas przebiegu), `ReconcileTextsTest` (K: kody wyliczane ze stałych klas, także prywatnych, klucze strony i deskryptora, te same klucze w obu językach), `WritePathChokePointTest::test_2e11_*` (K), `CamtFixtureBuilder` z nazwą i IBAN kontrahenta oraz `AddtlNtryInf`.
- Dowód Red: `tests/harness/run-integration.sh --filter ReconcilePageTest` przed klasą: `Failed opening required …/core/class/ReconcileScreen.php`; z samą klasą stałych, przed stroną i deskryptorem: Tests: 10, Failures: 10 (brak uprawnienia i menu w deskryptorze, strona nie istnieje: brak odmowy, sekcji, komunikatów; log bez żądań strony).
- Mutacje po zazielenieniu (każda wyłapana, cofnięta z kopii): brak kontroli uprawnienia (2E-2), brak `CSRFCHECK_WITH_TOKEN` (2E-4 — pierwsza wersja testu ją przepuściła, bo harness ma `MAIN_SECURITY_CSRF_WITH_TOKEN` > 0; test ustawia teraz na czas przebiegu 0), `displayText()` bez maskowania (2E-8; przeżyła raz przez opcache serwera WWW, `revalidate_freq = 2` — mutacje HTTP sprawdzane z odczekaniem), zapytanie SQL w stronie (2E-11), brak klucza w `de_DE` i w `en_US` (`ReconcileTextsTest`).
- Znalezisko: przy złym tokenie Dolibarr nie odmawia 403, tylko usuwa dane POST i pokazuje ostrzeżenie o wygasłym tokenie; akcja się nie wykonuje (test sprawdza oba warianty i brak zapisu).
- Wynik: `vendor/bin/phpunit` 698 zielonych, 9 pomijanych; `tests/harness/run-integration.sh` 91 zielonych (81 + 10), deprecacje tylko znane (§23.5, §27.8); `php -l` na `php:8.0-cli` czysto.

### 31.6 Krok 3: aktualizacja z wcześniejszego drzewa (I) i bramka 1

- `UpgradeTest` (krok 2E): przed wyłączeniem i włączeniem modułu nie ma ani uprawnienia `reconcile`, ani menu ekranu; po nim jest jedno i drugie, a administrator (uprawnienie nadane przy aktywacji, `insert_permissions` z odnowieniem uprawnień administratorów) otwiera ekran rachunku z wczytanym plikiem; `FinancialSnapshot` bez zmian.
- Wynik: `tests/harness/upgrade.sh v0.0.18` zielony (46 asercji), `tests/harness/upgrade.sh 9f80c3f` zielony (40 asercji). Red: test po kodzie, sprawdzony mutacją — deskryptor bez wpisu menu ekranu daje `2E: right and menu after reactivation` (cofnięta z kopii).
- Bramka 1 (sesja; od repozytorium na zewnątrz): ścieżka importu zmieniona tylko wydzieleniem `EntryText` (wzorzec planu na 128 planach — brak podwójnych linii i zmian klucza importu z konstrukcji), parser bez nowego ładowania XML (teksty z już wczytanego drzewa, `LIBXML_NONET` bez zmian), rachunek, waluta i podmiot przez `DolibarrLedger::open()` w każdym wywołaniu rejestrów, uprawnienie przed jakąkolwiek akcją, token przez `CSRFCHECK_WITH_TOKEN` (z mutacją), brak SQL w stronie, każdy tekst z pliku na ekranie przez `dol_escape_htmltag()` i maskowanie, brak IBAN w logu debug żądań (test). Znalezisko poprawione z Red: odznaczenie wszystkich plików liczyło po cichu wszystkie pliki (`test_2e5_an_empty_file_selection_computes_nothing`: przed poprawką `Failures: 1`). Bez wysokich i średnich.
- Kontrole: `vendor/bin/phpunit` 698 zielonych, 9 pomijanych; `tests/harness/run-integration.sh` 92 zielone (deprecacje tylko znane); `php -l` na `php:8.0-cli` czysto; `bash -n` skryptów harnessu czysto.

### 31.7 Bramka 2

Jeden recenzent Opus, tylko odczyt, `git diff 9f80c3f..HEAD` (po kroku 3): 0 wysokich, 2 średnie.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2E-1 | średnia | `trim($opis, ' ·')` z wielobajtowym `·` obcinał bajty 0xC2/0xB7: tekst zaczynający się od `«`, `£`, `°` albo kończący `з`, `÷` stawał się niepoprawnym UTF-8 | poprawione z Red (`ReconcileScreenTest`: `Call to undefined method …describe()`; stary wzór daje `�Miete» Mai`): `ReconcileScreen::describe()` z `DESCRIPTION_SEPARATOR` |
| G2E-2 | średnia | „przyjmij wszystkie” robi pełne przeliczenie na parę; setki propozycji mogą przekroczyć czas żądania | poprawione: limit `ACCEPT_ALL_LIMIT` z komunikatem o powtórzeniu (D2E-i); niewystarczające przy latach plików, domknięte budżetem czasu w §39.3 |
| G2E-3 | niska | „przyjmij wszystkie” gubił liczbę unieważnionych decyzji | poprawione: ten sam komunikat co przy decyzji |
| G2E-4 | niska | lista kontroli kwotowych wpisana na ekranie z dala od nazw kontroli | poprawione: `StatementChecks::AMOUNT_CHECKS` obok `BLOCKING_CHECKS` |
| G2E-5 | niska | `EntryText::CREDIT` i długość początku IBAN powielone | poprawione: `CanonicalEntry::CREDIT` = `EntryText::CREDIT`, `StatementRegister` używa `EntryText::IBAN_HEAD_LENGTH` |
| G2E-6 | niska | `labels()` powielał warunek `fk_account`/`rowid IN` z `linesById()` | poprawione: `accountCondition()`, `idCondition()`; drugie zapytanie o etykiety zostaje (projekcja tylko dla ekranu) |
| G2E-7 | niska | kontrole wysyłki obok `validateFile()`; błąd wysyłki ponad `upload_max_filesize` dawał „wybierz plik” | błąd wysyłki obsłużony (za duży plik = komunikat limitu); wspólna walidacja z importem odłożona (D2E-j) |
| G2E-8 | niska | martwy `KEY_REASON` i dwa klucze językowe | poprawione: usunięte |
| G2E-9 | niska | odsyłacz do karty linii zbudowany dwa razy ze ścieżką wpisaną | poprawione: `$lineLink`, `ReconcileScreen::LINE_CARD` |
| G2E-10 | niska | daty z bazy bez formatowania, kanał bez tłumaczenia | poprawione: `dol_print_date($db->jdate(…), 'dayhour')`, `KEY_CHANNEL` (w `ReconcileTextsTest`) |
| G2E-11 | niska | etykiety linii rdzenia w postaci `(Klucz)` bez tłumaczenia | poprawione jak w ekranach banku rdzenia |
| G2E-12 | niska | `ref` kontroli (referencja z pliku) bez maskowania | poprawione: przez `displayText()` |
| G2E-13 | niska | opis `BankPositions::description()` twierdził „jak etykieta importu” | poprawione: opis świadomej różnicy (wszystkie bloki, kierunek szczegółu) |
| G2E-14 | niska | numer uprawnienia `numero + $r` | poprawione: `numero + 1` |
| G2E-15 | niska | klucz `differenceMinor` wpisany na ekranie | poprawione: `ReconciliationBridge::DIFFERENCE` |
| G2E-16 | info | ścieżka strony w kilku miejscach | poprawione: `PAGE` z `PAGE_PATH`, `ReconcilePage::PATH` = `ReconcileScreen::PAGE`; deskryptor zostaje literalny (nie ładuje klas, test porównuje) |
| G2E-17 | info | wydajność widoku: `accounts()` N+1, ok. sześć `DolibarrLedger::open()` na żądanie, pełna historia dla notatek | zostawione: kilka rachunków i odczyty po kluczu; do uproszczenia, gdy pomiar pokaże potrzebę |
| G2E-18 | info | błąd odczytu listy rachunków bez komunikatu | poprawione |
| G2E-19 | info | koniec odczytu logu powielony w dwóch fiksturach | poprawione: `HttpDebugLog::take()` |
| G2E-20 | info | maskowanie powtarzane dla każdego wyciągu tego samego rachunku | poprawione: numery bez powtórzeń |

### 31.8 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2E-1 | `ReconcilePageTest::test_2e1_*` (deskryptor i wiersze `llx_rights_def`, `llx_menu`), `ReconcileTextsTest` (opis uprawnienia) | zielone |
| 2E-2 | `test_2e2_user_without_the_right_*` (widok i 5 akcji z ważnym tokenem: `accessforbidden()`, nie token; sumy kontrolne rejestrów bez zmian), `test_2e2_user_with_the_right_*`; mutacja bez kontroli uprawnienia wyłapana | zielone |
| 2E-3 | `test_2e3_*` (rachunek innego podmiotu: `account_unavailable`, tryb `import`: `not_reconcile_mode`; bez wyniku; wczytanie, decyzja, przebudowa nic nie zapisują) | zielone |
| 2E-4 | `test_2e4_*` (bez tokenu i ze złym tokenem, instancja z `MAIN_SECURITY_CSRF_WITH_TOKEN = 0`); mutacja bez `CSRFCHECK_WITH_TOKEN` wyłapana | zielone |
| 2E-5, UZG-64 | `test_2e5_the_result_shows_every_section` (12 sekcji, opisy, kwoty `price()`, paczki, mostek, stan; brak surowego klucza), `test_2e5_an_empty_file_selection_*`, `ReconcileTextsTest` (K), `MoneyTest::test_2e5_*`, `ReconcileScreenTest` | zielone |
| 2E-6 | `test_2e6_decisions_over_http` (przyjęcie, odmowa notatki, odmowa walidatora z kodem, wyjaśnienie, odrzucenie w grupie, przyjęcie wszystkich, cofnięcie; `FinancialSnapshot` bez zmian) | zielone |
| 2E-7, W-7 | `EntryTextImportInvarianceTest` (128 planów = wzorzec z `9f80c3f`), `EntryTextTest`, `EntryDescriptionTest` | zielone |
| 2E-8, UZG-63 | `test_2e8_*` (strony i log debug żądań WWW bez IBAN rachunku i kontrahenta w zapisie zwartym, grupami i BBAN), `EntryDescriptionTest::test_2e8_*` (wynik przeliczenia), `EntryTextTest::test_2e8_*`; mutacja bez maskowania wyłapana | zielone |
| 2E-9 | `test_2e9_*` (wczytanie, kanał `upload`, domyślny zakres, ponowne wczytanie, plik innego rachunku, plik nie-camt; odmowy bez zapisu) | zielone |
| 2E-10, D2C-o | `test_2e10_*` | zielone |
| 2E-11 | `WritePathChokePointTest::test_2e11_*` (K; mutacja zapytania wyłapana), `test_2e6_*` (`FinancialSnapshot`) | zielone |
| 2E-12 | `UpgradeTest` przez `upgrade.sh v0.0.18` i `upgrade.sh 9f80c3f`; `ChangeLog.md`, `PERMISSIONS.md`, `INSTALL.md`; wersja 0.0.18 bez zmian | zielone, przegląd |

### 31.9 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 705 zielonych, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 92 zielone, deprecacje tylko znane (§23.5, §27.8); `tests/harness/upgrade.sh v0.0.18` (46 asercji) i `upgrade.sh 9f80c3f` (40) zielone; `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto; `bash -n` skryptów harnessu czysto. Nieuruchomione: PostgreSQL (brak w harnessie), zestaw `ebics/` (bez zmian; CI), przeglądarka (ekran nie zależy od JavaScriptu, W-8), formater i analiza statyczna (brak w `composer.json`), shellcheck. Wersja 0.0.18 bez zmian.

### 31.10 Następny krok

2F (odsyłacz do natywnego uzgodnienia, proponowany numer wyciągu, „potwierdzone natywnie”, §10, UZG-65…67) w nowej sesji, poziom `standard`. Do decyzji właściciela: D2E-a…k.

## 32. Przyrost 2F: odsyłacz do natywnego uzgodnienia (2026-12-19, tryb max, `standard`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-8 przyjęte 2026-12-19, §25.7). Zakres: §10 pkt 1–6, UZG-65…UZG-67, R2-B4 (e). Poza zakresem: hook na natywnym ekranie (§10 pkt 7), 2G, D6-3, pola na stronie ustawień. Rdzeń Dolibarra bez zmian; moduł nie zapisuje `rappro` ani `num_releve` (§10 pkt 2). Bez schematu, bez podbicia wersji (0.0.18), bez nowych zależności. Gałąź `claude/d3cz2-2f`.

### 32.1 Zachowanie rdzenia 24.0.4 (przeczytane w obrazie harnessu, sprawdzane testami E)

- `compta/bank/bankentries_list.php` z `action=reconcile` (GET bez tokenu, `main.inc.php:391`) i uprawnieniem `banque`/`consolidate` pokazuje pole numeru wyciągu i przyciski „Uzgodnij” / „Zapisz tylko wyciąg”; bez tego uprawnienia tylko listę.
- Pole wyboru linii ma nazwę `rowid[<id>]` i jest zaznaczone, gdy identyfikator jest wśród wartości parametru `rowid` (`:1492`, `:1928`); `rowid[]=…` z odsyłacza wystarcza.
- Pole numeru: bez `NW_RECEIPTNUMBERFORMAT` `pattern="[0-9]+"` i wartość początkowa `GETPOSTINT('num_releve')` (zero wiodące ginie); z nim dowolny tekst z `GETPOST('num_releve')` (`:973-989`). Kolumna `num_releve` ma 50 znaków.
- Filtry: `search_account`, `search_conciliated`, daty operacji `search_start_dt{day,month,year}` / `search_end_dt…` (warunki `dateo >=` / `<=` włącznie, `:618-623`), `limit` (liczba wierszy strony).
- Zapis: `confirm_reconcile` → `AccountLine::update_conciliation()` dla każdej wartości `rowid`, z regułą `BANK_STATEMENT_REGEX_RULE` sprawdzaną jako `preg_match('/'.reguła.'/', numer)` (`account.class.php:2618`).

### 32.2 Projekt

- **Czysta klasa `Reconcile\NativeConfirmation`** (bez bazy i HTTP): z wyniku przeliczenia (`ReconcileOutcome`), linii par (`LedgerLine` z `rappro` i `num_releve`, już czytanych przez ekran), linii rachunku w oknie odsyłacza i ustawień liczy:
  - **linie przyjęte** = linie par w stanie `confirmed` (przyjęcie, para i grupa ręczna; `m`), **potwierdzone natywnie** = z nich linie z `rappro = 1` (`n`), **ostrzeżenia** = linie potwierdzone natywnie pod numerem innym niż proponowany (pokazane, nie poprawiane);
  - **proponowany numer wyciągu** z końca okresu przeliczenia według formatu `BANKIMPORT_RECONCILE_STATEMENT_FORMAT` (znaczniki `{yyyy}`, `{yy}`, `{mm}`, `{dd}`, reszta dosłownie; pusty = `{yyyy}{mm}`, §10 pkt 4) albo powód braku propozycji: pusty, dłuższy niż kolumna, bez `NW_RECEIPTNUMBERFORMAT` nie liczba całkowita, która przechodzi przez `(int)` bez zmiany (pole rdzenia przyjmuje tylko cyfry, wartość początkowa przez `GETPOSTINT`: zero wiodące i nadmiar cyfr), zmieniany przez filtr wejścia rdzenia (`GETPOST 'alpha'`: spacje na brzegach, HTML, cudzysłów, `\`, `&`, `..`; G2F-3), niezgodny z `BANK_STATEMENT_REGEX_RULE`, reguła niepoprawna;
  - **odsyłacz** albo powód jego braku: kontrola blokująca któregoś wyciągu lub awiza, plik z błędem parsera, otwarty konflikt, grupa niejednoznaczna (§10 pkt 5), brak linii przyjętych do potwierdzenia. Odsyłacz: `action=reconcile`, `id` i `search_account` rachunku, `search_conciliated=0`, daty od `min(początek okresu, najwcześniejsza linia do zaznaczenia)` do `max(koniec okresu, najpóźniejsza)`, `num_releve` z propozycją (gdy jest), a gdy wierszy listy (linie rachunku bez `rappro` w tym oknie) jest najwyżej `MAX_TICKED_ROWS` (100), także `limit` = liczba wierszy (jedna strona) i `rowid[]` linii do zaznaczenia; powyżej progu tylko filtry, a ekran modułu wypisuje linie do zaznaczenia i ich liczbę (§10 pkt 3). Bez `confirm_reconcile` i bez tokenu.
- **Klej:** `ReconcileScreen::nativeListUrl()` składa adres (`DOL_URL_ROOT` + ścieżka listy rdzenia + `http_build_query`); `reconcile.php` czyta ustawienia (`getDolGlobalString`), linie okna przez istniejące `DolibarrLedger::lines()` (bez nowego SQL) i pokazuje sekcję „Potwierdzenie w Dolibarrze”: stan „potwierdzone natywnie: n z m”, ostrzeżenia, propozycję numeru albo powód, odsyłacz albo powód, przy braku uprawnienia `banque`/`consolidate` informację, że „Uzgodnij” go wymaga. Teksty en/de.

### 32.3 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2F-1 | Proponowany numer: domyślnie `RRRRMM` końca okresu; format z ustawienia; za długi, nie liczba całkowita (bez `NW_RECEIPTNUMBERFORMAT`), niezgodny z `BANK_STATEMENT_REGEX_RULE` albo przy niepoprawnej regule: brak propozycji z nazwanym powodem; zgodny z regułą: propozycja (UZG-67) | J, E |
| 2F-2 | Odsyłacz dostępny tylko bez kontroli blokujących, błędów plików, konfliktów i grup niejednoznacznych, przy co najmniej jednej linii przyjętej bez `rappro`; inaczej powód (§10 pkt 5) | J, E |
| 2F-3 | Parametry odsyłacza: filtry rachunku, nieuzgodnionych i dat okna, `num_releve`, `rowid[]` dokładnie linii przyjętych bez `rappro`, `limit` = wiersze listy; bez `confirm_reconcile` i tokenu; powyżej `MAX_TICKED_ROWS` bez `rowid` i `limit`, z listą linii na ekranie | J, E |
| 2F-4 | UZG-65: otwarcie odsyłacza (GET) pokazuje natywną listę z polem numeru wypełnionym propozycją i zaznaczonymi dokładnie liniami przyjętych par, a `FinancialSnapshot` bez zmian | E |
| 2F-5 | UZG-66, R2-B4 (e): po natywnym „Uzgodnij” (POST do rdzenia z tokenem) `rappro` i `num_releve` ustawione dla zaznaczonych linii, migawka różni się tylko `llx_bank` (suma kontrolna i liczba linii z `rappro = 1` / `num_releve`); ekran modułu pokazuje „potwierdzone natywnie: n z m” wyłącznie z odczytu; linia uzgodniona pod innym numerem: ostrzeżenie | E |
| 2F-6 | Bez zapisu w kleju: `WritePathChokePointTest` (reconcile.php bez SQL i zapisu rdzenia, `NativeConfirmation` czysta); wszystkie teksty z plików językowych en/de (`ReconcileTextsTest`) | K |

### 32.4 Decyzje sesji [do potwierdzenia]

- **D2F-a** Linie do potwierdzenia = linie par w stanie `confirmed` (przyjęcie, para i grupa ręczna); pary tylko proponowane nie trafiają do odsyłacza. Odrzucona alternatywa: także propozycje (użytkownik potwierdzałby w rdzeniu coś, czego nie przyjął w module).
- **D2F-b** Format numeru: znaczniki `{yyyy}`, `{yy}`, `{mm}`, `{dd}` w stałej `BANKIMPORT_RECONCILE_STATEMENT_FORMAT` (bez pola na stronie ustawień, jak D2E-h). Odrzucona alternatywa: format `date()` PHP (litery formatu kolidują z tekstem dosłownym).
- **D2F-c** Numer z końca okresu całego zakresu przeliczenia; zakres kilku miesięcy dostaje jeden numer (ograniczenie v1, G2F-11). Odrzucona alternatywa: brak propozycji dla zakresu wielu wyciągów (częsty zakres: wyciągi dzienne jednego miesiąca).
- **D2F-d** Okno dat odsyłacza = okres przeliczenia poszerzony do najwcześniejszej i najpóźniejszej linii do zaznaczenia (linia pary może wypaść poza okres o okno dat R6). Odrzucona alternatywa: sam okres (linia po końcu okresu nie byłaby widoczna).
- **D2F-e** Próg `MAX_TICKED_ROWS` = 100 wierszy listy: do progu odsyłacz ustawia `limit` = liczba wierszy (jedna strona) i `rowid[]`; powyżej tylko filtry, a ekran wypisuje linie do zaznaczenia. Odrzucona alternatywa: próg liczony od linii do zaznaczenia (nie chroni przed stronicowaniem listy).
- **D2F-f** Odsyłacz także bez propozycji numeru (pole zostaje do wpisania); brak odsyłacza przy błędzie pliku zakresu (oprócz kontroli blokujących, konfliktów i grup niejednoznacznych, §10 pkt 5). Odrzucona alternatywa: błąd pliku tylko jako ostrzeżenie (przeliczenie bez tego pliku jest niepełne).
- **D2F-g** Ostrzeżenie o innym numerze tylko, gdy linia ma numer, a propozycja istnieje; linia uzgodniona bez numeru liczy się jako potwierdzona bez ostrzeżenia (G2F-2).
- **D2F-h** Przy błędzie odczytu linii (komunikat wyżej) sekcja potwierdzenia nie jest pokazywana (G2F-4).

### 32.5 Dowody Red i kontrole

- J: `vendor/bin/phpunit --filter NativeConfirmationTest` przed klasą: Tests: 18, Errors: 18 (`Class "BankImport\Reconcile\NativeConfirmation" not found`). Kontrakt czystości wyłapał `gmdate()` w pierwszej wersji klasy (zastąpione `CalendarDate::parts()`). Bramka 1: liczba ponad `PHP_INT_MAX` przeszłaby jako numer całkowity (Red: `Failures: 1`, poprawka: przejście przez `(int)` bez zmiany). Bramka 2: Red dla G2F-2 i G2F-3 (`Undefined constant …NUMBER_ALTERED`, porażka ostrzeżenia bez numeru); grupa ręczna (G2F-9) zielona od razu — test przypina zachowanie.
- E: `tests/harness/run-integration.sh --filter NativeConfirmationPageTest` na stronie bez sekcji 2F (kod strony z `HEAD`, reszta bieżąca): Tests: 7, Failures: 5, Errors: 2 (brak odsyłacza, stanu i powodów). Po kodzie zielone.
- Mutacje (każda wyłapana, cofnięta z kopii): reguła numeru pominięta, `rappro` pominięte, brak kontroli grup niejednoznacznych, `limit` liczący linie uzgodnione, zero wiodące przyjęte, okno bez poszerzenia (J); odsyłacz bez `rowid` (E, 2F-4); ostrzeżenie bez ucieczki HTML (E, G2F-8).
- Wynik: `vendor/bin/phpunit` (PHP 8.3) 727 zielonych, 9 pomijanych; `tests/harness/run-integration.sh` (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 101 zielonych (92 + 9), deprecacje tylko znane (§23.5, §27.8); `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto. Nieuruchomione: `upgrade.sh` (deskryptor, SQL, uprawnienia i hooki bez zmian), PostgreSQL, zestaw `ebics/` (bez zmian; CI), przeglądarka (odsyłacz to zwykły adres GET, W-8), formater i analiza statyczna (brak w `composer.json`).

### 32.6 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2F-1, UZG-67 | `NativeConfirmationTest::test_2f1_*`, `test_g2f3_*`; `NativeConfirmationPageTest::test_2f1_uzg67_*` (reguła na instancji: brak propozycji z powodem, pole puste; reguła spełniona: propozycja), `test_2f1_free_number_*` (format tekstowy trafia do pola rdzenia; bez wolnych numerów powód) | zielone |
| 2F-2 | `test_2f2_*` (J: propozycje, grupa niejednoznaczna, kontrola blokująca, błąd pliku, konflikt; E: brak linii przyjętych, grupa niejednoznaczna, użytkownik bez `banque`/`consolidate`) | zielone |
| 2F-3 | `test_2f3_*` (J), `ReconcileScreenTest::test_2f3_*`, `test_g2f1_above_the_row_limit_*` (E: filtry bez `rowid` i `limit`, lista linii na ekranie) | zielone |
| 2F-4, UZG-65 | `test_2f4_*` (E: pole numeru = propozycja, zaznaczone dokładnie L1 i L2, L3 nie; `FinancialSnapshot` bez zmian; flagi 0) | zielone |
| 2F-5, UZG-66, R2-B4 (e) | `test_2f5_native_reconcile_*` (E: „Uzgodnij” rdzenia ustawia `rappro` i `num_releve` dla zaznaczonych, migawka różni się tylko wierszami `bank`, `bank[rappro=1]`, `bank[num_releve]`, bez zmian liczby linii, kwot, `rowid` i sald; ekran „2 z 2”, brak odsyłacza), `test_2f5_line_reconciled_under_another_number_*`, `test_g2f8_*` (numer z HTML jako tekst) | zielone |
| 2F-6 | `WritePathChokePointTest` (reconcile.php bez SQL i zapisu rdzenia), `ReconcilePurityContractTest` (`NativeConfirmation` czysta), `ReconcileTextsTest` (kody `NUMBER_`/`LINK_` w en i de) | zielone |

### 32.7 Bramki

Bramka 1 (sesja, od repozytorium na zewnątrz): moduł niczego nie zapisuje (czysta klasa, `DolibarrLedger::lines()` tylko do odczytu, odsyłacz bez `confirm_reconcile` i tokenu; zapis rdzenia tylko z `confirm_reconcile`/`confirm_savestatement`, `bankentries_list.php:255`), rachunek i podmiot przez `DolibarrLedger::open()`, warunki odsyłacza zgodne z SQL listy rdzenia (`dateo` włącznie, `fk_account`, `rappro`), każdy tekst z pliku językowego, numer wpisany w Dolibarrze kodowany raz poza `trans()` (który koduje argumenty ponownie), adres przez `dol_escape_htmltag()`. Znaleziska poprawione: przepełnienie `GETPOSTINT` przy długim numerze cyfr (z Red), podwójne kodowanie numeru w ostrzeżeniu. Bez wysokich i średnich.

Bramka 2: jeden recenzent Opus, tylko odczyt, niezatwierdzony diff: 0 wysokich, 1 średnie.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2F-1 | średnia | gałąź powyżej progu wierszy (lista linii na ekranie, odsyłacz bez `rowid`) bez testu ekranu | poprawione: `test_g2f1_above_the_row_limit_*` (E) |
| G2F-2 | niska | linia z `rappro = 1` bez numeru dawała ostrzeżenie z pustym numerem | poprawione z Red (D2F-g) |
| G2F-3 | niska | przy wolnych numerach filtr wejścia rdzenia zmieniłby numer (spacje, HTML, cudzysłów…) i po potwierdzeniu powstałoby ostrzeżenie | poprawione z Red: `NUMBER_ALTERED`, `ALTERED_BY_CORE_FILTER` |
| G2F-4 | niska | błąd odczytu linii dawał „0 z m” i „nic do potwierdzenia” jak fakt | poprawione: sekcja ukryta (D2F-h) |
| G2F-5 | niska | „50 znaków” w tekstach obok stałej | poprawione: `%s` z `MAX_NUMBER_LENGTH` |
| G2F-6 | niska | trzecia kopia ustawiania i przywracania stałych w testach | poprawione: `HarnessFixtures::withConstants()` (także `HttpDebugLog`); `ReconcileLedgerTest` zostaje przy `tearDown()` (inny wzorzec) |
| G2F-7 | niska | pętla odczytu ustawień powielona z `DolibarrLedger::run()` | poprawione: `DolibarrLedger::settings()` |
| G2F-8 | niska | oczekiwany tekst ostrzeżenia budowany inaczej niż na stronie; brak testu HTML w numerze | poprawione: `transnoentitiesnoconv`, `test_g2f8_*` (mutacja wyłapana) |
| G2F-9 | niska | grupa ręczna nietestowana; błąd pliku, kontrola blokująca i konflikt tylko J | poprawione dla grupy ręcznej (J); pozostałe zostają na J (te same dane wejścia, ekran pokazuje tylko kod powodu, testowany w E dla grupy niejednoznacznej) |
| G2F-10 | info | dodatkowy odczyt linii okna przy każdym widoku z odsyłaczem | zostawione: bez nowego SQL; `COUNT`, gdy pomiar pokaże potrzebę |
| G2F-11 | info | jeden numer dla zakresu wielu okresów | zostawione jako ograniczenie v1 (D2F-c) |
| G2F-12 | info | przedrostki `NUMBER_`/`LINK_` obejmowały stałe liczbowe | poprawione: `MAX_NUMBER_LENGTH`, `MAX_TICKED_ROWS` |

### 32.8 Następny krok

2G (odbiór D4 na harnessie: R2-B1…R2-B4 w pełnym przebiegu, UZG-63) w nowej sesji, poziom `deep`. Do decyzji właściciela: D2F-a…h. Hook na natywnym ekranie (§10 pkt 7) poza v1.


## 33. Przyrost 2G: odbiór D4 na harnessie (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki** (sesja zadaniowa linii BankImport, polecenie sesji głównej; W-0…W-10 przyjęte 2026-12-19, §25.7). Zamyka D3 część 2 w zakresie „teraz” (D2G-f). Zakres: R2-B1…R2-B4 (§15) w całości na jednorazowym Dolibarrze 24.0.4 z danymi fikcyjnymi, UZG-63 po pełnym przebiegu, UZG-69 część I. Elementy, których nie da się dowieść bez silnych identyfikatorów linii (E13, K1) albo bez danych rzeczywistych (N1, kopia S2), są wypisane w §33.4 jako „po E13” / „po N1”, z powodem; nie są zielone. Poza zakresem: D6-3, E13, podbicie wersji (0.0.18), nowe zależności. Gałąź `claude/d3cz2-2g`.

### 33.1 Projekt

- **Jeden przebieg przez HTTP, jak człowiek** (`ReconcileAcceptanceTest`, W-8): administrator ustawia tryb rachunku na stronie ustawień (`unset → reconcile`, nie szwem testu), wczytuje camt.053 i camt.054 ekranem, ogląda wynik, podejmuje decyzje (przyjęcie, para ręczna, odrzucenie w grupie niejednoznacznej, wyjaśnienie, przyjęcie wszystkich, cofnięcie), wczytuje ten sam plik ponownie, otwiera odsyłacz do natywnej listy bez naciskania „Uzgodnij”, a na końcu potwierdza natywnie. Dane Dolibarra (rachunek, linie) zakłada fikstura API przed migawką „przed”: to stan zastany, nie działanie modułu.
- **Migawki szersze niż `FinancialSnapshot`:** R2-B1 mówi „zmieniły się wyłącznie tabele `llx_bankimport_*` i katalog dokumentów modułu”, więc obok migawki finansowej test porównuje sumę kontrolną **każdej** tabeli bazy (lista z `SHOW TABLES`, nie wypisana ręcznie) i drzewo katalogu dokumentów Dolibarra (ścieżka, rozmiar, SHA-256). Dozwolona różnica: tabele z przedrostkiem `bankimport_` i pliki pod `bankimport/`; każdy inny wyjątek musi być nazwany w teście z powodem (np. zapis sesji logowania rdzenia) i wypisany w §33.3.
- **R2-B4 (e) w tym samym przebiegu:** po natywnym „Uzgodnij” różnica migawki finansowej to tylko wiersze `bank`, `bank[rappro=1]`, `bank[num_releve]` (jak 2F-5), a ekran modułu pokazuje „potwierdzone natywnie: n z m”.
- **R2-B2:** linia dodana przez człowieka natywnym ekranem „płatność różna” rdzenia (`compta/bank/various_payment/card.php`, domyślny sposób ręcznego dodania linii w 24.0.4; stary formularz listy wymaga `BANK_USE_OLD_VARIOUS_PAYMENT`). Migawka przed i po dodaniu pokazuje zapis rdzenia (linia, `payment_various`, `bank_url`); od tej chwili przeliczenie, drugi eksport i decyzje nie zmieniają już niczego poza `bankimport_*`.
- **UZG-63:** ten sam pełny przebieg (wspólna metoda testu, bez kopii kroków) pod przechwyceniem logu debug żądań WWW (`HttpDebugLog`), z losowym fikcyjnym IBAN rachunku i kontrahenta w każdym uruchomieniu; przeszukiwane: wszystkie tabele `llx_bankimport_*` (lista z bazy), notatki linii rachunku (`llx_bank.note`), log debug i każda strona przebiegu, w zapisie zwartym, grupami i samym BBAN. Archiwum dowodu jest oryginałem pliku bajt w bajt (UZG-60) i z założenia zawiera IBAN; jest poza UZG-63 (katalog dokumentów modułu, nie tabela, log ani notatka).
- **R2-B3:** przez ekran: (a) dwie linie tej samej kwoty i jeden wpis — grupa niejednoznaczna, brak pary, nic nie wybrane; para ręczna przez ekran zostawia drugą linię w brakach. (b) nadpłata 120 wobec linii 100 — bez silnych identyfikatorów linii (D2B-g) brak pary, obie strony w brakach (§9.1, wiersz 2), ale **bez** nazwanego konfliktu `strong_id_attribute_mismatch`, który wymaga RF na linii (po E13). (c) wariant możliwy bez E13: ten sam `AcctSvcrRef` na dwóch pozycjach banku — konflikt `strong_id_duplicate_bank` z atrybutem, obie pozycje otwarte, linie w brakach; wariant „na dwóch liniach” po E13. (d) wspólny `EndToEndId` na wpisie, dwie linie tej samej kwoty — wynik obserwowalny (grupa niejednoznaczna, nie konflikt) na harnessie, ale ścieżka zawężania P13 identyfikatorem linii nie jest tu wykonywana (linie bez identyfikatorów), więc część P13 po E13.
- **R2-B4 (a)–(d)** po pełnym przebiegu na tym samym rachunku (z dowodami i decyzjami w rejestrze): podgląd importu i spreparowany `commit` — odmowa z komunikatem, zero nowych linii; (b)–(d) zostają dowiedzione istniejącymi testami (§33.3), bez kopii.

### 33.2 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| 2G-1 | R2-B1: pełny przebieg z §33.1 przez HTTP; `FinancialSnapshot` bez zmian (wszystkie tabele z §15, podzbiory `rappro = 1` i `num_releve`, salda, największy `rowid`); każda inna tabela bazy bez zmian poza `bankimport_*` i nazwanymi wyjątkami; w katalogu dokumentów zmiany tylko pod `bankimport/` | E |
| 2G-2 | R2-B4 (e) w tym samym przebiegu: natywne „Uzgodnij” zmienia tylko flagi zaznaczonych linii; ekran „potwierdzone natywnie: n z m” | E |
| 2G-3 | R2-B4 (a): po pełnym przebiegu podgląd importu i spreparowany `commit` na rachunku `reconcile` — odmowa z czytelnym komunikatem, zero nowych linii; (b) dla `unset` jak (a) (D4-8 z asercją komunikatu także przy `commit`) | E |
| 2G-4 | R2-B2: brak przed uzupełnieniem; linia dodana natywnym ekranem; przeliczenie tego samego dowodu daje propozycję pary, brak znika; nakładający się eksport z tym samym wpisem nie tworzy drugiej pozycji ani drugiej pary; wcześniejsza decyzja obowiązuje; moduł nie utworzył linii | E |
| 2G-5 | R2-B3 (a), (b) i (d) w części obserwowalnej, (c) w wariancie pozycji banku — jak §33.1; w każdym przypadku brak pary, obie strony widoczne, nic nie usunięte | E |
| 2G-6 | UZG-63 po pełnym przebiegu: brak numeru rachunku i IBAN kontrahenta w tabelach `bankimport_*`, notatkach linii, logu debug i na stronach | E |
| 2G-7 | Macierz odbioru R2-B1…R2-B4 w §33.3 wskazuje test każdego przypadku; elementy „po E13” i „po N1” wypisane z powodem w §33.4 | przegląd |

### 33.3 Macierz odbioru R2-B1…R2-B4 (UZG-69, część I)

| Próba | Przypadek | Test (harness, Dolibarr 24.0.4, MariaDB 11.4) | Wynik |
| --- | --- | --- | --- |
| R2-B1 | pełny przebieg: tryb ustawiony stroną ustawień, camt.053 i camt.054 (szczegóły paczki dopięte z awiza, pary na poziomie szczegółu), wynik, przyjęcie, para ręczna, odrzucenie w grupie, wyjaśnienie, przyjęcie wszystkich, cofnięcie, ponowne wczytanie tego samego pliku, odsyłacz otwarty bez „Uzgodnij”; `FinancialSnapshot` bez zmian; **każda** tabela bazy poza `bankimport_*` bez zmian (bez żadnego wyjątku); w katalogu dokumentów zmiany tylko pod `bankimport/` | `ReconcileAcceptanceTest::test_r2b1_full_run_writes_nothing_outside_the_module` | zielony |
| R2-B2 | brak → linia dodana natywnym ekranem „płatność różna” (rdzeń zapisał `bank`, `bank_url`, `payment_various`) → para proponowana z tym samym dowodem i przyjęta → nakładający się eksport: jedna pozycja, jedna para, brak konfliktu i grup; obie decyzje sprzed eksportu `confirmed` (także ta na wpisie powtórzonym w eksporcie); moduł nie dodał linii; od chwili po dodaniu migawki bez zmian | `…::test_r2b2_line_added_by_hand_is_found_again_and_an_overlapping_export_adds_nothing` | zielony |
| R2-B3 (a) | grupa niejednoznaczna, para ręczna przez ekran, druga linia w brakach; we wszystkich przypadkach (a)–(d) każda linia i każdy wpis są na stronie jako pozycje otwarte do decyzji (pola wyboru formularza), nie tylko w wyniku silnika | `…::test_r2b3_ambiguity_and_conflicts_leave_both_sides_open`; wcześniej rejestr `DecisionRegisterTest::test_r2b3_*` | zielony |
| R2-B3 (b) | nadpłata 120 wobec 100: brak pary, obie strony w brakach; **bez nazwanego konfliktu** (po E13, §33.4) | jak wyżej | zielony w części bez E13 |
| R2-B3 (c) | ten sam `AcctSvcrRef` na dwóch pozycjach wyciągu: konflikt `strong_id_duplicate_bank` z atrybutem, linie w brakach, tekst konfliktu na ekranie; wariant „na dwóch liniach” po E13 | jak wyżej | zielony w wariancie pozycji banku |
| R2-B3 (d) | `EndToEndId` na wpisie, dwie linie tej samej kwoty bez identyfikatorów: identyfikator na wpisie nie zamienia grupy niejednoznacznej w konflikt ani w parę; czeka na człowieka. To w praktyce przypadek (a) — właściwe P13 (ten sam identyfikator na liniach) po E13 | jak wyżej | zielony tylko w tym zakresie |
| R2-B4 (a) | rachunek `reconcile` po pełnym przebiegu (dowody i decyzje w rejestrze): podgląd importu odmówiony z komunikatem, bez parkowania pliku; spreparowany `commit` odmówiony z komunikatem; zero zapisów (w migawce R2-B1) | `…::test_r2b1_full_run_writes_nothing_outside_the_module`; ogólnie `ImportPageRefusesNonImportAccountTest` (D4-8) | zielony |
| R2-B4 (b) | `unset`: jak (a); asercja komunikatu dopisana także przy spreparowanym `commit` | `ImportPageRefusesNonImportAccountTest` (dane `unset`, `reconcile`) | zielony |
| R2-B4 (c) | użytkownik bez uprawnienia `reconcile`: odmowa widoku i każdej akcji | `ReconcilePageTest::test_2e2_*` (§31) | zielony |
| R2-B4 (d) | rachunek innego podmiotu podany wprost: odmowa, brak danych, nic nie zapisane | `ReconcilePageTest::test_2e3_*` (§31) | zielony |
| R2-B4 (e) | po odsyłaczu natywne „Uzgodnij”: zaznaczone dokładnie linie par przyjętych (5); `rappro = 1` i numer `202603` dokładnie na nich, pozostałe linie rachunku bez flag; migawka różni się tylko flagami (`FinancialSnapshot::changesBeyondReconcileFlags()`: ta sama liczba linii, kwoty, największy `rowid`, salda); ekran „potwierdzone natywnie: 5 z 5” | `…::test_r2b1_full_run_writes_nothing_outside_the_module` (koniec przebiegu); `NativeConfirmationPageTest::test_2f5_*` (§32) | zielony |
| UZG-63 | pełny przebieg pod logiem debug żądań, losowy IBAN rachunku i kontrahenta: brak numeru (zapis zwarty, grupami, sam BBAN) w tabelach `bankimport_*` (lista z bazy), notatkach linii rachunku, logu debug i na każdej stronie przebiegu (także strona ustawień i natywna lista) | `…::test_uzg63_no_account_number_after_the_full_run`; wcześniej 2C (`EvidenceRegistryTest::test_uzg63_*`), 2E (`ReconcilePageTest::test_2e8_*`) | zielony |

### 33.4 Po E13 i po N1 (nie dowiedzione na harnessie)

| Element | Dlaczego nie teraz | Co jest dziś | Kiedy |
| --- | --- | --- | --- |
| R2-B3 (b): nazwany konflikt „ta sama referencja, inna kwota” (`strong_id_attribute_mismatch` z różnicą) | linie w trybie „uzgadniaj” nie niosą RF ani innych silnych identyfikatorów (D2B-g); bez RF na linii silnik nie ma czego porównać | brak pary i obie strony w brakach (bezpieczne); logika konfliktu: J `ReconcileEngineStrongIdTest::test_uzg35_uzg54_matching_id_with_different_amount_is_a_conflict_with_delta`, `test_conflict_takes_both_sides_out_of_other_candidates` | po E13 (czytnik RF według K1) |
| R2-B3 (c) na dwóch liniach Dolibarra | jak wyżej (`AcctSvcrRef` linii z `llx_bankimport_line_ref` nie jest czytany w trybie „uzgadniaj”) | wariant pozycji banku na harnessie; J `test_uzg35_same_bank_reference_on_two_ledger_lines_bars_both` | po E13 |
| R2-B3 (d): zawężanie P13 identyfikatorem linii | jak wyżej | wynik obserwowalny na harnessie; J `ReconcileEngineRepeatedIdTest::test_p13_two_ledger_lines_with_the_reference_matching_one_position_are_ambiguous`, `test_p13_reference_on_two_ledger_lines_pairs_the_one_that_matches_by_attributes` | po E13 |
| R2-B1…R2-B4 na kopii z danymi rzeczywistymi; ręczna część UZG-68 i UZG-69 | wymaga kopii S2 i plików banku (N1); wyniki poza repozytorium | ten odbiór na danych fikcyjnych | po N1 (N-D, nadzorowany) |
| R2-B2 przy prawdziwych nakładających się eksportach | test opiera się na stabilnym `AcctSvcrRef` (założenie N-1); przy niestabilnym dwie pozycje (grupa niejednoznaczna, nigdy błędna para, 2P-4) | założenie odwracalne (wersja przepisu, 2D-3) | po N1 (N-B, brama przed wydaniem z rejestrem decyzji) |
| Strojenie okna dat i `transitDays`; klucz dopięcia camt.054 banku | fakty jednego banku | wartości domyślne, klucz §9.3 | po N1 (N-A, N-C) |
| PostgreSQL | brak w harnessie | tylko MariaDB 11.4 | osobna decyzja |
| Definicje i numeracja R2-B1…R2-B4 | P10 [do potwierdzenia] (§15) | ten odbiór według §15 | właściciel |

### 33.5 Dowody Red i mutacje

Testy odbiorcze sprawdzają zachowanie zbudowane w 2A…2F, więc zazieleniły się przy pierwszym uruchomieniu (`run-integration.sh --filter ReconcileAcceptanceTest`: 1 test, potem 4, wszystkie zielone; dopisana asercja komunikatu w D4-8 też zielona od razu). Że potrafią upaść, dowodzą mutacje kodu produkcyjnego (każda wprowadzona w drzewie zamontowanym w harnessie, po 3 s na opcache, potem cofnięta z Gita):

| Nr | Mutacja | Wyłapana przez |
| --- | --- | --- |
| M1 | `revoke()` ustawia `num_releve` linii rachunku | R2-B1: „financial tables, flags and balances unchanged” |
| M2 | wczytanie pliku zapisuje stałą Dolibarra (`llx_const`) | R2-B1: „only the module tables and directory changed” (tylko `InstanceSnapshot`; `FinancialSnapshot` by tego nie widział) |
| M3 | archiwum dowodu poza katalogiem modułu | R2-B1: „only the module tables and directory changed” (drzewo plików) |
| M4 | tekst opisu na ekranie bez maskowania | UZG-63: strony |
| M4b | numer rachunku w `dol_syslog` przy cofnięciu | UZG-63: log debug |
| M4c | identyfikator wyciągu niezamaskowany w nagłówku rejestru | UZG-63: tabele modułu (i 2C `EvidenceRegistryTest::test_uzg63_*`) |
| M5 | tożsamość pozycji zależna od identyfikatora wyciągu (każdy eksport inną pozycją) | R2-B2: „one position for the entry in both exports”. Pierwsza próba zmieniała nieużywaną tu ścieżkę `EntryIdentity::of()` i przeszła — powtórzona na `forStatement()`; przy okazji test wzmocniony o brak drugiej pozycji tej kwoty pod inną tożsamością i brak grup |
| M6 | grupa z jedną pozycją banku i kilkoma liniami parowana z pierwszą linią | R2-B3: „no pair in any case”, R2-B1 (liczba grup), i 2D `test_r2b3_*` |
| M7 | ekran nie daje pola wyboru linii w brakach (pozycja niewidoczna jako otwarta) | R2-B3: „every line open on the page” (dodane po G2G-2) |

### 33.6 Decyzje sesji [do potwierdzenia]

- **D2G-a** „Zmieniły się wyłącznie tabele modułu i jego katalog” (R2-B1) dowodzone sumą kontrolną każdej tabeli bazy z `SHOW TABLES` i drzewem katalogu dokumentów (`InstanceSnapshot`), bez listy wyjątków (logowanie przed migawką „przed”; przebieg nie zmienił żadnej innej tabeli ani pliku). Odrzucona alternatywa: sama `FinancialSnapshot` (nie widzi zapisu do `llx_const`, `llx_user_param` ani plików poza modułem — M2, M3).
- **D2G-b** R2-B2: „zwykły ekran Dolibarra” to formularz płatności różnej (`various_payment/card.php`), domyślny w 24.0.4. Odrzucone: stary formularz listy (wymaga `BANK_USE_OLD_VARIOUS_PAYMENT`), API w procesie testu (nie jest ekranem człowieka).
- **D2G-c** R2-B3 (c) „na dwóch liniach” wymaga E13; na harnessie dowiedziony wariant „na dwóch pozycjach wyciągu” (ta sama reguła niepowtarzalności `AcctSvcrRef`, konflikt nazwany na ekranie). (b) i (d) dowiedzione w części, która nie potrzebuje identyfikatorów linii; reszta w §33.4, nie zielona.
- **D2G-d** UZG-63 nie przeszukuje archiwum dowodu: to oryginał pliku bajt w bajt (UZG-60, W-5) i z założenia zawiera numer rachunku. Ochrona: katalog dokumentów modułu, bez punktu wejścia do pobrania. Do opisania w dokumentacji prywatności razem z plikiem tymczasowym importu (§14).
- **D2G-e** R2-B4 (b)–(d) bez kopii testów: macierz §33.3 wskazuje istniejące testy 2A, 2E, 2F; w 2G dopisana tylko brakująca asercja komunikatu przy spreparowanym `commit` (R2-B4 (a)(b) „czytelny komunikat”) i (a) na rachunku z pełnym rejestrem.
- **D2G-f** D3 część 2 w zakresie „teraz” zamknięta po 2G: zostają elementy §33.4 (E13, N-A…N-D, PostgreSQL), 2P-6 na prawdziwych schematach ISO (brak sieci, D2P-g) i B-4 (nadzorowany).
- Bez punktu w `ChangeLog.md`: zmienione wyłącznie testy, pomocniki testów i dokumenty; zachowanie modułu bez zmian.

### 33.7 Bramka 1 (sesja, od repozytorium na zewnątrz)

Kod produkcyjny bez zmian (`git diff c9e43f7 -- core admin sql langs '*.php' ':!tests'` pusty), więc pieniądze, synchronizacja, uprawnienia, CSRF i SQL modułu bez zmian; bramka sprawdzała, czy testy dowodzą tego, co twierdzą. Znalezione i poprawione w sesji: M5 przeżyła (asercja liczyła tylko pozycje o tożsamości z pierwszego eksportu — wzmocniona); filtr stron w UZG-63 szukał nazwy klasy w HTML (martwy warunek — teraz przeszukiwane wszystkie strony przebiegu); komunikat porażki UZG-63 drukował cały zrzut (teraz miejsce znaleziska); powielony odczyt IBAN rachunku z bazy w teście (usunięty, IBAN z fikstury); data w `VariousPaymentPage` przez `CalendarDate::parts()` jak w `LedgerFixture`; `fictionalIban()` przeniesione z `EvidenceRegistryTest` do `CamtFixtureBuilder` (jedno miejsce); `LedgerFixture::account()` wydzielone z `reconcileAccount()` (rachunek bez trybu dla przebiegu przez stronę ustawień). Bez wysokich i średnich.

### 33.8 Bramka 2

Jeden recenzent Opus, tylko odczyt, `git diff c9e43f7 HEAD` gałęzi (testy i §33 były już zatwierdzone na gałęzi, nie na `main`): 0 wysokich, 3 średnie, 10 niskich, 4 informacyjne. Po poprawkach M1–M7 powtórzone, każda wyłapana.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2G-1 | średnia | R2-B4 (e) sprawdzało tylko nazwy zmienionych kluczy migawki (`bank` zmienia się zawsze sumą kontrolną): nowa linia, `max_rowid` czy flagi na złych liniach by przeszły | poprawione: `FinancialSnapshot::changesBeyondReconcileFlags()` (wspólne z 2F-5, wcześniej kopia w `NativeConfirmationPageTest`) i flagi każdej linii rachunku (`LedgerFixture::reconcileFlags()`, przeniesione z testu 2F) |
| G2G-2 | średnia | nagłówki sekcji drukują się także przy pustych listach; „oba dowody widoczne” dowiedzione tylko wynikiem silnika w procesie testu | poprawione: `ReconcilePage::openItems()` czyta pola wyboru formularza decyzji; każda linia i każdy wpis R2-B3 otwarte na stronie (M7) |
| G2G-3 | średnia | `InstanceSnapshot`: trzy zapytania na tabelę i SHA-256 każdego pliku, także rosnącego archiwum modułu | poprawione: jedno `CHECKSUM TABLE` wszystkich tabel; pliki modułu tylko rozmiarem |
| G2G-4 | niska | osierocony komentarz po przeniesieniu `fictionalIban()` | poprawione |
| G2G-5 | niska | `RECONCILE_ROWS` i parsowanie `diff()` skopiowane z testu 2F | poprawione: `FinancialSnapshot::RECONCILE_FLAG_ROWS`, `changedKeys()` |
| G2G-6 | niska | dwie lustrzane metody zmian w `InstanceSnapshot` | poprawione: jedna prywatna `changes()` |
| G2G-7 | niska | kontrola zapisu rdzenia w R2-B2 tylko „jakaś różnica” | poprawione: `bank`, `bank_url`, `payment_various` |
| G2G-8 | niska | „decyzja obowiązuje” sprawdzana na wpisie spoza nakładającego się eksportu | poprawione: para wpisu powtórzonego przyjęta przed eksportem, po nim nadal `confirmed` i jedna |
| G2G-9 | niska | R2-B3 (d) na harnessie to w praktyce (a); macierz zawyżała | poprawione: wiersz i komentarz testu mówią dokładnie, co dowiedzione |
| G2G-10 | niska | brak `assertCount` przed rozpakowaniem grupy; wyszukanie kwoty kończyło się ostrzeżeniem | poprawione |
| G2G-11 | niska | brak kontroli, że podgląd na rachunku `import` zaparkował plik (ważność spreparowanego `commit`) | poprawione |
| G2G-12 | niska | zapytanie o notatki bez kontroli błędu; brak kontroli dodatniej tekstu płatności z IBAN kontrahenta | poprawione |
| G2G-13 | niska | komentarz obiecywał obsługę nieczytelnych katalogów | poprawione: komentarz (nieczytelny katalog rzuca wyjątkiem świadomie — pominięcie ukryłoby zmiany) |
| G2G-14 | info | kwoty w jednostkach minimalnych powtarzały kwoty fikstury | poprawione: `CamtFixtureBuilder::cents()` |
| G2G-15 | info | zapis zwarty skopiowany z testu 2C | poprawione: `CamtFixtureBuilder::compact()` |
| G2G-16 | info | macierz poza G2G-1, -2, -9 zgodna z kodem | — |
| G2G-17 | info | brak zależności od kolejności, strefy i opcache | — |

### 33.9 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| 2G-1 | `test_r2b1_*` (§33.3), M1–M3 | zielone |
| 2G-2 | `test_r2b1_*` (koniec przebiegu), `NativeConfirmationPageTest::test_2f5_*` | zielone |
| 2G-3 | `test_r2b1_*`, `ImportPageRefusesNonImportAccountTest` (asercja komunikatu przy `commit` dopisana) | zielone |
| 2G-4 | `test_r2b2_*`, M5 | zielone |
| 2G-5 | `test_r2b3_*`, M6, M7 | zielone w zakresie §33.3; reszta §33.4 |
| 2G-6 | `test_uzg63_*`, M4, M4b, M4c | zielone |
| 2G-7 | §33.3, §33.4 | zrobione |

### 33.10 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 727 zielonych, 9 pomijanych (schematy ISO, §26.4); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 105 zielonych (101 + 4), deprecacje tylko znane (§23.5, §27.8); `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto. Nieuruchomione: `upgrade.sh` (deskryptor, SQL, uprawnienia i hooki bez zmian — kod produkcyjny nietknięty), PostgreSQL (brak w harnessie), zestaw `ebics/` (bez zmian; CI), przeglądarka (W-8), formater i analiza statyczna (brak w `composer.json`). Wersja 0.0.18 bez zmian; propozycja dla właściciela: najmniejsze podbicie po D3 części 2 to **0.1.0** (nowa funkcja widoczna dla użytkownika: tryby rachunku, ekran uzgadniania, nowe tabele i uprawnienie; zmiana zachowania po aktualizacji W-3), z zastrzeżeniem W-1: publiczne wydanie z rejestrem decyzji dopiero po N-B.

### 33.11 Następny krok

D3 część 2 w zakresie „teraz” zamknięta. Dalej: D6-3 (rejestracja paczek EBICS na `EvidenceRegistry::ingest()`, kanał `ebics`, `odbior-ebics.md` §15) w nowej sesji, poziom `deep`; E13 po potwierdzeniu K1 (odblokowuje R2-B3 (b)–(d) w §33.4); po N1: N-A…N-D. Do decyzji właściciela: D2G-a…f, P10 (definicje R2-B1…R2-B4), podbicie wersji.

## 34. Przyrost porządkowy: deprecacje PHP 8.2–8.5 (2026-12-19, tryb max, `standard`)

Polecenie sesji głównej: usunąć deprecacje znalezione w §23.5 i §27.8 bez zmiany zachowania, bez schematu, bez podbicia wersji i bez nowych zależności.

### 34.1 Zakres i kryteria

| Kryterium | Weryfikacja |
| --- | --- |
| DEP-1: wiersze CSV (import i podgląd) czytane z jawnym `$escape`, parsowanie identyczne jak dawne `fgetcsv($handle, 0, ';')` | `tests/Unit/CsvRowTest.php` na fikcyjnej `tests/fixtures/csv/escape.csv` (cudzysłowy podwojone, `\"` w polu, `\";` w polu, ukośnik bez cudzysłowu, pole wielowierszowe); złoty plan importu D0a (`EntryPlanNoteWithoutIbanTest`, klucz importu bajt w bajt) |
| DEP-2: brak deprecacji `fgetcsv()` na PHP 8.4+ | `CsvRowTest` w kontenerze harnessu (PHP 8.5); porównanie dawnego i nowego wywołania na PHP 8.3, 8.4 i 8.5 |
| DEP-3: deskryptor bez dynamicznych właściwości, wartości `license` = `'MIT'`, `special` = `0` bez zmian | `tests/Integration/DescriptorTest.php` (harness, PHP 8.5) |
| DEP-4: inne deprecacje PHP 8.2–8.5 w kodzie modułu | pełny przebieg integracyjny z `--display-deprecations`; `php -l` z `error_reporting=-1` na PHP 8.5 każdego pliku PHP repozytorium (bez `vendor`), co ujawnia deprecacje czasu kompilacji (np. niejawne nullable z 8.4, niekanoniczne rzutowania z 8.5) |

Poza zakresem: zmiana znaku ucieczki na pusty (przyszła domyślna wartość PHP) — zmieniłaby pola wierszy z `\"` i klucz importu, więc tylko decyzją właściciela.

### 34.2 Zmiany i dowody

- `core/class/CsvRow.php`: jedno miejsce czytania wiersza CSV wyciągu (`;`, `"`, `\\` — dawna wartość domyślna), użyte w `BankImport::processFileCsv()`, `BankImport::buildPreview()` i w teście złotego planu (usunięty powielony separator).
- `core/modules/modBankImport.class.php`: zadeklarowane `public $license; public $special;` (bez typu; `DolibarrModules` 24.0.4 ich nie deklaruje ani nie czyta). Ryzyko: gdyby przyszły Dolibarr zadeklarował je w klasie bazowej z typem, redeklaracja bez typu byłaby błędem krytycznym — do sprawdzenia przy zmianie wersji Dolibarra.
- `tests/Support/Deprecations.php`: pomocnik zbierający deprecacje wywołania (oba testy).
- Oczekiwane wiersze `CsvRowTest` zapisano z dawnego wywołania na PHP 8.3. Porównanie dawnego i nowego wywołania na fiksturze: PHP 8.3.6 bez deprecacji, wynik identyczny; PHP 8.4.29 i 8.5.14: dawne zgłasza `fgetcsv(): the $escape parameter must be provided as its default value will change`, nowe nic, wynik identyczny.
- Red: `CsvRowTest` przed implementacją — `Class "BankImport\CsvRow" not found`; `DescriptorTest` na deskryptorze z `HEAD` — `Creation of dynamic property modBankImport::$license is deprecated` i `…$special…`. Mutacje `CsvRow` na PHP 8.5: bez `$escape` — test czerwony (deprecacja); `$escape = ''` — test czerwony (wiersz 3 ma 4 pola zamiast 3).
- Stan wyjściowy: pełny przebieg integracyjny z kodem produkcyjnym `HEAD` daje dokładnie 3 deprecacje (2× deskryptor, 1× `fgetcsv`); po zmianie 0. Skan `php -l` na PHP 8.5: 0 zgłoszeń, więc DEP-4 nie wymagał dalszych zmian (`setAccessible()` jest tylko w `docs/spikes/`, poza modułem).
- `tests/Integration/UpgradeTest.php`: usunięta bezwarunkowa asercja, że starsze drzewo nie ma prawa `ebics_fetch` — fałszywa przy aktualizacji z drzewa po D6-3 (`upgrade.sh 644bd5d` był czerwony z tego powodu, nie z powodu zmiany). Pokrycie zostaje: prawa przed ponowną aktywacją równe prawom starszego drzewa, po niej z `ebics_fetch`.

### 34.3 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 749 zielonych, 9 pomijanych; `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5) 124 zielone (123 + 1), **0 deprecacji**; `upgrade.sh` z `v0.0.18` (52 asercje), `431b9c1` i `644bd5d` (po 46) zielone; `php -l` na `php:8.0-cli` czysto (bez `ebics/`, jak CI). Nieuruchomione: zestaw `ebics/` lokalnie (bez zmian; CI), PostgreSQL, formater i analiza statyczna (brak). Bez punktu w `ChangeLog.md` (nic widocznego dla użytkownika), wersja 0.0.18 bez zmian.

### 34.4 Bramki

Bramka 1 (w sesji): parsowanie i klucz importu bez zmian (DEP-1, złoty plan), ścieżka zapisu, schemat i uprawnienia nietknięte. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 3 niskie, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2DEP-1 | średnie | testy odsyłały do nieistniejącego §34 | ta sekcja |
| G2DEP-2 | średnie | §23.5, §27.5, §27.8 i dokument stanu opisywały znaleziska jako otwarte, ze złymi numerami wierszy | oznaczone jako zamknięte z odsyłaczem do §34 |
| G2DEP-3 | niskie | `set_error_handler` przed `fopen` poza `try/finally` | poprawione (pomocnik `Deprecations::during()`) |
| G2DEP-4 | niskie | powielony handler deprecacji w dwóch testach | pomocnik `tests/Support/Deprecations.php` |
| G2DEP-5 | niskie | asercja „bez deprecacji” nic nie dowodzi na PHP < 8.4 (CI) | opisane w teście i w §34.1 (DEP-2 dowodzi harness) |
| G2DEP-6 | info | ryzyko typowanej deklaracji w przyszłej klasie bazowej | opisane w §34.2 |
| G2DEP-7 | info | wartości w asercjach `DescriptorTest` powtarzają deskryptor | zamierzone (oczekiwanie testu) |
| G2DEP-8 | info | stałe `CsvRow` publiczne bez użycia zewnętrznego | zmienione na prywatne |
| G2DEP-9 | info | komentarz `UpgradeTest` nadal prawdziwy | bez zmian |

## 35. Przyrost H2-W1: rachunek kontrahenta i kod operacji w pamięci, fasada odczytu (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki.** Polecenie sesji głównej; podstawa: decyzja właściciela 2026-12-19 (zatwierdzenie specyfikacji EntryReview H2, decyzja **W1** z doprecyzowaniem **W2**, zapisana w `AGENTS.md` „Decyzje właściciela”, `e43302b`): „osobny przyrost BankImport: parser czyta `RltdPties/{Dbtr|Cdtr}Acct/Id` (IBAN i `Othr/Id`) oraz `BkTxCd` (W2: `Domn/Cd`, `Fmly/Cd`, `SubFmlyCd` oraz `Prtry`) do modelu **tylko w pamięci** — poza `toArray()`, tożsamościami, odciskami, skrótami treści, tabelami i logami (jak W-7) — a moduł udostępnia fasadę tylko do odczytu z numerem wersji kontraktu (np. `BankImport\Api\ReconcileReadApi`) z kontrolą prawa `reconcile`; K1 §4a dostaje te pola w kolumnie B → P”. Specyfikacja EntryReview H2 (§4.1) nie była dostępna w tej sesji (dołączenie repozytorium odrzucone); projekt wynika z treści decyzji. Bez schematu, bez podbicia wersji (0.0.18), bez nowych zależności. Gałąź `claude/h2-w1`.

Przypadek użycia: moduł przeglądu zapisów (EntryReview, „podpowiedzi bankowe”), a ogólnie każdy inny moduł z tej samej instancji, czyta dla rachunku w trybie `reconcile` pozycje banku z wyciągów z archiwum (kwota, data, kontrahent, rachunek kontrahenta, tytuł, kod operacji) razem z liniami Dolibarra, z którymi tworzą parę, żeby podpowiedzieć człowiekowi kontrahenta albo konto. BankImport nic przy tym nie zapisuje i niczego nie utrwala.

### 35.1 Projekt

- **Model (czysty, tylko w pamięci).** Nowe obiekty wartości w `core/class/Reconcile/`:
  - `CounterpartyAccount` (`iban` albo `otherId`): `fromFile(?iban, ?otherId)` zwraca `null`, gdy nic nie zostaje. IBAN w postaci kanonicznej (`IbanPseudonymizer::canonicalize()`: wielkie litery, bez spacji) i tylko gdy pasuje do wzorca ISO `IBAN2007Identifier` (`[A-Z]{2}[0-9]{2}[A-Z0-9]{1,30}`); `Othr/Id` przycięty i tylko do 34 znaków (`Max34Text`). Niepoprawna wartość jest pomijana, nie jest błędem pliku (pole opisowe). Zrzut obiektu (`__debugInfo`) bez numeru; `json_encode` obiektu daje `{}`.
  - `BankTransactionCode` (`domain`, `family`, `subFamily`, `proprietary`, `proprietaryIssuer`): `fromFile()` zwraca `null`, gdy wszystkie pola puste. Pola rodzinne do 4 znaków (`Max4Text`), `Prtry/Cd` i `Prtry/Issr` do 35 (`Max35Text`); dłuższe pole jest pomijane. Bez kontroli struktury (np. `Fmly` bez `Domn` zostaje).
  - `CanonicalDetail::$counterpartyAccount` (z `RltdPties/DbtrAcct` dla uznania, `CdtrAcct` dla obciążenia; kierunek z `CdtDbtInd` szczegółu, inaczej wpisu, jak nazwa kontrahenta) i `CanonicalDetail::$bankTransactionCode` (`TxDtls/BkTxCd`); `CanonicalEntry::$bankTransactionCode` (`Ntry/BkTxCd`). Wszystkie poza `toArray()` i `__debugInfo()`, więc tożsamości (`EntryIdentity`), odcisk wyciągu (`StatementFingerprint`), skrót treści szczegółu (`BankPositions::detailHash()`), skrót wyciągu w silniku (`CanonicalHash`), dopinanie camt.054 i wynik `ReconcileOutcome::toArray()` się nie zmieniają.
  - Odczyt rachunku kontrahenta: jedyna implementacja to `EntryText::ofDetail()` (zwraca dodatkowo `otherId`; import czyta z niej tylko dotychczasowe pola, więc plan importu bez zmian). Odczyt `BkTxCd`: tylko `CamtParser` (ścieżka importu go nie czyta).
- **Pozycje banku.** `BankPositions` trzyma dla każdej pozycji fakty tylko w pamięci (`facts()`): nazwa i tytuł (dotychczasowy `description()`), rachunek kontrahenta i kod operacji. Wpis: rachunek wspólny wszystkich szczegółów, które go podają (`CounterpartyAccount::common()`: dokładnie jeden różny; różne rachunki w paczce albo brak = `null`), kod wpisu. Szczegół paczki: własny rachunek, własny kod, a gdy go brak — kod wpisu.
- **Kontrakt (czysty).** `Reconcile\ReadContract::VERSION = 1` i `ReadContract::of(ReconcileOutcome)`: `{contractVersion, refusal, positions}`; pozycja: `bankIdentity`, `level` (`entry`|`detail`), `amountMinor`, `currency`, `bookingDate`, `counterpartyName`, `remittanceText`, `counterpartyAccount` (`{iban, otherId}` albo `null`), `bankTransactionCode` (`{domain, family, subFamily, proprietary, proprietaryIssuer}` albo `null`), `ledgerLineIds` (linie pary), `pairState` (`proposed`|`confirmed` albo `null`). Kolejność pozycji jak w przeliczeniu (plik, wyciąg, wpis, szczegół). Zgodne zmiany (nowe pole) nie podnoszą wersji; usunięcie lub zmiana znaczenia pola podnosi.
- **Fasada (klej).** `BankImport\Api\ReconcileReadApi` (`core/class/Api/ReconcileReadApi.php`): `CONTRACT_VERSION = ReadContract::VERSION`; `__construct($db, User $user)`; `positions(int $accountId, ?array $evidenceIds = null): array`. Kolejno: prawo `bankimport`/`reconcile` użytkownika (brak = odmowa `no_right`, nic nie czytane), rachunek bieżącego podmiotu w trybie `reconcile` i zakres przez istniejący klej (`EvidenceRegistry::loaded()` dla domyślnego zakresu „wszystkie dowody rachunku”, jak D2E-c; `DecisionRegister::result()` z obowiązującymi decyzjami), wynik przez `ReadContract::of()`. Odmowy kleju (`account_unavailable`, `not_reconcile_mode`, `unknown_evidence`, `register_rebuild_needed`, odmowy przeliczenia) przechodzą jako `refusal` bez pozycji. Bez zapisu, bez SQL w fasadzie, bez logowania treści.
- **Ekran i logi bez zmian:** `reconcile.php` nie pokazuje rachunku kontrahenta ani kodu operacji (2E-8 obowiązuje).

### 35.2 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| H2W1-1 | Rachunek kontrahenta według kierunku: uznanie `DbtrAcct`, obciążenie `CdtrAcct`, kierunek szczegółu ma pierwszeństwo przed kierunkiem wpisu; `Othr/Id` zamiast IBAN; IBAN ze spacjami i małymi literami w postaci kanonicznej; niepoprawny IBAN, `Othr/Id` ponad 34 znaki, brak `RltdPties`, `RltdPties` bez rachunku: `null` bez błędu pliku | J |
| H2W1-2 | `BkTxCd` wpisu i szczegółu: `Domn/Cd`, `Fmly/Cd`, `SubFmlyCd`, `Prtry/Cd`, `Prtry/Issr`; tylko `Domn`, tylko `Prtry`, oba; brak bloku: `null`; pole ponad długość ISO pominięte; te same wartości w wersji .04 i .08 | J |
| H2W1-3 | Prywatność modelu: nowe pola poza `toArray()`, `json_encode` (także samych obiektów wartości), `print_r`/`var_dump` wpisu, szczegółu, wyciągu, dokumentu i `CamtParseResult` | J |
| H2W1-4 | Tożsamości, odcisk wyciągu, skróty szczegółów, `CanonicalHash` wyciągu i `ReconcileOutcome::toArray()` identyczne dla plików różniących się tylko rachunkiem kontrahenta i `BkTxCd` | J |
| H2W1-5 | Pozycje: wpis z jednym szczegółem niesie jego rachunek; paczka z różnymi rachunkami — wpis `null`, szczegóły własne; paczka z jednym rachunkiem — wpis ten rachunek; kod szczegółu z wpisu, gdy szczegół go nie ma; szczegóły dopięte z camt.054 niosą rachunek i kod z awiza | J |
| H2W1-6 | Kontrakt: `contractVersion` = 1; pola pozycji jak w §35.1; linie i stan pary z wyniku silnika; odmowa przeliczenia = `refusal` i pusta lista | J |
| H2W1-7 | Plan importu bez zmian na wszystkich fiksturach XML (`EntryTextImportInvarianceTest`, wzorzec z `9f80c3f`) | J |
| H2W1-8 | Fasada na harnessie: użytkownik bez prawa `reconcile` — `no_right`, bez pozycji; rachunek nie w trybie `reconcile` — odmowa; z prawem — pozycje z rachunkiem kontrahenta, kodem operacji i linią pary (także pary potwierdzonej decyzją); `FinancialSnapshot` i tabele modułu bez zmian po wywołaniu | I |
| H2W1-9 | Tabele i logi: po wczytaniu pliku, widoku ekranu, decyzji i wywołaniu fasady żadna tabela modułu, notatka linii, log debug żądań WWW ani log debug procesu z fasadą nie zawiera rachunku kontrahenta (IBAN, `Othr/Id`) ani kodu `Prtry` z pliku | I, E |
| H2W1-10 | Fasada bez zapisu i bez SQL: `WritePathChokePointTest` obejmuje nowy plik | K |

Przypadki brzegowe objęte kryteriami: brak pól (H2W1-1, -2), `Othr/Id` (H2W1-1), paczki ze szczegółami i dopięcie camt.054 (H2W1-5), wiele `RltdPties` w paczce (H2W1-5) i oba rachunki w jednym `RltdPties` (H2W1-1: wybór według kierunku).

Poza zakresem: wyświetlanie nowych pól na ekranie, utrwalanie ich, REST API Dolibarra (fasada jest klasą PHP dla modułów tej samej instancji), mapowanie kodów operacji na konta (należy do konsumenta).

### 35.3 Decyzje sesji [do potwierdzenia]

- **DH2-a** Fasada zwraca też nazwę kontrahenta i tytuł płatności (już w modelu od W-7), bo podpowiedź bez nich jest nieczytelna dla człowieka. Odrzucona alternatywa: tylko pola W1/W2 (konsument musiałby czytać plik sam).
- **DH2-b** Rachunek wpisu z kilkoma szczegółami tylko wtedy, gdy wszystkie podające rachunek szczegóły mają ten sam; inaczej `null`. Odrzucona alternatywa: pierwszy niepusty jak nazwa w `EntryText::combine()` (podpowiedź z rachunku jednego płatnika dla całej paczki byłaby błędna).
- **DH2-c** Kod operacji szczegółu bez własnego `BkTxCd` dziedziczy kod wpisu (ISO: kod szczegółu podaje się, gdy różni się od wpisu). Odrzucona alternatywa: `null`.
- **DH2-d** Wartości niezgodne z typem ISO (wzorzec IBAN, długości `Max34Text`, `Max4Text`, `Max35Text`) są pomijane bez błędu pliku. Odrzucona alternatywa: błąd parsera (odrzuciłby cały wyciąg z powodu pola opisowego).
- **DH2-e** Domyślny zakres fasady to wszystkie dowody rachunku (jak pierwotna D2E-c; ekran ma od §39.5 własny); konsument może go zawęzić listą identyfikatorów dowodów. Odrzucona alternatywa: osobna metoda „dla linii” (konsument filtruje po `ledgerLineIds`).
- **DH2-f** Fasada zwraca pozycje także bez pary (`ledgerLineIds` puste), np. braki w Dolibarrze, bo podpowiedź przy tworzeniu brakującej linii ma tę samą wartość. Odrzucona alternatywa: tylko pozycje w parach.
- **DH2-g** `Prtry/Issr` czytany razem z `Prtry/Cd` (kod własny bez wystawcy bywa niejednoznaczny); W2 wymienia `Prtry` jako całość.
- **DH2-h** (G2H2-10) Pozycja wyjaśniona decyzją (`explained`) bez linii wygląda w kontrakcie v1 jak pozycja bez pary (`ledgerLineIds` puste, `pairState` null). Dodanie stanu decyzji później jest zmianą zgodną (nowe pole). Odrzucona alternatywa: pole decyzji już w v1 (nikt go jeszcze nie potrzebuje).
- **DH2-i** (G2H2-4) IBAN kontrahenta przyjmowany tylko po regule `EntryText::isIban()` (kraj z rejestru, długość kraju, suma kontrolna — ta sama co przy maskowaniu), nie samym wzorcem ISO. Odrzucona alternatywa: wzorzec `IBAN2007Identifier` (przepuszcza numery z błędną sumą, których maskowanie by nie rozpoznało).
- W1 zastępuje D2E-f w części „IBAN kontrahenta nie wchodzi do modelu”: rachunek kontrahenta wchodzi tylko w pamięci; BIC nadal nie.

### 35.4 Implementacja

- `core/class/Reconcile/CounterpartyAccount.php`, `BankTransactionCode.php` (obiekty wartości z walidacją typów ISO, zrzut obiektu bez wartości), pola w `CanonicalDetail` i `CanonicalEntry` poza `toArray()` i `__debugInfo()`.
- `EntryText::ofDetail()` zwraca też `otherId` (`RltdPties/{Dbtr|Cdtr}Acct/Id/Othr/Id`); `EntryText::combine()` i plan importu czytają tylko dotychczasowe pola.
- `CamtParser`: rachunek kontrahenta z wyniku `EntryText::ofDetail()` przez `CounterpartyAccount::fromFile()`, `BkTxCd` wpisu i szczegółu przez `bankTransactionCode()`.
- `BankPositions::facts()` (opis, rachunek, kod; `description()` korzysta z tych samych danych) i `all()`.
- `core/class/Reconcile/ReadContract.php` (czysty kontrakt, `VERSION = 1`) i `core/class/Api/ReconcileReadApi.php` (prawo, zakres, `DecisionRegister::result()`; bez SQL i zapisu).
- Testy: `tests/Unit/Reconcile/CounterpartyHintsTest.php` (9), `EntryTextTest::test_h2w1_1_other_id_of_the_counterparty_account`, `WritePathChokePointTest::test_h2w1_10_read_api_has_no_sql_and_no_writes`, `tests/Integration/ReconcileReadApiTest.php` (3); `CamtFixtureBuilder` umie `bkTxCd` wpisu i szczegółu oraz `debtorOtherId`/`creditorOtherId`.
- Po bramce 2: wspólna reguła zakresu `EvidenceRegistry::scope()` (ekran i fasada; `null` i `[]` = wszystkie pliki rachunku), wspólne granice typów ISO `Reconcile\IsoText` (też `StatementRegister::FIELD_LIMITS`), `EntryText::isIban()` (publiczna reguła maskowania).
- Dokumentacja: `INSTALL.md` („Lesezugriff für andere Module”), `PERMISSIONS.md`, `ChangeLog.md` („Niewydane”).

### 35.5 Dowody Red i mutacje

- Red (przed kodem produkcyjnym): `vendor/bin/phpunit --filter CounterpartyHintsTest` — Tests: 9, Errors: 9 (`unknown_property: counterpartyAccount` ×5, `unknown_property: bankTransactionCode` ×1, `Call to undefined method …BankPositions::facts()` ×1, `Class "BankImport\Reconcile\ReadContract" not found` ×2). Po modelu i parserze: 6 zielonych, 3 błędy (`facts()`, `ReadContract`). Pełny zestaw po zmianie `EntryText::ofDetail()`: 2 porażki `EntryTextTest` (przypięty kształt wyniku bez `otherId`) — zaktualizowane o nowe pole i nowy przypadek `Othr/Id`.
- Red integracyjny: `tests/harness/run-integration.sh --filter ReconcileReadApiTest` bez pliku fasady — `Failed opening required …/core/class/Api/ReconcileReadApi.php`; z fasadą 3 zielone.
- Mutacje (każda wyłapana, cofnięta z kopii): M1 fasada bez kontroli prawa (`test_h2w1_8_refusals`); M3 fasada loguje wynik `dol_syslog()` (`test_h2w1_9`, log procesu); M5 zapytanie SQL w fasadzie (`test_h2w1_10`); M2 rachunek kontrahenta w `CanonicalDetail::toArray()` i M2b kod w `CanonicalEntry::toArray()` (H2W1-3, H2W1-4); M6 szczegół bez kodu wpisu (H2W1-5); M7 `common()` bierze ostatni rachunek zamiast żadnego (H2W1-5); M8 `__debugInfo()` z numerem (H2W1-3); M9 odwrócony kierunek w `EntryText::ofDetail()` (H2W1-1, 8 porażek); M10 bez limitu długości `Othr/Id` (H2W1-1); po bramce 2: M11 `BankTransactionCode::__debugInfo()` z wartościami (H2W1-3), M12 prawo sprawdzane po odczycie zakresu (`test_h2w1_8_refusals`: odmowa rachunku zamiast `no_right`).

### 35.6 Kryteria i dowody

| Id | Dowód |
| --- | --- |
| H2W1-1 | `CounterpartyHintsTest::test_h2w1_1_*` (3), `EntryTextTest::test_h2w1_1_other_id_of_the_counterparty_account`; M9, M10 |
| H2W1-2 | `CounterpartyHintsTest::test_h2w1_2_bank_transaction_codes_of_entries_and_details` (wersje .04 i .08) |
| H2W1-3 | `CounterpartyHintsTest::test_h2w1_3_new_fields_stay_out_of_every_dump`; M2, M2b, M8 |
| H2W1-4 | `CounterpartyHintsTest::test_h2w1_4_identities_hashes_and_outcome_do_not_depend_on_the_new_fields` (`EntryIdentity`, `StatementFingerprint`, `CanonicalHash`, `detailHash`, `ReconcileOutcome::toArray()`) |
| H2W1-5 | `CounterpartyHintsTest::test_h2w1_5_*` (2, w tym dopięcie camt.054); M6, M7 |
| H2W1-6 | `CounterpartyHintsTest::test_h2w1_6_read_contract` |
| H2W1-7 | `EntryTextImportInvarianceTest` (wzorzec 128 planów z `9f80c3f`) zielony bez zmian |
| H2W1-8 | `ReconcileReadApiTest::test_h2w1_8_*` (2): prawo zamiast flagi administratora, `not_reconcile_mode`, `account_unavailable` (inny podmiot), `unknown_evidence`, rachunek bez plików, para proponowana i potwierdzona, `InstanceSnapshot` i `FinancialSnapshot` bez zmian; M1 |
| H2W1-9 | `ReconcileReadApiTest::test_h2w1_9_counterparty_account_and_code_stay_out_of_tables_and_logs` (tabele modułu, notatki linii, log procesu, log żądań WWW, strona); M3 |
| H2W1-10 | `WritePathChokePointTest::test_h2w1_10_read_api_has_no_sql_and_no_writes`; M5 |

### 35.7 Bramka 1 (sesja, od repozytorium na zewnątrz)

Ścieżka importu: jedyna zmiana to dodatkowy klucz wyniku `EntryText::ofDetail()`, którego `combine()` nie czyta (wzorzec planu bez zmian: brak podwójnych linii i zmian klucza importu z konstrukcji). Parser: bez nowego ładowania XML, `LIBXML_NONET` i odmowa `DOCTYPE` bez zmian; nowe wartości z pliku walidowane typami ISO i nigdy nie są błędem pliku. Model: jedyne miejsca budowy `CanonicalDetail` i `CanonicalEntry` w kodzie produkcyjnym to parser (kopie w `withDetails()`/`withEntries()` zachowują pola); toArray, zrzuty, tożsamości, odciski i skróty bez nowych pól (testy i mutacje). Fasada: prawo przed jakimkolwiek odczytem (zamknięte domyślnie, także przy niewczytanych prawach), rachunek i podmiot przez `DolibarrLedger::open()` w `EvidenceRegistry::loaded()` i `DecisionRegister::result()`, bez SQL, bez zapisu, bez logowania; teksty z pliku do escapowania przez konsumenta (opis klasy). Rachunek kontrahenta i kod własny nie trafiają do tabel ani logów (H2W1-9). Ekran bez zmian (2E-8 zielone). Bez wysokich i średnich.

### 35.8 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 760 zielonych, 9 pomijanych (749 + 11); `tests/harness/run-integration.sh` (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5, jako `www-data`) 127 zielonych (124 + 3), 0 deprecacji — oba po poprawkach bramki 2; `php -l` na `php:8.0-cli` każdego pliku PHP poza `vendor/`, `ebics/` i `docs/` czysto. Deskryptor, SQL, uprawnienia i wyzwalacze bez zmian, więc scenariusz aktualizacji `upgrade.sh` nie dotyczy tej zmiany. Nieuruchomione: zestaw `ebics/` (bez zmian; CI), PostgreSQL (brak w harnessie), formater i analiza statyczna (brak w `composer.json`).

### 35.9 Bramka 2

Jeden recenzent Opus, tylko odczyt, na niezatwierdzonym diffie: 0 wysokich, 2 średnie, 7 niskich, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2H2-1 | średnie | reguła zakresu D2E-c powielona w fasadzie i na ekranie, z różnym znaczeniem `[]` | `EvidenceRegistry::scope()` użyte w obu; `[]` = wszystkie pliki (test) |
| G2H2-2 | średnie | nieaktualne opisy: klasa `EntryText`, §12.2, §12.7, §31.1, D2E-f | poprawione; zastąpienie D2E-f zapisane w §35.3 |
| G2H2-3 | niskie | powielone przycięcie z granicą i liczby ISO obok `StatementRegister::FIELD_LIMITS` | `Reconcile\IsoText` (stałe i `bounded()`), użyte też w `FIELD_LIMITS` |
| G2H2-4 | niskie | druga, słabsza reguła ważności IBAN | `EntryText::isIban()` (DH2-i); test z błędną sumą kontrolną |
| G2H2-5 | niskie | zrzut kodu operacji i `CamtParseResult` nie sprawdzane w H2W1-3 | dodane do `var_dump`/`print_r`; mutacja M11 wyłapana |
| G2H2-6 | niskie | pusta asercja (`null` wobec `null`) | usunięta |
| G2H2-7 | niskie | koperta kontraktu budowana trzy razy, brak `@return` | prywatne `envelope()` z typem |
| G2H2-8 | niskie | literały kodów odmów w testach | stałe `AccountModePolicy`, `AccountModeStore` |
| G2H2-9 | niskie | `var_export()`/`serialize()` pomijają `__debugInfo()` | opisane w klasie (to samo co numer rachunku wyciągu; czysta logika nie zna `var_export()`, test czystości); bez zmiany kodu |
| G2H2-10 | info | kody odmów nieopisane dla konsumenta; „wyjaśnione” nieodróżnialne | lista odmów w opisie `ReadContract`; DH2-h |
| G2H2-11 | info | koszt każdego wywołania | zdanie w opisie fasady („raz na żądanie”) |
| G2H2-12 | info | kolejność „prawo przed odczytem” niesprawdzona testem | asercje `no_right` dla obcego rachunku i rachunku `unset`; mutacja M12 wyłapana |
| G2H2-13 | info | podwójne wywołanie `ofDetail()` w teście | zmienna lokalna |

## 36. Przyrost H2b: zgodne rozszerzenie kontraktu odczytu 1 (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki.** Polecenie sesji głównej (zgłoszenie EntryReview H2b); podstawa: decyzja właściciela H2 W1 (`AGENTS.md` „Decyzje właściciela”, 2026-12-19) i słowa właściciela z 19.12.2026 („budujemy narzędzia uniwersalne a nie pod nas”). Specyfikacja EntryReview H2 (§4.1) i raport `2026-12-19-h2b.md` nie były dostępne w tej sesji (dołączenie repozytorium odrzucone); projekt wynika z listy pól w poleceniu. Bez schematu, bez podbicia wersji (0.1.0), bez nowych zależności. Gałąź `claude/fasada-v1-rozszerzenie`.

Przypadek użycia: moduł przeglądu zapisów (i każdy inny moduł tej samej instancji) dostaje z jednego przeliczenia nie tylko fakty pozycji banku (§35), ale też to, w jakim są stanie (para, brak, konflikt, wykluczona, wyjaśniona), skąd pochodzą (plik, wyciąg, wpis, szczegół), referencje z pliku potrzebne do podpowiedzi faktury (H2c), linie Dolibarra bez pozycji banku oraz decyzje ludzi, z których może się uczyć (H2d); a przed wywołaniem — listę rachunków i zakresów, o które w ogóle może zapytać.

### 36.1 Projekt

Zasada zgodności: **kontrakt zostaje w wersji 1.** Każde istniejące pole koperty i pozycji ma tę samą nazwę, kolejność, typ i znaczenie; nowe pola są dopisane **po** istniejących. Odmowa i rachunek bez plików mają nowe listy puste.

- **Koperta `positions()`** (nowe pola po `positions`): `ledgerLines`, `conflicts`, `ambiguous`, `decisions`.
- **Pozycja** (nowe pola po `pairState`):
  - `entryIdentity` (`?string`): tożsamość wpisu, do którego należy szczegół; dla wpisu `null`;
  - `source` (`{evidenceId, statementIndex, entryIndex, detailIndex}`): współrzędne źródła jak w rejestrze decyzji (W-5 B; plik = identyfikator dowodu); ten sam wpis w kilku plikach ma współrzędne pierwszego pliku przeliczenia (jak `BankPositions`);
  - `detailHash` (`?string`): skrót treści szczegółu (`BankPositions::detailHash()`); dla wpisu `null`;
  - `category`: dokładnie jedna z `pair`, `ambiguous`, `conflict`, `missing` (brak w Dolibarrze), `excluded`, `expanded` (wpis paczki zastąpiony w wyniku szczegółami), `in_entry` (szczegół paczki, którą wynik pokazuje jako jeden wpis); konflikty `stale_assignment` i `competing_assignment` opisują decyzję i kategorii nie zmieniają (jak w `MatchResult`);
  - `exclusionReason` (`?string`, kod silnika przy `excluded`), `flags` (`list<string>`: flagi silnika, w tym `explained`, `strong_id_contradiction`, `strong_id_repeated_no_candidate`, `batch_details_unusable`);
  - `pairBasis` (`?string`: `strong_id`, `attributes`, `manual`) i `pairKind` (`?string`: `paired_decided` — para potwierdzona decyzją w rejestrze; `paired_native` — para proponowana, której wszystkie linie są uzgodnione natywnie w Dolibarrze (`rappro`); `paired_proposed` — pozostałe propozycje); `null` bez pary;
  - `decisionIds` (`list<int>`): obowiązujące decyzje, które dotyczą pozycji (każdego typu, także `reject` i `explained`), rosnąco;
  - pola G-3 (H2c): `valueDate` (`?string`, `ValDt` wpisu), `reversal` (`bool`, `RvslInd` wpisu), `additionalInfo` (`?string`, `AddtlNtryInf` wpisu, tylko w pamięci), `structuredRef`, `structuredRefType` (`QRR`/`SCOR`), `invoiceRefToken`, `endToEndId` (`?string`). Szczegół: własne referencje, data waluty, storno i informacja dodatkowa wpisu. Wpis: referencje wspólne **wszystkich** jego szczegółów (każdy szczegół podaje tę samą wartość, inaczej `null`; dla wpisu z jednym szczegółem to wartości tego szczegółu; `structuredRef` i `structuredRefType` jako para; DH2b-b).
- **Linia Dolibarra** (`ledgerLines`, każda linia przeliczenia raz, rosnąco po identyfikatorze): `ledgerLineId`, `category` (`pair`, `ambiguous`, `conflict`, `missing` (brak na wyciągu), `in_transit`, `reconciled_elsewhere`, `excluded`), `amountMinor`, `operationDate`, `reconciledNatively` (`rappro`), `exclusionReason`, `flags`, `bankIdentities` (pozycje pary), `decisionIds`. Bez etykiety i notatki linii (konsument czyta je z Dolibarra).
- **Konflikty i grupy niejednoznaczne** (`conflicts`, `ambiguous`): rekordy silnika bez zmian (`type`, `bankIdentities`, `ledgerLineIds`, `attribute`, `deltaMinor`, `decisionId`; `bankIdentities`, `ledgerLineIds`).
- **Decyzje** (`decisions`, rosnąco po identyfikatorze): każda obowiązująca decyzja rachunku podana przeliczeniu: `decisionId`, `type`, `state` (`applied`; `conflict` — opisuje ją konflikt `stale_assignment` albo `competing_assignment`; `unplaced` — żadnej jej pozycji nie ma w zakresie albo nie da się jej wskazać), `bankIdentities` (tożsamości bieżącego przepisu), `ledgerLineIds`, `decidedAt`, `userId`, `note` (z historii rejestru; `null`, gdy historii nie podano).
- **Rachunki i zakresy:** `ReconcileReadApi::accounts()` → `{contractVersion, refusal, accounts}`; rachunek: `accountId`, `ref`, `label` (z Dolibarra), `refusal` (`?string`, odmowa odczytu zakresu tego rachunku) i `evidence`: wczytane pliki jak `EvidenceRegistry::loaded()` (`evidenceId`, `loadedAt`, `messageType`, `channel`, `statements` z maskowanym `statementId`, `dateFrom`, `dateTo`, `seq`). Tylko rachunki bieżącego podmiotu w trybie `reconcile`; prawo `reconcile` przed jakimkolwiek odczytem. Jedna reguła wyboru rachunków `reconcile` dla ekranu i fasady (`AccountModeStore::inMode()`).
- **Czystość i prywatność bez zmian (§35):** `ReadContract` pozostaje czystą projekcją; `ReconcileOutcome` niesie dodatkowo linie przeliczenia (`ledgerLines`, poza `toArray()`), żeby kontrakt znał `rappro`; fasada czyta historię rejestru (`DecisionRegister::history()`) i nic nie zapisuje ani nie loguje. Dane kontrahenta i treści z pliku (nazwa, tytuł, rachunek, kod, `additionalInfo`) tylko w pamięci; numery rachunku maskowane tam, gdzie §35 to robi (identyfikatory wyciągów w zakresach).

### 36.2 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| H2b-1 | Zgodność: istniejące pola koperty i pozycji mają te same nazwy, kolejność i wartości co w §35 (test H2W1-6 bez zmian wartości); nowe pola po istniejących; `VERSION` = 1; odmowa i brak plików z pustymi nowymi listami | J |
| H2b-2 | Kategoria każdej pozycji: para, niejednoznaczna, konflikt, brak, wykluczona (z powodem), wpis rozwinięty i szczegół w wpisie; konflikt decyzji (`stale_assignment`) nie zmienia kategorii; flagi z `explained` | J |
| H2b-3 | `entryIdentity`, `source` i `detailHash` zgodne z `BankPositions` i `EntryIdentity` dla wpisu i szczegółu paczki | J |
| H2b-4 | Pola G-3 wpisu i szczegółu: `valueDate`, `reversal`, `additionalInfo`, `structuredRef` + `structuredRefType` (QRR, SCOR), `invoiceRefToken`, `endToEndId`; wpis paczki z różnymi referencjami `null`, ze wspólną — ta wartość | J |
| H2b-5 | Linie: każda linia przeliczenia raz z kategorią (para, brak na wyciągu, w drodze, uzgodniona gdzie indziej, wykluczona z powodem, konflikt, niejednoznaczna), `reconciledNatively`, pozycje pary; konflikty i grupy z tożsamościami | J |
| H2b-6 | Rodzaj pary: `paired_decided` (decyzja), `paired_native` (`rappro` wszystkich linii propozycji), `paired_proposed`; `decisionIds` pozycji i linii; lista decyzji ze stanem `applied`, `conflict`, `unplaced` i danymi z historii | J |
| H2b-7 | Fasada na harnessie: `accounts()` — prawo przed odczytem (`no_right`), tylko rachunki `reconcile` bieżącego podmiotu z wczytanymi plikami i maskowanym identyfikatorem wyciągu; `positions()` z nowymi polami (kategoria, decyzja, `paired_decided`, linia bez pozycji, rodzaj `paired_native` po natywnym uzgodnieniu); bez zapisu (`InstanceSnapshot`, `FinancialSnapshot`) | I |
| H2b-8 | Prywatność: `additionalInfo` i pozostałe nowe pola nie trafiają do tabel modułu, notatek, logów (H2W1-9 rozszerzony o `accounts()` i `AddtlNtryInf`); `ReconcileOutcome::toArray()` i zrzut bez linii | I, J |
| H2b-9 | Ekran i fasada wybierają rachunki `reconcile` jedną regułą; fasada bez SQL i zapisu (`WritePathChokePointTest`) | J, K |

### 36.3 Decyzje sesji [do potwierdzenia]

- **DH2b-a** `paired_native` = para proponowana przez silnik, której wszystkie linie są już uzgodnione natywnie w Dolibarrze (`rappro`), czyli potwierdzona przez człowieka w rdzeniu, nie w rejestrze. Para z decyzją jest zawsze `paired_decided`, także po natywnym uzgodnieniu. Odrzucona alternatywa: `paired_native` = każda propozycja silnika (dla uczenia H2d byłaby to nauka na własnych zgadywaniach silnika); dla niej zostaje osobny rodzaj `paired_proposed`.
- **DH2b-b** Referencje wpisu paczki tylko wtedy, gdy **każdy** szczegół podaje tę samą wartość; inaczej `null`. Wspólna referencja wszystkich szczegółów jest prawdziwa dla całego wpisu, a wpis z jednym szczegółem dostaje jego referencje (jak silne identyfikatory silnika, §9.2). Ostrzej niż rachunek kontrahenta DH2-b (tam szczegóły bez rachunku są pomijane): referencja faktury jednego szczegółu przypisana całej paczce wskazałaby fakturę o innej kwocie. Odrzucone alternatywy: reguła DH2-b także dla referencji; „pierwsza niepusta”; zawsze `null` dla paczki.
- **DH2b-c** Szczegół dziedziczy `valueDate`, `reversal` i `additionalInfo` wpisu (ISO nie ma tych pól w `TxDtls` w używanym zakresie; data księgowania szczegółu już dziś jest datą wpisu). Odrzucona alternatywa: `null` dla szczegółu.
- **DH2b-d** Lista decyzji niesie notatkę człowieka (`note`), datę i użytkownika z historii rejestru: wyjaśnienie (`explained`) bez notatki nie uczy niczego. Notatka jest tekstem użytkownika Dolibarra, nie z pliku; jest już w tabeli i na ekranie dla tego samego prawa. Odrzucona alternatywa: tylko typ i strony decyzji.
- **DH2b-e** Linie w kontrakcie: wszystkie linie przeliczenia (także w parach), bez etykiety i notatki. Odrzucona alternatywa: tylko linie bez pozycji (konsument musiałby składać dwie listy, żeby znać stan każdej linii).
- **DH2b-f** `accounts()` zwraca odmowę odczytu zakresu na poziomie rachunku (`refusal` rachunku), a nie całej listy: jeden nieczytelny rachunek nie ukrywa pozostałych.
- **DH2b-g** Kategorie wpisu paczki `expanded` i szczegółu `in_entry` są częścią kontraktu, bo `BankPositions` (a więc `positions`) zawiera szczegóły każdej paczki, także gdy wynik pokazuje ją jako jeden wpis. Odrzucona alternatywa: pomijać takie pozycje (zmieniłoby to zawartość istniejącej listy, czyli kontrakt 1).
- **DH2b-h** Pozycja wyjaśniona decyzją ma teraz flagę `explained`, kategorię `missing` i identyfikator decyzji w `decisionIds`; to zgodne uzupełnienie DH2-h (tam: nieodróżnialna od pozycji bez pary), bez zmiany pól §35.
- **DH2b-i** `decisions` zawiera wszystkie obowiązujące decyzje rachunku, także spoza zakresu (stan `unplaced`), a ich identyfikatory są w `decisionIds` pozycji i linii, których dotyczą (G2H2b-14). Dla uczenia H2d pełna lista decyzji rachunku jest wartością; lista rośnie z historią rachunku. Odrzucona alternatywa: tylko decyzje dotyczące przeliczenia (konsument nie zobaczyłby decyzji z innych okresów bez osobnych wywołań).

### 36.4 Implementacja

- `Reconcile\ReadContract`: nowe pola pozycji po polach §35 (kolejność z `G3_FIELDS` dla pól G-3), listy `ledgerLines`, `conflicts`, `ambiguous`, `decisions` po `positions`; kategorie z list `MatchResult` (konflikty `ReconcileEngine::DECISION_CONFLICTS` pomijane), `expanded`/`in_entry` wyprowadzone jawnie (pozycja bez kategorii = `LogicException`, niezmiennik silnika), rodzaj pary, stan decyzji; `ReadContract::accounts()` dla fasady.
- `Reconcile\CommonValue` (`of()`: wspólna wśród podanych, DH2-b; `ofAll()`: wspólna wszystkich, DH2b-b); `CounterpartyAccount::common()` przez `of()`.
- `BankPositions`: fakty G-3 (wpis: data waluty, storno, `AddtlNtryInf`, referencje `ofAll()` szczegółów; szczegół: własne referencje i fakty wpisu), `entryIdentity()`, `__debugInfo()` bez faktów z pliku.
- `ReconcileOutcome::$ledgerLines` (linie podane silnikowi, poza `toArray()`), ustawiane w `ReconcileService::run()`.
- `DecisionRegister::resultWithHistory()` (jedno otwarcie rachunku, jeden odczyt historii dla przeliczenia i listy decyzji; `effectiveDecisions()` przyjmuje przeczytaną historię).
- `AccountModeStore::inMode()` (bez celów zmiany trybu, które liczy tylko `accounts()` dla ustawień), użyte w `reconcile.php` i w `ReconcileReadApi::accounts()`.
- Dokumentacja: `INSTALL.md` („Lesezugriff für andere Module”), `PERMISSIONS.md`, `ChangeLog.md` („Niewydane”).
- Testy: `tests/Unit/Reconcile/ReadContractExtensionTest.php` (9), `CommonValueTest.php` (3), `CounterpartyHintsTest::test_h2w1_6_read_contract` (pola v1 jako przedrostek, wartości bez zmian), `tests/Integration/ReconcileReadApiTest.php` (+2, H2W1-9 rozszerzony o `accounts()` i `AddtlNtryInf`).

### 36.5 Dowody Red i mutacje

- Red jednostkowy (przed kodem produkcyjnym): `vendor/bin/phpunit --filter ReadContractExtensionTest` — Tests: 7, Errors: 2 (`array_column()` na `null` zamiast `ledgerLines`; nieznana właściwość `ReconcileOutcome::ledgerLines`), Failures: 5 (brak nowych pól koperty i pozycji). Po modelu i kontrakcie: 1 porażka z oczekiwanego powodu w `CounterpartyHintsTest` (przypięte klucze koperty v1) — test zmieniony na „pola v1 jako przedrostek z tymi samymi wartościami” (H2b-1).
- Red integracyjny (stara fasada i kontrakt z `HEAD` podstawione na czas przebiegu): `run-integration.sh --filter ReconcileReadApiTest` — Tests: 5, Errors: 3 (`Call to undefined method …ReconcileReadApi::accounts()` ×2, `Undefined constant …ReadContract::PAIRED_NATIVE`).
- Mutacje (każda wyłapana, cofnięta z kopii): M1 `paired_native` bez `rappro`; M2 konflikty decyzji zmieniają kategorię (najpierw przeżyła — dopisana asercja kategorii pary z konkurującą decyzją 50); M3 referencje paczki przez `of()` zamiast `ofAll()` (po bramce 2: paczka z referencją części szczegółów); M4 `unplaced` pominięty; M5 linie w `toArray()`; M6 bez `entryIdentity`; M7 storno zgubione; M8 dodatkowe pole koperty; M13 szczegół bez faktów wpisu; M14 zrzut `BankPositions` z faktami; M15 `accounts()` bez kontroli prawa (harness).

### 36.6 Kryteria i dowody

| Id | Dowód |
| --- | --- |
| H2b-1 | `ReadContractExtensionTest::test_h2b_1_*`, `CounterpartyHintsTest::test_h2w1_6_read_contract` (wartości v1 bez zmian); M8 |
| H2b-2 | `test_h2b_2_*` (para, brak z `explained`, paczka rozwinięta i jej szczegóły, szczegół zerowy `excluded`, niezaksięgowany, paczka zwinięta, paczka bez kwot z `batch_details_unusable`, konflikt, niejednoznaczne, para z decyzją konkurującą); M2 |
| H2b-3 | `test_h2b_3_*`; M6 |
| H2b-4 | `test_h2b_4_*` (wpis z jednym szczegółem, storno, szczegół z faktami wpisu, paczka z różnymi, wspólnymi i częściowymi referencjami), `CommonValueTest` (3); M3, M7, M13 |
| H2b-5 | `test_h2b_5_*` (każda linia raz; para, natywna, brak, gdzie indziej, w drodze, przed okresem, zerowa, konflikt, niejednoznaczne; konflikty i grupy jak w silniku) |
| H2b-6 | `test_h2b_6_*` (rodzaje pary, `decisionIds` pozycji i linii, stany `applied`/`conflict`/`unplaced`, historia); M1, M4 |
| H2b-7 | `ReconcileReadApiTest::test_h2b_7_accounts_*` (prawo, tylko `reconcile` bieżącego podmiotu, zakres jak `loaded()`, bez numeru, `InstanceSnapshot`), `test_h2b_7_positions_*` (`paired_native` po natywnym uzgodnieniu, `explained` z notatką, linia bez pozycji, `paired_decided`, `FinancialSnapshot`); `test_h2b_7_accounts_and_scopes_shape`; M15 |
| H2b-8 | `test_h2w1_9_*` rozszerzony (`accounts()`, `AddtlNtryInf` poza tabelami, notatkami i logami), `test_h2b_8_*` (`toArray()` i zrzuty); M5, M14 |
| H2b-9 | `test_h2b_9_*` (ekran i fasada przez `inMode()`), `test_h2b_7_accounts_*` (lista = `inMode()`), `WritePathChokePointTest::test_h2w1_10_*` (fasada bez SQL i zapisu) |

### 36.7 Bramka 1 (sesja, od repozytorium na zewnątrz)

Istniejące pola kontraktu bez zmian nazw, kolejności i wartości (H2b-1). Kategorie z tych samych list co ekran (`MatchResult`), niezmiennik „jedna kategoria” wymuszony jawnie. Brak nowego SQL poza istniejącym odczytem `AccountModeStore` (zapytanie przeniesione bez zmian do `rows()`); fasada bez SQL i zapisu, prawo przed każdym odczytem w obu metodach, rachunek bieżącego podmiotu przez `inMode()` i `DolibarrLedger::open()`. Prywatność: `AddtlNtryInf` i fakty z pliku tylko w pamięci, zrzut `BankPositions` bez nich; identyfikatory wyciągów w `accounts()` z rejestru (maskowane jak na ekranie, UZG-63); notatka decyzji jest tekstem użytkownika (DH2b-d). Ścieżka importu i ekran bez zmian zachowania (pełne zestawy zielone). Bez wysokich i średnich.

### 36.8 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 772 zielonych, 9 pomijanych (760 + 12); `tests/harness/run-integration.sh` (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5, jako `www-data`) 129 zielonych (127 + 2), 0 deprecacji — oba po poprawkach bramki 2; `php -l` na `php:8.0-cli` każdego pliku PHP poza `vendor/`, `ebics/` i `docs/` czysto. Deskryptor, SQL, uprawnienia i wyzwalacze bez zmian, więc `upgrade.sh` nie dotyczy. Nieuruchomione: zestaw `ebics/` (bez zmian; CI), PostgreSQL (brak w harnessie), formater i analiza statyczna (brak w `composer.json`). Środowisko: obrazy harnessu z `mirror.gcr.io` (Docker Hub 429), `vendor/*/.git` usunięte (`proc_open` w kontenerze).

### 36.9 Bramka 2

Jeden recenzent Opus, tylko odczyt, na niezatwierdzonym diffie: 0 wysokich, 2 średnie, 10 niskich, 6 informacyjnych.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2H2b-1 | średnie | reguła `ofAll()` (DH2b-b) nietestowana; brak testu `CommonValue` | paczka z referencją części szczegółów, `CommonValueTest` (także para referencja–typ); M3 wyłapana |
| G2H2b-2 | średnie | dziedziczenie faktów wpisu przez szczegół sprawdzane tylko na wartościach domyślnych | paczka z datą waluty, storno i `AddtlNtryInf`, asercja na szczególe; M13 |
| G2H2b-3 | niskie | kolejność pól G-3 z kolejności wstawiania, nie ze stałej | budowa w kolejności `G3_FIELDS` |
| G2H2b-4 | niskie | dwa otwarcia rachunku i dwa odczyty historii na wywołanie | `DecisionRegister::resultWithHistory()` |
| G2H2b-5 | niskie | `inMode()` liczy cele zmiany trybu dla każdego rachunku | wspólny `rows()`; cele tylko w `accounts()` (ustawienia) |
| G2H2b-6 | niskie | martwe gałęzie dla linii spoza wejścia | usunięte, niezmiennik w komentarzu |
| G2H2b-7 | niskie | `expanded` jako cichy zapas dla „bez kategorii” | jawne wyprowadzenie, inaczej `LogicException` |
| G2H2b-8 | niskie | zbędne `require_once PriorAssignment.php` | usunięte |
| G2H2b-9 | niskie | nieaktualne zdania w opisie fasady | poprawione (teksty z pliku, „wszystkie listy puste”) |
| G2H2b-10 | niskie | odwołanie do DH2-h zamiast DH2b-h | poprawione |
| G2H2b-11 | niskie | brak przypadków flag innych niż `explained` i powodu szczegółu zerowego | `batch_details_unusable`, szczegół zerowy `excluded`, linie bez flag |
| G2H2b-12 | info | powtórzona pusta koperta | wartości domyślne `envelope()` |
| G2H2b-13 | info | utracony typ kształtu pozycji w `@return` | kształt pozycji, linii, konfliktu i decyzji |
| G2H2b-14 | info | `decisions` z decyzjami spoza zakresu | DH2b-i [do potwierdzenia], zdanie w opisie klasy |
| G2H2b-15 | info | kolejność DH2b; status i dokumenty stanu | poprawione |
| G2H2b-16 | info | podwójna pusta linia w `ChangeLog.md` | poprawione |
| G2H2b-17 | info | zrzut `BankPositions` z tekstami z pliku | `__debugInfo()` bez faktów; M14 |
| G2H2b-18 | info | test „jednej reguły” po tekście źródła kruchy | zostaje obok dowodu integracyjnego (`$expected === $ids`) |

### 36.10 Pola kontraktu 1 po rozszerzeniu (do K1 §4a)

`ReconcileReadApi::positions(int $accountId, ?array $evidenceIds = null)`, `CONTRACT_VERSION` = 1. Pola §35 bez zmian; §36 dopisane po nich.

| Pole | Od | Typ | Źródło i reguła |
| --- | --- | --- | --- |
| `contractVersion` | §35 | int | 1 |
| `refusal` | §35 | ?string | `no_right`, `account_unavailable`, `not_reconcile_mode`, `unreadable`, kody rejestru i przeliczenia; wtedy wszystkie listy puste |
| `positions[]` | §35 | lista | pozycje banku przeliczenia (plik, wyciąg, wpis, szczegół) |
| `.bankIdentity`, `.level` | §35 | string | tożsamość `EntryIdentity`; `entry`/`detail` |
| `.amountMinor`, `.currency`, `.bookingDate` | §35 | int, string, string | kwota ze znakiem w jednostkach minimalnych; data księgowania wpisu |
| `.counterpartyName` | §35 | string | kontrahent pozycji według kierunku (`Dbtr\|Cdtr/Pty/Nm` albo `Nm`), bez niego zlecający (`InitgPty/Pty/Nm`), inaczej pusta; wpis paczki: pierwszy z jej szczegółów (§41); tylko w pamięci (W-7) |
| `.remittanceText` | §35 | string | z pliku, tylko w pamięci (W-7) |
| `.counterpartyAccount` | §35 | ?{iban, otherId} | `RltdPties/{Dbtr\|Cdtr}Acct/Id` według kierunku; wpis: wspólny szczegółów, które go podają |
| `.bankTransactionCode` | §35 | ?{domain, family, subFamily, proprietary, proprietaryIssuer} | `BkTxCd`; szczegół bez własnego: kod wpisu |
| `.ledgerLineIds`, `.pairState` | §35 | list<int>, ?string | linie pary; `proposed`/`confirmed`/null |
| `.entryIdentity` | §36 | ?string | wpis szczegółu; wpis: null |
| `.source` | §36 | {evidenceId, statementIndex, entryIndex, detailIndex} | współrzędne pierwszego pliku przeliczenia |
| `.detailHash` | §36 | ?string | `BankPositions::detailHash()`; wpis: null |
| `.category` | §36 | string | `pair`, `ambiguous`, `conflict`, `missing`, `excluded`, `expanded`, `in_entry` |
| `.exclusionReason` | §36 | ?string | `not_booked`, `currency_mismatch`, `zero_amount` |
| `.flags` | §36 | list<string> | `explained`, `strong_id_contradiction`, `strong_id_repeated_no_candidate`, `batch_details_unusable` |
| `.pairBasis` | §36 | ?string | `strong_id`, `attributes`, `manual` |
| `.pairKind` | §36 | ?string | `paired_decided`, `paired_native` (`rappro` wszystkich linii propozycji), `paired_proposed` |
| `.decisionIds` | §36 | list<int> | obowiązujące decyzje dotyczące pozycji |
| `.valueDate`, `.reversal`, `.additionalInfo` | §36 (G-3) | ?string, bool, ?string | `ValDt`, `RvslInd`, `AddtlNtryInf` wpisu (szczegół: wpisu); `additionalInfo` tylko w pamięci |
| `.structuredRef`, `.structuredRefType` | §36 (G-3) | ?string | `RmtInf/Strd/CdtrRefInf/Ref`, typ `QRR`/`SCOR`; wpis: wspólne wszystkich szczegółów (para) |
| `.invoiceRefToken` | §36 (G-3) | ?string | Swico S1 `/10/`; wpis jak wyżej |
| `.endToEndId` | §36 (G-3) | ?string | `Refs/EndToEndId`; wpis jak wyżej |
| `ledgerLines[]` | §36 | lista | `ledgerLineId`, `category` (`pair`, `ambiguous`, `conflict`, `missing`, `in_transit`, `reconciled_elsewhere`, `excluded`), `amountMinor`, `operationDate`, `reconciledNatively`, `exclusionReason` (`zero_amount`, `before_period`, …), `flags`, `bankIdentities`, `decisionIds` |
| `conflicts[]` | §36 | lista | `type`, `bankIdentities`, `ledgerLineIds`, `attribute`, `deltaMinor`, `decisionId` (jak silnik) |
| `ambiguous[]` | §36 | lista | `bankIdentities`, `ledgerLineIds` |
| `decisions[]` | §36 | lista | `decisionId`, `type`, `state` (`applied`, `conflict`, `unplaced`), `bankIdentities`, `ledgerLineIds`, `decidedAt`, `userId`, `note` |

`ReconcileReadApi::accounts()` (§36): `{contractVersion, refusal, accounts[]}`; rachunek: `accountId`, `ref`, `label`, `refusal`, `evidence[]` (`evidenceId`, `loadedAt`, `messageType`, `channel`, `statements[]`: `statementId` maskowany, `dateFrom`, `dateTo`, `seq`).

## 37. Przyrost porządkowy: minimalny Dolibarr 23.0 i testy integracyjne w CI (2026-12-24, tryb max, `standard`)

Polecenie sesji głównej według jej decyzji z 2026-12-24 (`AGENTS.md`, Decyzje właściciela): (2) minimalny Dolibarr 23.0 we wszystkich miejscach, (3) testy z harnessu w CI. Poza zakresem: ścieżka zapisu, klucz importu, schemat, wersja, wydanie, zależności, licencja, numer modułu, B-4. **Minimum zmienione tego samego dnia na 24.0.2 w §38, bo rdzeń w 23.0.3, 24.0.0 i 24.0.1 nie zaznacza linii z odsyłacza 2F; wartości 23.0 niżej są historią.**

### 37.1 Znaczenie pola w Dolibarrze 24.0.4

- `DolibarrModules::$need_dolibarr_version` (`null|int[]`, „Minimum version of Dolibarr required by module”) czyta tylko `activateModule()` w `core/lib/admin.lib.php`: `versioncompare(versiondolibarrarray(), $need) < 0` daje błąd `ErrorModuleRequireDolibarrVersion` i powrót przed `init()`. Wartość, która nie jest tablicą, wyłącza kontrolę. W `admin/modules.php` i w `DolibarrModules` pole występuje tylko w zakomentowanych wierszach.
- Skutek: `array(23, 0)` odmawia aktywacji poniżej 23.0.0, także wersjom alfa, beta i RC 23.0.0 (człony ujemne w `versioncompare()`). Moduł już aktywny działa dalej, bo pole nie jest sprawdzane przy zwykłym żądaniu.
- `build/module_descriptor.json` (`dolibarr_min`) nie jest czytany przez Dolibarra; to opis paczki wydania.

### 37.2 Kryteria i dowody

| Kryterium | Dowód |
| --- | --- |
| MD-1: deskryptor deklaruje minimum 23.0; ta wersja Dolibarra przechodzi, starsza główna nie | `DescriptorTest::test_declared_minimum_dolibarr_is_what_activation_checks` (harness, funkcje rdzenia) |
| MD-2: każde miejsce, które podaje minimum (przewodniki `*.md`, `langs/*`, `build/module_descriptor.json`), podaje wartość z deskryptora; pięć miejsc musi ją podawać | `tests/Unit/MinimumDolibarrTest.php` (3 testy; rozpoznawane zapisy opisuje wzorzec w teście) |
| MD-3: aktywacja i ponowna aktywacja na 24.0.4 | `up.sh` (`install-module.php`), `AccountModeStoreTest::test_2a1_reactivation_is_safe_and_keeps_modes`, `upgrade.sh`; próba przez ekran modułów po HTTP (wyłączony, kliknięte „Aktywuj”, aktywny) |
| MD-4: odmowa na starszym Dolibarrze | próba jednorazowa na harnessie z `DOL_VERSION` = `22.0.4`: „this module requires Dolibarr version 23.0 or higher”, `nbmodules` 0, moduł wcześniej aktywny pozostał aktywny |
| MD-5: obecny kod na 23.0 | pełny zestaw integracyjny na obrazie 23.0.3 (PHP 8.2): 127 z 130 zielonych, 3 czerwone z jednego powodu, opisanego w §37.5 |
| CI-1: zadanie `integration` uruchamia `up.sh` i `run-integration.sh` bez sekretów, z `contents: read` i limitem 20 minut; istniejące zadania bez zmian | przebieg CI na gałęzi (§37.6) |
| CI-2: CI biegnie na gałęziach `claude/**`; nowszy push anuluje starszy przebieg gałęzi, przebiegi na `main` nie są anulowane | wyzwalacz i `concurrency` w `ci.yml`; przebieg na gałęzi (§37.6) |

Red: bez pola oba testy jednostkowe upadają na „the descriptor declares need_dolibarr_version”, integracyjny na „null is of type array”; po deklaracji jednostkowe upadają na `16.0.0` w `SETUP_GUIDE.md` i w `module_descriptor.json`. Mutacje: minimum 25.0 w deskryptorze (testy jednostkowe i `DescriptorTest` czerwone), 22.0 w `INSTALL.md` (test jednostkowy czerwony).

### 37.3 Przegląd `SETUP_GUIDE.md`

| Twierdzenie | Stan w kodzie | Zmiana |
| --- | --- | --- |
| Brak zębatki naprawia wyłączenie i włączenie modułu, które „rejestruje” stronę | `admin/modules.php` czyta `config_page_url` z klasy przy każdym wyświetleniu i pokazuje zębatkę tylko dla modułu aktywnego (sprawdzone po HTTP) | opis i kroki: aktywować moduł, sprawdzić pliki |
| Strona pokazuje wersję 0.0.10 | strona nie pokazuje wersji | usunięte, wskazana lista modułów |
| Ustawienia: rozmiar, kodowania, separator | strona ma też podział opłat i tryb każdego rachunku | dopisane |
| „Setup → Tools → Clear cache” | takiego menu nie ma w 24.0.4 (`eldy.lib.php`) | usunięte |
| Dolibarr 16.0.0 (2 miejsca) | 23.0 | poprawione, opisana odmowa aktywacji |

README i INSTALL: „getestet auf 23.0.3 und 24.0.4” (24.0.4 to wersja harnessu).

### 37.4 Decyzje

- **CI na gałęziach `claude/**` na stałe:** decyzja sesji głównej z 2026-12-24 z upoważnienia właściciela, do jego wglądu. Powód: praca trafia na `main` bez pull requestów, więc bez tego nowe zadanie CI byłoby pierwszy raz sprawdzone na `main`. Warunki: `contents: read`, bez sekretów, bez `pull_request_target`, limit czasu zadania, anulowanie starszych przebiegów tylko na gałęziach.
- MD-a **[do potwierdzenia]**: `main` dostaje osobną grupę współbieżności na przebieg (`run_id`). Odrzucone: `cancel-in-progress: false` dla `main`, bo GitHub nadal anuluje przebieg oczekujący w grupie, gdy przyjdzie następny.
- MD-b **[do potwierdzenia]**: `dolibarr_min` zapisane jako `23.0`, tak jak w przewodnikach (było trzyczłonowe), żeby test porównywał jeden zapis.

### 37.5 Znaleziska poboczne (rozstrzygnięte w §38, poza stroną ustawień i `AGENTS.md`)

- `build/module_descriptor.json`: `dolibarr_max` 24.0.0 jest niższe niż sprawdzane 24.0.4, a listy praw i menu nie mają pozycji `reconcile` i `ebics_fetch`.
- `PERMISSIONS.md` radzi tymczasowo wyłączyć kontrolę uprawnień w `import.php`; rekomendacja: usunąć tę radę.
- Strona ustawień opisuje w pomocy i funkcjach tylko CSV, choć import czyta też camt.053.
- **Dolibarr 23.0.3 nie zaznacza linii z odsyłacza 2F.** `compta/bank/bankentries_list.php` (`:1489`, `:1931`) sprawdza zmienną `$tmparray`, której nigdzie nie ustawia; 24.0.4 sprawdza `$rowids`. Żaden adres tego nie obejdzie (`rowid[<id>]=<id>` sprawdzone, też bez skutku). Na 23.0.3 upadają `NativeConfirmationPageTest::test_2f4_…`, `::test_2f5_line_reconciled_under_another_number_…` i `ReconcileAcceptanceTest::test_r2b1_…`; reszta, w tym natywne „Uzgodnij” i import, jest zielona. Skutek: lista otwiera się z filtrem i numerem, ale bez zaznaczenia; nic nie zostaje zaznaczone błędnie. (Opis w `INSTALL.md` usunięty w §38 razem z obsługą 23.0.) Propozycja osobnego przyrostu: na takim rdzeniu pokazać listę linii do zaznaczenia, jak powyżej progu `MAX_TICKED_ROWS`; dopiero potem macierz CI z 23.0.3, bo dziś byłaby czerwona, a testów nie pomijamy. Inne wydania 23.0.x nie były sprawdzane; ten sam błąd mają 24.0.0 i 24.0.1 (§38.1).
- `AGENTS.md`, „Weryfikacja specyficzna”, nadal mówi, że harness integracyjny jest „do zbudowania”; zasady zmienia właściciel.

### 37.6 Kontrole i bramki

Kontrole lokalne: `vendor/bin/phpunit` (PHP 8.3) 775 testów, 9 pomijanych bez schematów ISO 20022; harness 24.0.4 (MariaDB 11.4, PHP 8.5) 130 zielonych; `upgrade.sh` z `v0.0.18` (52 asercje) i `5c03cb2` (46) zielony; `php -l` na `php:8.0-cli` czysto. Nieuruchomione: zestaw `ebics/` lokalnie (CI), PostgreSQL, analiza statyczna i formater (brak w `composer.json`). CI na gałęzi: przebieg 51640158547 dla `5cacafe` (wyzwolony pushem na `claude/**`, bez pull requestu) zielony, 6 z 6 zadań; `integration` 130 zielonych, 2 minuty (dowód CI-1 i wyzwalacza z CI-2).

Bramka 1 (sesja): ścieżka zapisu, klucz importu, schemat, prawa i menu nietknięte; hasła harnessu wyłącznie testowe, kontenery bez portów na hoście; zadania `lint`, `test` i `ebics` bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 7 niskich, 5 informacyjnych.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2MD-1 | średnie | dokument stanu, indeks i starsze sekcje mówiły „nie są w CI” i „rozjazd do decyzji” | poprawione |
| G2MD-2 | średnie | minimum 23.0 niesprawdzone na 23.0 dla obecnego kodu | sprawdzone na 23.0.3 (MD-5); błąd rdzenia opisany w §37.5 |
| G2MD-3 | niskie | odsyłacze do nieistniejącego §37.6 | ta sekcja |
| G2MD-4 | niskie | „Clear cache” także w `PERMISSIONS.md` | usunięte |
| G2MD-5 | niskie | aktualizacja według INSTALL wyłączy moduł na starszym Dolibarrze bez możliwości włączenia | ostrzeżenie w `INSTALL.md` i `ChangeLog.md` |
| G2MD-6 | niskie | wzorzec testu pomijał „ab”, `>=`, „neuer”, wersję bez kropki | rozszerzony, z testem wzorca |
| G2MD-7 | niskie | wzorzec brał „(geprüft mit Dolibarr 24.0.4)” za minimum | poprawione, z testem wzorca |
| G2MD-8 | niskie | powielony test ponownej aktywacji | usunięty, dowód w `AccountModeStoreTest` |
| G2MD-9 | niskie | logi harnessu w CI mylące i bez bazy | krok tylko po próbie startu, dłuższy log, log MariaDB |
| G2MD-10 | info | asercja zakładała drugi człon minimum równy 0 | poprawione |
| G2MD-11 | info | limit czasu ma tylko nowe zadanie | zostaje: istniejące zadania poza zakresem |
| G2MD-12 | info | gałąź z otwartym pull requestem uruchomi CI dwa razy | zostaje: praca idzie bez pull requestów |
| G2MD-13 | info | sprzeczne zdanie w §23.6 | poprawione |
| G2MD-14 | info | nieaktualne zdanie w `AGENTS.md` | do właściciela (§37.5) |

## 38. Dopisek do §37: minimum 24.0.2, opis wydania, diagnostyka uprawnień (2026-12-24, tryb max, `standard`)

Decyzje sesji głównej z 2026-12-24 (do wglądu właściciela, `AGENTS.md`) na pytania z §37.5: (a) minimum 24.0 zamiast 23.0, bez obejścia błędu rdzenia; po sprawdzeniu, że 24.0.0 ma ten sam błąd, druga decyzja: 24.0.2 (§38.1); (b) `dolibarr_max` 24.0.4 oraz brakujące prawa i menu w `build/module_descriptor.json`; (c) `PERMISSIONS.md` bez rady o wyłączaniu kontroli uprawnień; (d) zdanie o harnessie w `AGENTS.md` zostaje właścicielowi, a osobna grupa współbieżności na `main` (MD-a) jest przyjęta.

### 38.1 Dlaczego 24.0.2 i kto czyta `dolibarr_max`

| Dolibarr | `bankentries_list.php` | Pełny zestaw integracyjny |
| --- | --- | --- |
| 23.0.3 | nieustawiona `$tmparray` | 127 ze 130, 3 czerwone (§37.5) |
| 24.0.0 | nieustawiona `$tmparray` | 128 ze 131, te same 3 czerwone |
| 24.0.1 | nieustawiona `$tmparray` | nieuruchomiony |
| **24.0.2** | `$rowids`, naprawione | **131 zielonych** |
| 24.0.3 | `$rowids` | nieuruchomiony |
| 24.0.4 | `$rowids` | 131 zielonych (harness i CI) |

Od §38.4 CI uruchamia zestaw na 24.0.2 i 24.0.4.

Plik `build/module_descriptor.json` nie jest czytany ani przez Dolibarra 24.0.4, ani przez `release.yml` (ten tylko wstawia wersję). Pola o tych samych nazwach czyta w rdzeniu lista sklepów (`admin/remotestore/class/externalModules.class.php:484-513`), ale z danych sklepu: poniżej `dolibarr_min` „zgodny po aktualizacji”, `dolibarr_max` nie niższe od bieżącej wersji „zgodny”, powyżej „niezgodny”. Przy tym znaczeniu dawne 24.0.0 oznaczałoby moduł jako niezgodny z 24.0.4. Wartość oznacza najnowszą sprawdzoną wersję, więc rośnie razem z obrazem harnessu.

### 38.2 Kryteria i dowody

| Kryterium | Dowód |
| --- | --- |
| MD-6: wszystkie miejsca podają 24.0.2 | `MinimumDolibarrTest` (źródłem jest deskryptor) |
| MD-7: „getestet auf” podaje minimum i wersję harnessu, `dolibarr_max` wersję harnessu | `MinimumDolibarrTest::test_tested_versions_are_the_minimum_and_the_one_the_harness_runs` (obraz z `harness.env`); pełny zestaw na obu (§38.1) |
| MD-8: opis wydania ma te same prawa (numer, opis, wartość domyślna) i menu co deskryptor | `DescriptorTest::test_release_descriptor_matches_the_descriptor` |
| MD-9: diagnostyka w `PERMISSIONS.md` zgodna z rdzeniem | `user/perms.php` (prawa tylko aktywnych modułów, przełącznik działa od razu, prawo z grupy jako „geerbt”), `User::create()` → `set_default_rights()` (domyślne tylko dla nowych użytkowników), deskryptor (menu importu bez warunku), `import.php:63` |

Red: po zmianie deskryptora na 24.0 test minimum upadł na `README.md` (23.0) i na `dolibarr_min`, test wersji na `dolibarr_max` 24.0.0, test praw i menu na braku 104002 i 104003; po zmianie na 24.0.2 test minimum znowu upadł na `README.md` i `dolibarr_min` (24.0).

Decyzja MD-c **[do potwierdzenia]**: pole `perm` nowych praw w opisie wydania ma odczyt i zapis bez usuwania, jak istniejące prawo importu; deskryptor nie ma odpowiednika, więc test go nie porównuje.

### 38.3 Kontrole i bramki

Kontrole lokalne: `vendor/bin/phpunit` (PHP 8.3) 776 testów, 9 pomijanych bez schematów ISO 20022; pełny zestaw integracyjny na 24.0.4 i 24.0.2 po 131 zielonych; `upgrade.sh` z `v0.0.18` zielony; `php -l` na `php:8.0-cli` czysto. Nieuruchomione: PostgreSQL, zestaw `ebics/` lokalnie (CI), analiza statyczna i formater (brak). CI: wynik przebiegu podaje raport do sesji głównej.

Bramka 1 (sesja): ścieżka zapisu, klucz importu, schemat, prawa i menu deskryptora bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt, przed zmianą 24.0 → 24.0.2): 0 wysokich, 1 średnie, 7 niskich, 4 informacyjne.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2MD2-1 | średnie | diagnostyka EBICS pomijała prawo `reconcile` | poprawione w `PERMISSIONS.md` i `INSTALL.md` |
| G2MD2-2, -3 | niskie | brak przypadku prawa z grupy i praw administratora | dopisane |
| G2MD2-4 | niskie | menu importu zależy od menu Bank | dopisane |
| G2MD2-5 | niskie | ścieżka „Setup → Users & Groups → Permissions” nie istnieje w 24.0.4 | poprawiona według `eldy.lib.php` i `usergroups.lib.php` |
| G2MD2-6 | niskie | raport dnia nieaktualny | dopisek w raporcie |
| G2MD2-7 | niskie | `picto` i `dirs` opisu wydania inne niż w deskryptorze, `phpmin` bez testu | poprawione w §38.4, pod testem |
| G2MD2-8 | niskie | trzykrotne wczytanie JSON | pomocnik `tests/Support/ReleaseDescriptor.php` |
| G2MD2-9 | info | minimum 24.0 sprawdzone tylko na 24.0.4 | sprawdzone: 24.0.0 ma błąd, stąd 24.0.2 |
| G2MD2-10 | info | `dolibarr_max` zestarzeje się przy 24.0.5 | świadomie, zdanie wyżej |
| G2MD2-11 | info | opisy klas testów i zdanie w §37.5 | poprawione |
| G2MD2-12 | info | test nie porównuje nazw praw | opisane w MD-8 |

### 38.4 Domknięcie: macierz CI i reszta opisu wydania

Polecenie sesji głównej z 2026-12-24. Zadanie `integration` biegnie na 24.0.2 (minimum) i 24.0.4 (obraz harnessu); `MinimumDolibarrTest` porównuje macierz z deskryptorem i `harness.env`. W `build/module_descriptor.json` `picto` i `dirs` są jak w deskryptorze, a `DescriptorTest::test_release_descriptor_matches_the_descriptor` obejmuje je razem z `phpmin`, prawami i menu. Red: brak wersji w zadaniu CI; `generic` zamiast ikony modułu, potem `/bankimport` zamiast `/bankimport/evidence` (druga różnica za pierwszą asercją).

Bramka 1 (sesja): kod modułu bez zmian. Bramka 2 nieuruchomiona: zmiana mechaniczna (konfiguracja CI, opis wydania, testy), nie zmienia zachowania, a `AGENTS.md` wymaga dwóch przeglądów dla commitów zmieniających zachowanie.

---

## 39. Przyrost wydajności: silnik, zakres i ekran przy latach plików (2026-12-25, tryb max, `deep`)

Zlecenie właściciela z 2026-12-24 (poprawki po przeglądach w osobnych sesjach), zgłoszenia WY-1, WY-2 i WY-4…WY-7 przeglądu `a29e490`. Bez zmian schematu, zapisu do tabel banku i płatności, klucza importu, wyniku dopasowania, znaczenia rejestrów, wersji i zależności. Kontrakt odczytu 1 bez zmian; zakres domyślny ekranu (D2E-c) zmienił dopiero krok 4 za osobną zgodą (§39.5). Poza zakresem: WY-3 (skan `llx_bank` przy imporcie).

Zgłoszenia przeglądu, do których odsyła kod i testy:

- **WY-1**: silnik szukał linii po samej kwocie i liczył skrót wyciągu przy każdym porównaniu sortowania.
- **WY-2**: „przyjmij wszystkie” kończyło się błędem 500 w połowie, bo każda para przelicza zakres od nowa.
- **WY-4, WY-5**: zakres jako lista `evidence[]` w adresie i w każdym formularzu: błąd 414 od około 400 plików, strona do setek MB.
- **WY-6**: wiele równych wpłat jednego dnia bez identyfikatorów zajmowało pamięć z kwadratem ich liczby.
- **WY-7**: wiersz rachunku zablokowany przez całe przeliczenie zakresu; skraca to WY-1.

### 39.1 Dane i pomiary

Dane fikcyjne: 1825 dziennych plików camt.053 (5 lat) po 5 wpisów (A5, 8773 linie Dolibarra) i po 27 wpisów (A27, 47 258 linii); co piąta kwota z pięciu stałych cen. Harness: Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5.14, `memory_limit` 256M, `max_execution_time` 30 s w Apache; pomiar wprost na klasach z limitem 4 GB. „Przed” to `e9e8600`. Szybkość maszyny wahała się między seriami (`e9e8600` dla A5: od 2,3 do 3,3 s), stąd zakresy po zmianie; stosunek starego i nowego kodu w jednej serii jest stały.

| Pomiar | Przed | Po |
| --- | --- | --- |
| przeliczenie A27 | 33,8 s, szczyt pamięci 471 MB | 7,5–9,9 s, 471 MB |
| decyzja (blokada wiersza rachunku, WY-7) A27 | 36,4 s | 8,2–10,2 s |
| przeliczenie A5 | 2,26 s, szczyt 102 MB | 1,5–2,5 s, 106 MB |
| decyzja A5 | 2,32 s | 1,6–2,3 s |
| 625 równych wpłat jednego dnia bez identyfikatorów (silnik) | 1,29 s, +324 MB | 0,02 s, +2 MB (2500 wpłat: 0,05 s, +8 MB) |
| strona, 390 plików A5 w adresie | 200, 67 MB | adres 76 znaków dla dowolnej liczby kolejnych plików (krok 3) |
| strona, 420 plików A5 w adresie | 414 | jak wyżej |
| strona A5, wszystkie pliki | 3,6 s, 14 MB, 14 791 formularzy | 2,0–2,4 s, 0,33 MB, 196 formularzy (krok 3) |
| strona A27, jeden rok (365 plików) | 5,7 s, 303 MB, 15 209 formularzy | 1,5–2,1 s, 0,39 MB |
| strona A27, 940 plików | 414 | 3,9 s, 0,38 MB |
| strona A27, wszystkie pliki | urwana (koniec pamięci), kod 200 | odmowa `scope_too_large` po 0,3 s, lista plików widoczna (krok 2) |
| „przyjmij wszystkie” A5 | 500 po 30,5 s, 8 zapisanych decyzji | przekierowanie po 22,5 s, 9 decyzji i komunikat o reszcie (krok 2) |

### 39.2 Krok 1: silnik (WY-1, WY-6, WY-7)

**Status: zrobiony 2026-12-25, obie bramki.**

| Kryterium | Dowód |
| --- | --- |
| 39-1 (WY-1, WY-7): linie szukane według kwoty i dnia, tylko w oknie R6; klucz wyciągu liczony raz; wynik identyczny | `ReconcileEngineIndexTest::test_wy1_results_*`: 400 losowych wejść z ziarna (`MatchScenario`: remisy, grupy niejednoznaczne, granice okna i dzień za nią, okresy ze zmianą czasu w marcu i październiku, paczki, powtórzone identyfikatory, linie obce, nakładające się eksporty, decyzje, w tym odrzucenia prawdziwych kandydatów) porównane ze skrótami wyniku algorytmu z `e9e8600`; czas według tabeli §39.1 |
| 39-2 (WY-6): równe wpłaty jednego dnia zajmują pamięć liniowo, wynik bez zmian | `test_wy6_many_equal_payments_*` (625 × 625, osobny proces), `test_wy6_a_rejected_pair_*` |

- Linia bez identyfikatorów o równej kwocie w oknie jest zawsze kandydatem (poza parą odrzuconą), więc silnik nie rozwija takich par: dzień jest jednym węzłem grafu między pozycjami i liniami, a spójne składowe są te same. Wyjątek: pozycja z odrzuconą linią danego dnia ma pary z pozostałymi liniami tego dnia (koszt: pozycje z odrzuceniem × linie dnia; przy pojedynczych odrzuceniach bez znaczenia).
- Linie z identyfikatorami są nadal porównywane pojedynczo: tylko one dają konflikty, sprzeczności i pary po identyfikatorze. Dziś klej ich nie podaje (E13); przyrost E13 musi zmierzyć wiele równych linii z tym samym identyfikatorem, bo tam pary nadal się rozwijają.
- Red: `test_wy6_many_equal_payments_*` przed zmianą `Failed asserting that 324507728 is less than 50331648`; `test_wy1_lines_before_the_period_raise_no_deprecation` na PHP 8.5 `Failed asserting that two arrays are identical` (deprecacja klucza `null`, G39-1). `test_wy1_results_*` to test charakteryzujący (zielony przed zmianą); pierwszą wersję poprawki odrzucił, bo pozycja sparowana po identyfikatorze zostawała w grupie.
- Porównanie jednorazowe starej i nowej klasy na tych samych obiektach: 69 000 losowych wejść i pełne dane w kształcie A27, a po poprawkach bramki 2 dalsze 32 000 wejść: bez różnicy.

Kontrole: `vendor/bin/phpunit` (PHP 8.3) 869 zielonych, 9 pomijanych; `tests/harness/run-integration.sh` (24.0.4) 170 zielonych; `php -l` na PHP 8.0 dla zmienionych plików czysto. Schemat, deskryptor i zapisy bez zmian, więc `upgrade.sh` nie dotyczy tego kroku.

Bramka 1 (sesja): wynik, tabele i kontrakt odczytu bez zmian; decyzje nadal pod blokadą i ze świeżym przeliczeniem. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 3 średnie, 5 niskich, 3 informacyjne; żadnego wejścia z innym wynikiem.

| Zgłoszenie | Waga | Status |
| --- | --- | --- |
| G39-1: `null` jako klucz tablicy w `orderOf()`, deprecacja na PHP 8.5 | średnia | poprawione, Red na harnessie |
| G39-2: przy wielu odrzuceniach pamięć nie jest liniowa, a opis tego nie mówił | średnia | opis w kodzie i wyżej; zachowanie zostaje (przypadek rzadki) |
| G39-3: liczby z dziennika zmian bez dowodu „po” | średnia | poprawione, tabela §39.1 |
| G39-4: test pamięci zależny od szczytu wcześniejszych testów | niska | poprawione, osobny proces |
| G39-5: test wzorcowy nie sprawdzał pokrycia odrzuceń, sprzeczności i linii wykluczonych | niska | poprawione, generator i liczniki; skróty policzone od nowa starym algorytmem |
| G39-6: brak polecenia odtworzenia skrótów i wskazówki przy błędzie | niska | poprawione |
| G39-7: kody WY-* nigdzie nieopisane, WY-7 bez kryterium | niska | poprawione |
| G39-8: zbędna złożoność w `candidates()` | niska | poprawione |
| G39-9: linie z identyfikatorami nadal dają iloczyn | informacja | zapisane jako warunek E13 |
| G39-10: ziarno globalnego generatora zostawało po teście | informacja | poprawione |
| G39-11: dokumenty stanu | informacja | uzupełnione |

### 39.3 Krok 2: czas, pamięć i trwałość archiwum (WY-2, WY-4)

**Status: zrobiony 2026-12-25, obie bramki.**

| Kryterium | Dowód |
| --- | --- |
| 39-3 (WY-2): „przyjmij wszystkie” kończy się przed limitem czasu PHP; każda zapisana decyzja jest kompletna, a ekran podaje liczbę pozostałych par | `TimeBudgetTest`; `DecisionRegisterTest::test_wy2_*` (zegar testu: 3 z 4 par, każda ze stroną banku i linią, powtórzenie kończy resztę); pomiar przez HTTP w §39.1 |
| 39-4: zakres, który nie zmieści się w `memory_limit`, jest odmową przed obliczeniem | `RunMemoryTest` (szacunek od 0,9 do 1,6 zmierzonego szczytu dla czterech kształtów danych, także paczek między zwykłymi wpisami), `DecisionRegisterTest::test_wy4_a_scope_too_large_*`; pomiar przez HTTP w §39.1 |
| 39-5: plik archiwum jest na dysku, zanim dostanie nazwę i zanim powstanie jego wiersz w bazie | `DurableFileTest` (kolejność i awaria `fsync()`), testy `EvidenceRegistryTest` bez zmian |

- **Budżet czasu** (`TimeBudget`): `DecisionRegister::acceptProposed()` zaczyna następną parę tylko wtedy, gdy najdłuższy dotychczasowy krok zmieści się jeszcze w 80% `max_execution_time` liczonych od początku żądania (bez limitu PHP: 30 s; dłuższy limit niż 60 s nie jest wykorzystywany, bo serwer WWW i serwery pośrednie zwykle przerywają po minucie). Odmowa, która nie dotyczy pary (baza, archiwum, pamięć), kończy pętlę i jest pokazana. Pierwsze przeliczenie (lista propozycji) też jest krokiem. Gdy nie mieści się nawet jedna para, ekran mówi to wprost i nic nie zapisuje. Limit 50 par (D2E-i) i osobna decyzja na parę (D2E-e) zostają.
- **Pamięć** (`RunMemory`): szczyt przeliczenia to 6,3–9,5 KB na pozycję (wpis, a wpis zbiorczy tyle razy, ile ma szczegółów), zmierzone na 5–49 tys. pozycji w ośmiu kształtach; na bajt pliku wychodzi od 7 do 22, więc rozmiar pliku nie jest miarą. `EvidenceRegistry::contents()` liczy pozycje w treści i odmawia kodem `scope_too_large`, gdy bieżące użycie i 9600 B na pozycję przekraczają `memory_limit`. Przy 256 MB to około 25 000 pozycji; granica sprawdzona przez HTTP na A27: 980 plików (26 460 pozycji) jeszcze się liczy, 1000 urwałoby stronę, odmowa zaczyna się około 940. Decyzje rachunku są czytane przed plikami, więc ich pamięć (około 1,7 KB na decyzję) mieści się w bieżącym użyciu; samo przeliczenie z decyzją na każdej pozycji nie potrzebuje więcej (zmierzone: 80,6 i 79,8 MB). Szacunek nie jest gwarancją: rachunek z wieloma liniami Dolibarra bez odpowiednika w plikach potrzebuje więcej. Nowy kod odmowy nie zmienia kontraktu odczytu 1 (lista kodów jest otwarta, §35).
- **Archiwum** (`DurableFile`): treść pod nazwą tymczasową, `fsync()` pliku, nazwa, `fsync()` katalogu, według wzoru `DurableFile` odbiornika. Istniejący plik o zgodnym skrócie jest utrwalany przy ponownym wczytaniu. Osobna klasa, bo odbiornik instaluje się bez modułu, a moduł bez odbiornika. Błąd utrwalenia pliku to dotychczasowa odmowa `archive_unwritable`; katalogu, którego system plików nie umie utrwalić, moduł nie odmawia. PHP 8.0 nie ma `fsync()`: zapis jak dotąd.
- Decyzje sesji [do potwierdzenia]: **D39-a** 80% limitu czasu, 30 s przy braku limitu i najwyżej 60 s; odrzucone: `set_time_limit()` na parę (obchodzi ustawienie serwera, a serwer WWW i tak przerywa). **D39-b** odmowa przed obliczeniem zamiast podnoszenia `memory_limit` z modułu.
- Red: brak klas `TimeBudget`, `RunMemory`, `DurableFile` i metody `acceptProposed()`; `test_wy4_a_scope_too_large_*`: `Failed asserting that null is identical to 'scope_too_large'`; zachowanie strony przed zmianą w §39.1.

Bramka 1 (sesja): każda para nadal przez `record()` pod blokadą i ze świeżym przeliczeniem; plik archiwum niezgodny ze skrótem nadal nigdy nie jest nadpisywany; nazwy list i zakres z żądania nie trafiają do HTML bez kontroli. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 wysokich, 2 średnie, 8 niskich, 4 informacyjne.

| Zgłoszenie | Waga | Status |
| --- | --- | --- |
| G39-12: szacunek zaniżał pliki z paczkami między zwykłymi wpisami | średnia | poprawione, pozycje liczone na wpis; kształt w teście |
| G39-13: szacunek pomijał pamięć decyzji | średnia | zmierzone; decyzje czytane przed plikami |
| G39-14: „0 przyjętych” obok komunikatu o braku czasu | niska | poprawione |
| G39-15: odmowa systemowa w pętli liczona jako „nieaktualna para” | niska | poprawione, `test_wy2_a_refusal_that_is_not_about_the_pair_*` |
| G39-16: `TtlNetNtry` liczone jako wpis | niska | poprawione, w teście |
| G39-17: plik w UTF-16 dawał szacunek 0 | niska | poprawione, w teście |
| G39-18: długi `max_execution_time` bez górnej granicy | niska | poprawione, najwyżej 60 s |
| G39-19: test odmowy zależny od wolnej pamięci procesu | niska | poprawione |
| G39-20: istniejący plik archiwum rejestrowany bez utrwalenia | niska | poprawione, `syncExisting()` |
| G39-21: dziennik zmian bez zastrzeżenia o PHP 8.0 | niska | poprawione |
| G39-22…25: parametry testów, dowód 39-5, opis paczek w komunikacie, nieczytelny zapis limitu | informacja | poprawione |

### 39.4 Krok 3: zakres i strona (WY-4, WY-5)

**Status: zrobiony 2026-12-25, obie bramki.**

| Kryterium | Dowód |
| --- | --- |
| 39-6 (WY-4): zakres jest jednym krótkim parametrem w adresie i w każdym formularzu; serwer przyjmuje tylko pliki rachunku; dawne odsyłacze `evidence[]` działają | `FileScopeTest`, `ReconcilePageTest::test_wy4_*`, wcześniejsze testy ekranu z `evidence[]` bez zmian |
| 39-7 (WY-5): każda długa lista ma strony, więc rozmiar strony nie rośnie z liczbą plików; decyzja wraca na tę samą stronę | `ListPagesTest`, `ReconcilePageTest::test_wy5_*`; pomiary w §39.1 |
| 39-8: rok plików wybiera się jednym odsyłaczem | `FilePeriodsTest::test_wy5_files_of_a_year_*` |

- **Parametr `files`** (`FileScope`): zakresy numerów dowodów rachunku, np. `12-40.42`, `0` = żaden plik, brak parametru = zakres domyślny (od kroku 4 ostatnie 12 miesięcy, §39.5; także dla pliku wczytanego później). Końce zakresu muszą być plikami rachunku (`EvidenceRegistry::loaded()`: bieżący podmiot, tryb `reconcile`), inaczej odmowa `unknown_evidence` przed obliczeniem; numery innych rachunków pomiędzy końcami do zakresu nie należą. Uprawnienie strony bez zmian, a `contents()` sprawdza pliki drugi raz.
- **Lista plików** ma strony po `ReconcileScreen::ROWS_PER_PAGE` (100). Formularz wysyła dotychczasowy zakres, pokazane pliki i zaznaczone: pliki z innych stron zachowują wybór. Drugi przycisk bierze tylko zaznaczone na tej stronie. Nad listą odsyłacze do lat wyciągów i do wszystkich plików. Po odmowie zakres to „żaden plik”, nie domyślny. Reguła domyślna ekranu jest w `FileScope::requested()`; `EvidenceRegistry::scope()` (G2H2-1) zostaje dla fasady, która nie zna wyboru „żaden plik”.
- **Listy wyniku** (`ListPages`): każda ma własną stronę, więc pozycję banku z jednej listy i linię z innej można pokazać razem i zaznaczyć w jednym formularzu; zaznaczenia nie przechodzą między stronami, dlatego listy otwartych pozycji mają też odsyłacz „wszystkie wiersze” (`ListPages::ALL`): decyzja z pozycjami z różnych stron jednej listy, np. grupa ze 100 liniami, jest możliwa jak dotąd. Ekran mówi o tym, gdy taka lista jest podzielona. Etykiety linii są czytane tylko dla pokazanych wierszy, a linie z samego przeliczenia.
- `NativeConfirmation::state()` zbiera linie przyjętych par po kluczu zamiast przeszukiwać listę (kwadrat liczby par); wynik bez zmian.
- Decyzje sesji [do potwierdzenia]: **D39-c** zakresy numerów zamiast mapy bitowej albo zapisanego zakresu w bazie (czytelne, bez schematu; długie tylko przy wyborze co drugiego pliku). **D39-d** plik wczytany później dla rachunku, ale z numerem między końcami zakresu (ten sam plik wcześniej u innego rachunku), wchodzi do zakresu zapisanego w starej zakładce; decyzje i tak sprawdza świeże przeliczenie. **D39-e** 100 wierszy na stronę i odsyłacze do lat; zakres domyślny zmienił krok 4 (§39.5).
- Red: `ReconcilePageTest::test_wy4_*`, `test_wy5_*` przed zmianą: brak pola `files` na stronie, zakres z plikiem innego rachunku bez odmowy (3 testy, 1 błąd, 2 niepowodzenia); brak klas `FileScope` i `ListPages`.
- Red poprawek bramki 2: `test_wy5_files_are_chosen_page_by_page` (przycisk „tylko ta strona” wysłany tak, jak wydrukowała go strona, brał też pliki innych stron), `test_wy5_a_whole_list_can_be_shown_for_a_decision`, `test_wy4_a_scope_with_files_of_another_account_is_refused` (po odmowie wszystkie pliki), `ListPagesTest::test_wy5_a_whole_list_on_request`.

Bramka 1 (sesja): prawo i token każdej akcji bez zmian; zakres z żądania jest zawsze dekodowany względem plików rachunku i kodowany na nowo, więc surowy tekst nie trafia do HTML. Bramka 2 (jeden recenzent Opus, tylko odczyt): 1 wysokie, 1 średnie, 6 niskich, 4 informacyjne.

| Zgłoszenie | Waga | Status |
| --- | --- | --- |
| G39-26: przycisk „tylko zaznaczone na tej stronie” nigdy nie działał (`GETPOST` odrzucał jego tekst) | wysoka | poprawione; test wysyła pole z wydrukowanej strony |
| G39-27: decyzja z pozycjami z różnych stron jednej listy niemożliwa | średnia | poprawione, „wszystkie wiersze” |
| G39-28: po odmowie następny formularz brał wszystkie pliki | niska | poprawione, w teście |
| G39-29: akcje EBICS gubiły zakres; pola ukryte budowane w dwóch miejscach | niska | poprawione |
| G39-30: nieaktualny opis `EvidenceRegistry::scope()` | niska | poprawione |
| G39-31: niezatwierdzony wybór plików ginie przy zmianie strony | niska | ekran to mówi |
| G39-32: luki w testach stron | niska | poprawione poza stronami konfliktów, `pending` i `othernumber` (ten sam `slice()`, bez własnego testu ekranu) |
| G39-33: dziennik zmian obiecywał dowolną liczbę plików | niska | poprawione |
| G39-34…37: strony po wyborze roku, formatowanie wszystkich kontroli, powtórzona kolumna, znacznik w dokumencie stanu | informacja | poprawione |

### 39.5 Krok 4: domyślnie ostatnie 12 miesięcy (zmiana D2E-c)

**Status: zrobiony 2026-12-25, obie bramki.** Zgoda właściciela: `AGENTS.md`, 2026-12-25. Strona domyślna przy pięciu latach plików (dane fikcyjne): 0,3–0,5 s dla 5 wpisów na plik, 1,1–1,2 s i 0,41 MB dla 27.

| Kryterium | Dowód |
| --- | --- |
| 39-9: bez wyboru plików ekran bierze 12 miesięcy do końca najnowszego wczytanego wyciągu rachunku (nie do dziś, nie według dnia wczytania) | `FilePeriodsTest::test_d2ec_twelve_months_*`, `ReconcilePageTest::test_d2ec_the_screen_shows_*` |
| 39-10: ekran podaje okres, liczbę pominiętych wyciągów i to, że ich otwarte pozycje nie są pokazane; całość jednym przyciskiem | `ReconcilePageTest::test_d2ec_the_screen_shows_*` |
| 39-11: w pokazanym okresie pary, braki i pozycje w drodze są takie jak przy wszystkich plikach | `FilePeriodsTest::test_d2ec_the_edge_of_the_scope_changes_nothing_*` (400 losowych rachunków z wyciągami od 1 do 9 dni i paczkami ze szczegółami; bez sąsiednich wyciągów te same dane dają różnice), awiza: `test_d2ec_notifications_follow_*` |
| 39-12: pominięte wyciągi nie wyglądają jak przerwa sald, prawdziwa przerwa jest widoczna | `ReconcilePageTest::test_d2ec_omitted_statements_*`, `test_d2ec_two_statements_of_one_day_*`, `FilePeriodsTest::test_d2ec_a_gap_*` |

- **Wybór** (`FilePeriods`): okres kończy najnowszy wyciąg camt.053, a `DEFAULT_MONTHS = 12` jest jedyną stałą. Do okresu dochodzą sąsiednie wyciągi z `MatchRules::edgeDays()` dni przed nim: dwa pełne okna dat w jedną stronę, przy wartościach domyślnych 20 dni. Tak samo działają odsyłacze do lat. Awiza camt.054 idą za dniami dobranych wyciągów, bo niosą szczegóły ich paczek. Plik bez okresu jest pomijany tylko wtedy, gdy wczytano go przed tym zakresem.
- **Granica** (`ScopeEdge`): dzień jest „przy granicy”, gdy w zasięgu `edgeDays()` leży dzień pominiętego wyciągu, którego nie obejmuje żaden wybrany, albo dzień pominiętego awiza do wybranych dni. Otwarte pozycje i linie z takich dni mają na ekranie oznaczenie „(Rand)”. W zakresie domyślnym dotyczy to tylko dni sprzed pokazanego okresu, a „przyjmij wszystkie” nie bierze tych par. Przy własnym wyborze plików bierze je jak dotąd, z ostrzeżeniem i ich liczbą.
- **Liczba pominiętych** liczy treść (odcisk) wyciągu, nie okres: drugi wyciąg tego samego dnia jest osobny, ten sam wyciąg z drugiego pliku nie. Pominięte awiza do wybranych dni ekran podaje osobno.
- **Salda:** przerwa między dwoma wybranymi wyciągami, między którymi leży pominięty, ma stan „nie do sprawdzenia” z podaną przyczyną (`FilePeriods::omittedBetween()`). Niezerowa różnica mostka i awizo bez wyciągu mają dopisek, że przyczyna może leżeć w pominiętych plikach.
- **Adres:** brak `files` = zakres domyślny, także po głównym przycisku bez zmiany zaznaczeń; `files=all` (`FileScope::ALL`) = wszystkie, także wczytane później. Dawne odsyłacze z wyborem plików działają bez zmian.
- **Starsze otwarte pozycje:** ich liczby ekran nie podaje, bo wymaga przeliczenia wszystkich plików (dla pięciu lat po 27 wpisów 7,5–9,9 s i ponad 256 MB); mówi, że nie były sprawdzone (warunek 2 zlecenia).
- **Fasada:** `EvidenceRegistry::scope()` i `ReconcileReadApi` bez zmian, domyślnie wszystkie pliki. Propozycja dla EntryReview: podawać jawną listę plików okresu, który przegląda, razem z sąsiednimi; zmianę zleca sesja główna.
- **Ograniczenie:** konflikt silnego identyfikatora z dowolnie odległą datą (`strong_id_date_outside_window`, powtórzona referencja) widać tylko, gdy oba pliki są w zakresie. Dziś linie Dolibarra są czytane bez identyfikatorów, więc konfliktu linii z wpisem spoza okresu nie ma w żadnym zakresie.
- Decyzje sesji [do potwierdzenia]: **D39-f** „przyjmij wszystkie” pomija pary przy granicy tylko w zakresie domyślnym; odrzucone: zawsze (kto zaznacza jeden nowy plik dzienny, straciłby przycisk). **D39-g** zapas dwóch okien dat zamiast stałej liczby dni.
- Red: brak klas i metod (`FilePeriods`, `ScopeEdge`, `MatchRules::edgeDays()`, `FileScope::ALL`); po dodaniu klas test 39-11 wykrył 5 z 400 rachunków z identyfikatorem linii poza oknem dat (ograniczenie wyżej).
- Stary plik bez okresu, wczytany niedawno, wchodzi do zakresu domyślnego, bo nie da się ustalić, że jest starszy; jego pozycje mogą pochodzić sprzed pokazanego okresu.

Bramka 2 (jeden recenzent Opus, tylko odczyt, 2026-12-25): 0 wysokich, 3 średnie, 7 niskich, 3 informacyjne. Red poprawek: 3 testy jednostkowe i 3 ekranu.

| Zgłoszenie | Waga | Rozstrzygnięcie |
| --- | --- | --- |
| G39-38: awiza z początku dobranego wyciągu wypadały z zakresu bez śladu | średnia | poprawione: awiza idą za dniami wyciągów, pominięte ekran podaje |
| G39-39: ciągłość z rejestru pokazywała przerwy, których nie ma (dwa wyciągi jednego dnia, sam duplikat) | średnia | poprawione: ciągłość wyniku, przerwa z pominiętym wyciągiem w środku nie jest niezgodnością |
| G39-40: ten sam okres liczony jako ten sam wyciąg | średnia | poprawione: odcisk treści |
| G39-41: dopisek o pominiętym pliku przy każdym niedopiętym awizie | niska | poprawione: tylko `no_match` |
| G39-42: główny przycisk bez zmian zamieniał zakres domyślny we własny wybór | niska | poprawione |
| G39-43: liczba pojedyncza w tekstach | niska | poprawione: zdania niezależne od liczby |
| G39-44: trzy nieaktualne komentarze | niska | poprawione |
| G39-45: wskazanie usuniętego testu i zdanie o decyzji właściciela w §39.4 | niska | poprawione |
| G39-46: dowód 39-11 bez paczek i dłuższych wyciągów | niska | poprawione: są w danych losowych |
| G39-47: „(Rand)” przy rozstrzygniętych pozycjach | niska | poprawione |
| G39-48: scalanie tablic w pętli | informacja | poprawione |
| G39-49: stary plik bez okresu w zakresie domyślnym | informacja | zostaje, opisane wyżej |
| G39-50: liczby testów w dokumencie stanu | informacja | poprawione |

## 40. Przerwa sald przy niepełnym zakresie (2026-12-25, `deep`)

Zlecenie sesji głównej po niezależnym przeglądzie `a81f02e`. **Status: zrobione 2026-12-25, obie bramki.**

### 40.1 Kryterium i rozwiązanie

| Kryterium | Dowód |
| --- | --- |
| 40-1: prawdziwa przerwa sald między wybranymi wyciągami jest niezgodnością także wtedy, gdy `Stmt/Id` zawiera numer rachunku z Dolibarra, a zakres pomija inny wyciąg | `ReconcilePageTest::test_a_real_gap_is_shown_when_the_statement_ids_hold_the_account_number`, `ReconcileServiceTest::test_a_gap_of_the_balances_names_both_statements_by_fingerprint`, `FilePeriodsTest::test_a_gap_is_judged_by_the_statement_not_by_its_id` |

- **Przyczyna:** `FilePeriods::omittedBetween()` szukał obu wyciągów przerwy po identyfikatorze. Wynik przeliczenia maskuje w nim także numer rachunku z Dolibarra, rejestr plików nie, więc wyciągi się nie odnajdywały i ekran podawał „nie do sprawdzenia” (39-12).
- **Rozwiązanie:** przerwa niesie odciski treści obu wyciągów (`between` w rekordzie `StatementChecks::continuityOfChain()`), a ekran porównuje je z odciskami rejestru (`StatementFingerprint`, jeden przepis). Identyfikator zostaje tylko do pokazania, nadal zamaskowany. Porównanie odporne jest też na dwa wyciągi o tym samym identyfikatorze.
- Fasada `ReconcileReadApi` nie zwraca kontroli ciągłości, więc kontrakt `read-1` jest bez zmian. Rejestr i schemat też.
- Koszt: 49 275 wpisów (pięć lat po 27) to 0,15 s.
- Red: ekran pokazywał „nie do sprawdzenia” przy oczekiwanym 510,00 i znalezionym 700,00.

Bramki, wspólne z `poprawki-importu.md` §9: tam w §9.5.

## 41. Nazwa kontrahenta z plików w wersji .08 (2026-12-25, `deep`)

Decyzja sesji głównej (do wglądu właściciela, `AGENTS.md`), po takiej samej poprawce importu (`poprawki-importu.md` §11). **Status: zrobione 2026-12-25, obie bramki.**

W wersji .08 nazwa kontrahenta stoi o poziom głębiej (`Dbtr|Cdtr/Pty/Nm`). Ekran uzgadniania i kontrakt odczytu jej tam nie czytały i podawały zlecającego albo nic.

### 41.1 Kryteria i rozwiązanie

| Kryterium | Dowód |
| --- | --- |
| 41-1: pozycja z pliku .08 ma nazwę kontrahenta według kierunku; każdy szczegół paczki własną; zlecającego tylko wtedy, gdy plik nie ma nazwy kontrahenta w `Pty/Nm` ani `Nm` | `EntryDescriptionTest::test_41_version_08_names_the_party_of_every_detail`, `EntryTextTest::test_41_…`, `ReconcileReadApiTest::test_h2w1_8_positions_…` (fasada i ekran) |
| 41-2: nazwa o niczym nie rozstrzyga: tożsamości, odcisk wyciągu, `detailHash`, pary i reszta kontraktu są takie same dla plików różniących się tylko nazwami | `EntryDescriptionTest::test_41_no_identity_hash_or_pair_depends_…` |
| 41-3: import bez zmian (nazwa z `ofDetail()` jest częścią klucza bez referencji) | `EntryTextTest::test_41_…`, `EntryTextImportInvarianceTest`; nazwa zapisywana z `partyOf()`: `EntryPlanTest::test_the_other_party_of_version_08_is_stored_for_an_entry_with_a_reference` |

- **Rozwiązanie:** `EntryText::partyOfDetail()` czyta kontrahenta jednego szczegółu w obu wersjach; używa jej `CamtParser` i, przez `partyOf()`, import. `ofDetail()` zostaje bez zmian.
- **Kontrakt `read-1`:** postać i numer wersji bez zmian. Pole `counterpartyName` znaczy to samo co dotąd (kontrahent, w braku zlecający), poprawiona jest tylko wartość dla plików .08. Wpis paczki nadal ma nazwę pierwszego szczegółu, który ją podaje.
- **Zapisane dane:** nazwa jest tylko w pamięci (W-7), więc wczytane pliki, decyzje i pary nie wymagają niczego.
- Porównanie z kodem `43a871b` na plikach XML z testów (62 pozycje, 33 pary): wszystko poza nazwami identyczne, a nazwy różnią się tylko w dwóch plikach .08 z `Pty/Nm`.
- Rachunek i bank kontrahenta, referencje, tytuł płatności i status wpisu kod czyta w postaci obu wersji (bez zmiany; położenie pól nie było porównane ze schematem ISO, bo nie ma go w repozytorium).

Red (przed poprawką): 2 testy jednostkowe; każda pozycja .08 miała nazwę zlecającego.

### 41.2 Kontrole i bramki

Kontrole: `vendor/bin/phpunit` 1131 testów (9 pomijanych bez schematów ISO 20022); pełne integracyjne na harnessach 24.0.4 z MariaDB 11.4 i 24.0.2 z MariaDB 11.8: po 295 zielonych; `upgrade.sh` z `v0.0.18` i `43a871b` zielony; `php -l` na PHP 8.0 czysto. Bramka 1 (sesja): zapis, klucz importu, schemat, postać kontraktu i dopasowanie bez zmian. Bramka 2 (jeden recenzent Opus, tylko odczyt): 0 krytycznych, wysokich i średnich, 7 niskich, 3 informacyjne. Mutacje po bramce (kierunek wpisu zamiast szczegółu, nazwa w `toArray()`) wyłapane.

| Id | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-41-1 | niskie | brak testu nazwy szczegółu o innym kierunku niż wpis | dopisany (`CounterpartyHintsTest`) |
| G2-41-2, 3 | niskie | zbędny komentarz i luźne porównanie w teście 41-2 | poprawione, `assertSame` |
| G2-41-4 | niskie | opis pola `counterpartyName` nieścisły | poprawiony, z podanymi miejscami w pliku (kontrakt, model, §36.10) |
| G2-41-5 | niskie | porównanie z `43a871b` pominęło pliki z rachunkiem `Othr/Id` | powtórzone z nimi, wynik w §41.1 |
| G2-41-6, 7 | niskie | dowód 41-3 bez testu `partyOf()`, opis buildera bez nowych kluczy | poprawione |
| G2-41-8, 9 | info | dwie uwagi o dawnym zachowaniu, niezależne od tej zmiany | przekazane sesji głównej |
| G2-41-10 | info | status wpisany przed końcem bramek | uzupełnione |
