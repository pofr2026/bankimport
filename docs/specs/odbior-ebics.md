---
execution_tier: deep
---

# Odbiór wyciągów przez EBICS (pakiet D6)

- **Status: zatwierdzona przez właściciela 2026-12-19** (wszystkie rekomendacje E-P1…E-P8 i decyzje z §4 i §9 przyjęte, §14a). Napisana 2026-12-18 w trybie max. Zrobione: D6-0, D6-1, D6-2a, D6-2b, D6-3 (§16–§21), obrona odbiornika i ciągłość po okresie (§22, §23); połączenie z bankiem dopiero po W-1…W-3. E-P3 (wersja camt.053) to fakt do potwierdzenia w W-1, nie decyzja.
- Podstawa: ADR-0003 część G (R4-D4) i karta D6 w `melody-meads-ops`; ADR-0001 pkt 4a (odbiór wyciągów należy do BankImport i nie jest zapisem finansowym); przegląd R4 §6. Przyrost poprzedzający: D3 część 2 (rejestr dowodów, `tryb-uzgadniaj.md` §11, P6).
- Moduł jest uniwersalny: profil banku (parametry zlecenia, adres serwera, identyfikatory) jest konfiguracją, nie kodem. Pierwszym profilem jest PostFinance (EBICS 3.0, BTD). Wszystkie przykłady są fikcyjne.

## 1. Przypadek użycia

Księgowa prowadzi rachunek w trybie „uzgadniaj” (`tryb-uzgadniaj.md`). Zamiast pobierać plik camt.053 z bankowości internetowej i wgrywać go ręcznie, klika „Pobierz” albo czeka na pobranie według harmonogramu. Dostaje te same wyciągi, w tym samym rejestrze dowodów, z tymi samymi kontrolami co przy wgraniu pliku, a do tego pewność, że żaden pobrany plik nie zginął: każdy jest zapisany lokalnie, zanim bank uzna go za odebrany.

Pobrany plik jest dla modułu dowodem tak samo jak plik wgrany ręcznie. Kanał (plik, EBICS, rekonstrukcja) zmienia tylko źródło, nie dalsze przetwarzanie.

## 2. Zakres i rzeczy poza zakresem

W zakresie:

- EBICS 3.0, zlecenie BTD z parametrami usługi z profilu banku; dla pierwszego profilu: usługa EOP, zakres CH, komunikat camt.053, kontener ZIP, wersja komunikatu według §14 E-P3;
- najpierw camt.053 ze szczegółami (`TxDtls`);
- jeden proces odbiorczy dla przycisku i harmonogramu (§4);
- jeden odbiorca danych banku dla danego użytkownika EBICS (§3);
- klucze poza katalogiem WWW, bazą danych i kontem procesu PHP serwera WWW (§8);
- niezależna weryfikacja kluczy banku (§8.3);
- trwały zapis paczki przed pozytywnym potwierdzeniem odbioru (§5);
- archiwum: oryginał, skrót SHA-256, dziennik odbioru (§6);
- kontrola wszystkich wyciągów w paczce: rachunki, waluty, ciągłość, salda (§7.2);
- ponowne przetworzenie lokalnej kopii po błędzie parsera (§7.3);
- rozpoznanie dokumentów powtórnych (DUPL, numer 999) po treści ekonomicznej (§7.4);
- wykrycie tej samej pozycji wczytanej z pliku, przez EBICS i z rekonstrukcji (§7.4).

Poza zakresem:

- camt.054 i awiza (osobna próba importera, ADR-0003 G1);
- bLink i inni pośrednicy (alternatywa, osobna decyzja);
- **wszystkie zlecenia wysyłkowe**, w tym płatnicze: moduł nie zawiera kodu żadnego zlecenia przesyłającego dane do banku poza wymianą kluczy (§8.4);
- zapis finansowy w Dolibarrze: odbiór kończy się na rejestrze dowodów; uzgadnianie odbywa się według `tryb-uzgadniaj.md`, a rachunek w trybie `import` nie dostaje automatycznego zapisu z EBICS (§9);
- EBICS 2.5 i starsze (Z53 itp.).

## 3. Warunki wstępne poza kodem (blokują aktywację, nie specyfikację)

| Nr | Warunek | Kto |
| --- | --- | --- |
| W-1 | Pisemne potwierdzenie banku: użytkownik EBICS, rachunki, dozwolone komunikaty i **brak praw do przesyłania i autoryzacji zleceń płatniczych**. Podpis transportowy ani brak przycisku płatności tego nie dowodzą. | właściciel |
| W-2 | Jeden odbiorca: dane tego użytkownika EBICS nie są pobierane przez inne oprogramowanie ani biuro rachunkowe. Plik pobrany przez innego klienta nie wraca do kolejki EBICS. Dotychczasowy odbiorca zostaje odłączony przed pierwszym pobraniem. | właściciel |
| W-3 | Historia wyciągów sprzed aktywacji wyeksportowana z dotychczasowego oprogramowania i z bankowości internetowej; luki uzupełnione dokumentami powtórnymi (DUPL). Wczytanie historii to zwykły import pliku (§7.4 rozpoznaje powtórzenia). | właściciel |
| W-4 | Środowisko testowe (S2) nie ma kluczy produkcyjnych. | właściciel, kontrola w kodzie §8.5 |

## 4. Architektura: odbiornik i moduł

Dwie części, rozdzielone katalogiem przekazania:

```
 przycisk „Pobierz” ─┐                         ┌─ katalog przekazania (spool) ─┐
 (Dolibarr, CSRF,    ├─► żądanie pobrania ───► │ requests/   incoming/         │
  uprawnienie)       │   (plik w requests/)    └──────▲──────────┬────────────┘
 harmonogram ────────┘                                │          │
 (timer systemu)                                      │          ▼
                         odbiornik EBICS (osobny proces CLI,   moduł Dolibarra:
                         osobny użytkownik systemu, klucze)    rejestr dowodów,
                         blokada: jeden przebieg naraz         kontrole, uzgadnianie
```

1. **Odbiornik** to program wiersza poleceń uruchamiany przez harmonogram systemu (np. timer) jako osobny użytkownik systemu, który jako jedyny ma dostęp do kluczy. Nie jest częścią procesu serwera WWW i nie ładuje Dolibarra. Pobiera, archiwizuje, potwierdza i przekazuje paczki do `incoming/`.
2. **Przycisk „Pobierz”** w module nie łączy się z bankiem. Zapisuje żądanie pobrania do `requests/` (nazwa z identyfikatora żądania, treść: kto, kiedy, podmiot). Odbiornik obsługuje żądania tym samym przebiegiem co harmonogram. Tak powstaje jeden proces odbiorczy (ADR-0003 G4).
3. **Blokada:** przebieg odbiornika bierze wyłączną blokadę pliku; drugi przebieg w tym czasie kończy się bez kontaktu z bankiem i zostawia żądanie w kolejce. Dwa równoległe pobrania tego samego użytkownika EBICS są niemożliwe.
4. **Moduł** czyta `incoming/` (od D6-3: przyciskiem „Przetwórz odebrane paczki”, D63-d; zadanie Dolibarra w D6-4, D63-g), rejestruje pliki camt paczki jako dowody tą samą ścieżką co wgrany plik (`tryb-uzgadniaj.md` §5, §11; stan paczki w `llx_bankimport_package`, §21.1) i pokazuje stan odbiornika z dziennika (tylko odczyt).

**Przyjęte przez właściciela 2026-12-19.** Powody rozdziału:

- ADR-0003 G4 wymaga kluczy poza kontem procesu PHP; proces serwera WWW, który ma klucze, nie spełnia tego z definicji;
- sprawdzona biblioteka (§14 E-P1) wymaga nowszego PHP (8.5) niż minimum modułu (8.0); osobny proces ma własne środowisko i nie wnosi zależności do Dolibarra;
- awaria albo aktualizacja Dolibarra nie przerywa pobrania w połowie transakcji EBICS.

Odrzucone alternatywy: pobieranie wprost z żądania przycisku (klucze w procesie WWW, przerwanie żądania przerywa transakcję); osobny proces z kluczami w bazie Dolibarra (narusza G4).

Moduł i odbiornik są w tym samym repozytorium i wydaniu; odbiornik ma osobny katalog (proponowany `ebics/`) i osobne zależności. Instalacja odbiornika jest opcjonalna; bez niego moduł działa jak dziś (import pliku, ADR-0003 G7).

## 5. Przebieg pobrania i trwałość przed potwierdzeniem

Jeden przebieg odbiornika:

1. Blokada (§4.3). Sprawdzenie środowiska (§8.5). Wpis do dziennika: `run_started`.
2. Zlecenie BTD z parametrami profilu, bez zakresu dat (pobierz wszystko, co czeka). Bank odpowiada brakiem danych (kod „brak danych do pobrania”) albo transakcją pobrania.
3. Pobranie wszystkich segmentów, odszyfrowanie.
4. **Przed potwierdzeniem:**
   1. zapis danych zlecenia (kontener ZIP po odszyfrowaniu, bajt w bajt) do pliku tymczasowego w katalogu archiwum, `fsync` pliku;
   2. SHA-256 i rozmiar;
   3. zmiana nazwy na docelową `<sha256>.zip` (atomowa w obrębie systemu plików), `fsync` katalogu;
   4. wpis do dziennika `stored` (identyfikator transakcji EBICS, SHA-256, rozmiar, czas), `fsync` dziennika.
5. **Dopiero gdy krok 4 zakończył się sukcesem, odbiornik wysyła pozytywne potwierdzenie.** Każdy błąd w kroku 4 kończy się potwierdzeniem negatywnym albo brakiem potwierdzenia; bank zatrzymuje wtedy dane do ponownego pobrania.
6. Wynik potwierdzenia do dziennika: `acknowledged` albo `ack_uncertain` (błąd sieci, wyjątek, brak odpowiedzi).
7. Przekazanie: twarde dowiązanie albo kopia do `incoming/` przez plik tymczasowy i atomową zmianę nazwy; wpis `handed_over`.
8. Kolejna transakcja, jeśli bank ma więcej danych; koniec przebiegu `run_finished` z liczbami.

Archiwum odbiornika jest źródłem prawdy o tym, co przyszło z banku. Kopia w `incoming/` i rejestr modułu są wtórne i dają się odtworzyć z archiwum.

Fakt sprawdzony w źródłach biblioteki (§14 E-P1, `ebics-api/ebics-client-php` 3.x, `EbicsClient::executeDownloadOrder`): potwierdzenie wysyłane jest wewnątrz tego samego wywołania, po odszyfrowaniu; wywołujący wpływa na nie funkcją `RequestContext::setAckClosure`, która dostaje transakcję i zwraca `true` (potwierdzenie pozytywne) albo `false` (negatywne). Krok 4 wykonuje się w tej funkcji. **Do sprawdzenia w próbie S-1 (§12), zanim cokolwiek się na tym oprze:** czy funkcja dostaje kontener ZIP, czy już rozpakowane pliki; co dzieje się, gdy funkcja rzuci wyjątek (czy potwierdzenie nie odchodzi); czy błąd wysłania potwierdzenia zwraca dane czy tylko wyjątek.

**Wynik próby S-1 (2026-12-19, §19):** potwierdzone — funkcja dostaje kontener ZIP bajt w bajt; wyjątek w niej oznacza brak potwierdzenia i wychodzi bez zmian; błąd potwierdzenia daje wyjątek po zapisie. Znaleziska (odpowiedzi bez podpisu, wiele segmentów, X.509) obsługuje adapter (§20).

## 6. Archiwum i dziennik odbioru

- Archiwum: katalog odbiornika poza katalogiem WWW i katalogiem dokumentów Dolibarra, właściciel: użytkownik odbiornika; moduł ma tylko odczyt `incoming/`. Nazwa pliku z SHA-256, bez nazw nadanych przez bank albo użytkownika.
- Plik w archiwum jest niezmienny; ponowne pobranie tych samych bajtów (ten sam SHA-256) nie tworzy drugiego pliku, tylko wpis dziennika `duplicate_bytes`.
- Dziennik: plik dopisywany wierszami JSON (jeden wiersz na zdarzenie): czas, przebieg, zdarzenie, identyfikator transakcji EBICS, kod odpowiedzi banku, SHA-256, rozmiar, liczby. **Nigdy treść danych, IBAN, nazwy kontrahentów ani materiał kluczy.**
- Retencja archiwum i dziennika: §14 E-P4. Do decyzji nic nie jest usuwane automatycznie.

## 7. Przetwarzanie paczki w module

### 7.1 Rejestracja

Paczka z `incoming/` ma wiersz w `llx_bankimport_package` (SHA-256 kontenera, stan modułu); dowodami w rejestrze (`tryb-uzgadniaj.md` §11, §29, `llx_bankimport_evidence`, `EvidenceRegistry::ingest()` z kanałem `ebics`) są pliki camt z kontenera, każdy ze swoim SHA-256, powiązane z kontenerem przez `llx_bankimport_package_entry` (N:M). Ten sam SHA-256 pliku już zarejestrowany: brak nowego dowodu, ale może dojść wiersz pozycji i źródła drugiego rachunku (D2C-e). *Zmienione w D6-3 (§21.1, D63-a [do potwierdzenia]); wcześniej kontener miał być wierszem dowodu, co jest sprzeczne z D2C-b, D2C-d i `ingest()`.*

### 7.2 Kontrola kompletności paczki

Paczka jest oznaczona jako **kompletna** dopiero wtedy, gdy dla każdego pliku w kontenerze:

| Kontrola | Niepowodzenie |
| --- | --- |
| kontener otwiera się; nazwy plików bez ścieżek (`../`, ukośnik na początku), liczba plików i rozmiar po rozpakowaniu w limitach z konfiguracji | `container_invalid`, paczka odrzucona w całości |
| plik parsuje się `CamtParser` (bez `DOCTYPE`, `LIBXML_NONET`) jako camt.053 w obsługiwanej wersji | `parse_failed` (§7.3) |
| każdy rachunek z pliku odpowiada rachunkowi Dolibarra skonfigurowanemu dla tego użytkownika EBICS; IBAN porównywany w pamięci, niezapisywany | `account_unknown` |
| waluta wyciągu = waluta rachunku Dolibarra | `currency_mismatch` |
| kontrole wyciągu (`StatementChecks::run`, `tryb-uzgadniaj.md` §6), w tym `balance_equation` | według §6: blokujące albo ostrzeżenia |
| ciągłość względem wcześniejszych wyciągów tego rachunku (`StatementChecks::continuity` → `StatementContinuity::check`) | `continuity_break`: ostrzeżenie z luką, sprawa otwarta |

Kontrole są te same co dla wgranego pliku; nowy kod ich nie powiela. Paczka niekompletna jest widoczna w module z powodem i nie jest podstawą uzgadniania.

### 7.3 Błąd parsera i ponowne przetworzenie

Paczka `parse_failed` zostaje w archiwum i w `incoming/`. Po poprawce modułu administrator wybiera „Przetwórz ponownie” (uprawnienie, CSRF), co przetwarza **lokalną kopię** bez kontaktu z bankiem. To samo umie polecenie wiersza poleceń modułu dla wskazanego SHA-256 z archiwum.

### 7.4 Powtórzenia: DUPL, numer 999, nakładające się źródła

Bank może wysłać ten sam wyciąg ponownie jako dokument powtórny (oznaczenie kopii/duplikatu w komunikacie, numer wyciągu 999). Ten sam wyciąg może też przyjść raz z pliku, raz przez EBICS i raz z rekonstrukcji, za każdym razem z innymi bajtami. Dlatego tożsamość nie opiera się na SHA-256 ani na numerze wyciągu.

- **Treść ekonomiczna wyciągu:** (rachunek Dolibarra, waluta, `dateFrom`, `dateTo`, saldo otwarcia, saldo zamknięcia, wielozbiór wpisów: `AcctSvcrRef`, `NtryRef`, kwota ze znakiem, uznanie/obciążenie, waluta, status, storno, data księgowania i data waluty). Skrót tej listy to odcisk wyciągu (`StatementFingerprint`, §17). Wielozbiór atrybutów zamiast `EntryIdentity`, bo tożsamość złożona zawiera numer kolejny w pliku. Wyciąg bez okresu (`FrToDt`) nie jest w konflikcie z innym przez sam okres.
- Wyciąg o odcisku już znanym: nowy dowód jest dopinany jako dodatkowe źródło tego samego wyciągu (`llx_bankimport_stmt_source`, źródło na poziomie wyciągu według W-5, `tryb-uzgadniaj.md` §25.7, §29), bez nowego nagłówka wyciągu; tabel wpisów nie ma (pozycje wylicza się z archiwum). Oznaczenie DUPL i numer 999 zostają w pliku w archiwum; nagłówek ma wartości pierwszego źródła.
- Wyciąg o tym samym rachunku i okresie, ale innym odcisku: konflikt `statement_content_conflict`, oba dowody widoczne, nic nie jest nadpisywane, sprawa otwarta do decyzji człowieka.
- **Ta sama pozycja z trzech kanałów:** tożsamość wpisu to istniejące `EntryIdentity::of()` (`tryb-uzgadniaj.md` §12.4), niezależne od kanału i od pliku. Test EB-14 wczytuje tę samą pozycję z pliku, z paczki EBICS i z rekonstrukcji i wymaga jednej tożsamości.
- **Ograniczenie znane:** tożsamość wpisu bez `AcctSvcrRef` jest stabilna tylko w obrębie tego samego wyciągu (`tryb-uzgadniaj.md` §12.4, P3). Dla takich wpisów powtórzenie rozpoznaje odcisk wyciągu, a nie pojedyncza pozycja; nakładające się wyciągi o różnych okresach z wpisami bez referencji dają konflikt do decyzji, nie cichy duplikat.
- `CamtParser` dziś nie czyta oznaczenia duplikatu (`CpyDplctInd`); dochodzi to w przyrostach D6 (pole w `CanonicalStatement`, test).

## 8. Klucze i bezpieczeństwo

### 8.1 Przechowywanie

- Klucze użytkownika (podpis, uwierzytelnienie, szyfrowanie) w pliku kluczy odbiornika: właściciel użytkownik odbiornika, uprawnienia `0600`, katalog `0700`, poza katalogiem WWW, poza katalogiem dokumentów Dolibarra i poza bazą danych.
- Klucze prywatne zaszyfrowane hasłem; hasło dostarcza system przy starcie przebiegu (mechanizm poświadczeń usługi), nigdy w pliku konfiguracyjnym modułu, w bazie ani w zmiennych środowiska procesu WWW. Mechanizm: §14 E-P8.
- Konto procesu serwera WWW nie ma prawa odczytu katalogu kluczy ani archiwum (poza `incoming/`). Sprawdza to test instalacji EB-20.

### 8.2 Odwołanie i odtworzenie

Procedura w dokumentacji instalacji (część specyfikacji odbioru, wersja robocza w przyroście D6-4):

- odwołanie: zawieszenie użytkownika u banku (zlecenie zawieszenia albo telefonicznie) i usunięcie pliku kluczy; kiedy i kto;
- odtworzenie po utracie: nowe klucze, ponowna inicjalizacja i list inicjalizacyjny, weryfikacja kluczy banku (§8.3);
- kopia zapasowa zaszyfrowanego pliku kluczy poza serwerem, z hasłem przechowywanym osobno.

### 8.3 Klucze banku

Po pobraniu kluczy banku (HPB) odbiornik porównuje ich skróty z wartościami uzyskanymi niezależnie (list banku albo opublikowane wartości), wpisanymi przez administratora do konfiguracji odbiornika. Niezgodność albo brak wartości wzorcowej: odbiornik nie wykonuje żadnego zlecenia pobrania. Biblioteka sama tego nie robi (sprawdzone w źródłach, §14 E-P1), więc porównanie jest kodem odbiornika i ma test EB-17.

### 8.4 Wyłącznie odbiór

- Odbiornik zna tylko zlecenia inicjalizacji kluczy (INI, HIA, HPB), informacyjne potrzebne do diagnozy (np. HTD, HKD, jeśli bank je udostępnia) i BTD. Lista dozwolonych typów zleceń jest stałą; test kontraktowy EB-18 zatrzymuje zestaw, gdy w kodzie pojawi się zlecenie wysyłkowe (np. BTU) albo wywołanie metody wysyłki biblioteki.
- To jest zabezpieczenie po stronie oprogramowania. Gwarancją jest potwierdzenie banku W-1.

### 8.5 Środowisko testowe

Odbiornik odmawia startu z kluczami, gdy konfiguracja oznacza środowisko testowe albo adres serwera banku nie jest na liście profilu (EB-19). Testy i harness używają wyłącznie atrapy transportu (§12).

### 8.6 Prywatność

Dane wyciągów zawierają IBAN i nazwy kontrahentów. Nie trafiają do logów, dziennika ani komunikatów błędów (EB-21). Archiwum jest danymi źródłowymi i ma ograniczony dostęp jak klucze, z wyjątkiem `incoming/` dla modułu.

## 9. Rachunki w trybie `import`

Paczki z EBICS są tylko dowodami. Dla rachunku w trybie `import` moduł nie uruchamia automatycznie `writePlan()`; użytkownik może wybrać paczkę jako plik do zwykłego importu z podglądem, tą samą ścieżką co wgrany plik. **Przyjęte przez właściciela 2026-12-19 (E-P6).** Powód: automatyczny zapis z harmonogramu byłby nową ścieżką zapisu do tabel banku bez podglądu człowieka (`AGENTS.md`, „Nigdy bez właściciela”). Odrzucona alternatywa: automatyczny import po pobraniu.

## 10. Konfiguracja (bez wartości na sztywno)

| Gdzie | Co |
| --- | --- |
| plik konfiguracyjny odbiornika (poza WWW, właściciel użytkownik odbiornika) | adres serwera banku, HostID, PartnerID, UserID, wersja EBICS, parametry BTD (usługa, zakres, komunikat, wersja, kontener), skróty kluczy banku, ścieżki: klucze, archiwum, dziennik, spool; limity kontenera; oznaczenie środowiska |
| profil banku w repozytorium | wartości domyślne parametrów BTD i lista dozwolonych adresów serwera dla danego banku; zmienia się tylko w przeglądzie |
| konfiguracja modułu w Dolibarrze | ścieżka `incoming/` i `requests/`, przypisanie rachunków Dolibarra do użytkownika EBICS, harmonogram tylko do wyświetlenia |
| system | częstotliwość harmonogramu (timer), hasło do kluczy (poświadczenie usługi) |

## 11. Ekran modułu

- Uprawnienie do pobierania (`bankimport` / `ebics_fetch`) osobne od uzgadniania; numer zależy od D0b, jak P5 w `tryb-uzgadniaj.md`.
- „Pobierz”: CSRF, uprawnienie, zapis żądania; komunikat „żądanie przyjęte, pobranie przy najbliższym przebiegu”. Brak odbiornika albo brak żądań obsłużonych od określonego czasu: ostrzeżenie.
- Lista paczek z dziennika: czas, stan (`stored`, `acknowledged`, `ack_uncertain`, `complete`, `parse_failed`, `rejected`), liczba wyciągów, powód; „Przetwórz ponownie” dla `parse_failed`.
- Teksty w plikach językowych (`en_US` i `de_DE` — moduł nie ma `de_CH`; Dolibarr bierze `de_DE` dla `de_CH`), każda blokada mówi, dlaczego i co zrobić (ADR-0003 K4).
- Ekran nie pokazuje ani nie przyjmuje materiału kluczy.

## 12. Harness i próby

| Harness | Do czego |
| --- | --- |
| Atrapa transportu EBICS za interfejsem odbiornika (fikstury odpowiedzi: brak danych, jedna paczka, kilka segmentów, błąd segmentu, błąd potwierdzenia) | EB-01…EB-12 bez banku |
| Wstrzykiwanie awarii w punktach: przed zapisem, po zapisie przed potwierdzeniem, błąd `fsync`, brak miejsca, wyjątek w potwierdzeniu, przerwanie procesu (sygnał) | EB-03…EB-08 |
| Fikstury fikcyjne: kontener ZIP z kilkoma camt.053 (dwa rachunki, dwie waluty), z plikiem uszkodzonym, z nazwą `../`, z „bombą” rozpakowania, wyciąg DUPL 999, rekonstrukcja tej samej pozycji | EB-09…EB-16 |
| Harness Dolibarra `tests/harness/` (istnieje od 2026-12-18, `tryb-uzgadniaj.md` §23) | EB-13…EB-16, EB-20, ekran |
| **Próba S-1 (spike) biblioteki** na atrapie serwera albo na serwerze testowym dostawcy biblioteki, bez danych i kluczy banku: zachowanie funkcji potwierdzenia, potwierdzenie negatywne, wyjątek, segmenty, kody błędów | zanim D6-2 oprze się na bibliotece |
| **Próba S-2 na prawdziwym banku** (po W-1, W-2, nadzorowana): inicjalizacja, weryfikacja kluczy banku, pierwsze pobranie, przerwanie przed potwierdzeniem i powtórzenie | warunek ukończenia karty D6 |

## 13. Kryteria akceptacji

| Nr | Kryterium | Weryfikacja |
| --- | --- | --- |
| EB-01 | Brak danych w banku: przebieg kończy się bez błędu, wpis `no_data`, nic w archiwum | J (atrapa) |
| EB-02 | Jedna paczka: archiwum ma plik `<sha256>.zip` identyczny bajtowo z danymi z atrapy; dziennik `stored`, `acknowledged`, `handed_over` w tej kolejności | J |
| EB-03 | Awaria przed zapisem (wyjątek, brak miejsca): potwierdzenie negatywne albo żadne; archiwum bez pliku częściowego; kolejny przebieg pobiera te same dane | J (atrapa + wstrzyknięcie) |
| EB-04 | Awaria po zapisie, przed potwierdzeniem: kolejny przebieg dostaje te same dane; brak drugiego pliku, wpis `duplicate_bytes`; rejestr bez nowych wierszy | J + I |
| EB-05 | Błąd potwierdzenia: dane są w archiwum, stan `ack_uncertain` widoczny w module; kolejny przebieg (brak danych albo te same dane) nie gubi ani nie dubluje | J + I |
| EB-06 | Przerwanie procesu w każdym kroku §5: po restarcie archiwum spójne (plik pełny albo brak), dziennik bez wpisu `stored` dla niepełnego pliku | J |
| EB-07 | Pozytywne potwierdzenie nigdy nie odchodzi przed `fsync` pliku, zmianą nazwy, `fsync` katalogu i wpisem `stored` (kolejność zdarzeń w atrapie) | J |
| EB-08 | Dwa przebiegi naraz (przycisk + harmonogram): jeden pobiera, drugi kończy bez kontaktu z bankiem; żądanie nie ginie | J |
| EB-09 | Paczka z kilkoma wyciągami: każdy sprawdzony (§7.2); kompletna tylko, gdy wszystkie przeszły | J + I |
| EB-10 | Kontener złośliwy (`../`, ścieżka bezwzględna, przekroczony rozmiar lub liczba plików): odrzucony w całości, nic nie rozpakowane poza katalogiem roboczym | J |
| EB-11 | Rachunek z pliku nieprzypisany albo waluta niezgodna: paczka niekompletna z powodem, IBAN nie trafia do logu ani komunikatu | J + I |
| EB-12 | Błąd parsera: paczka `parse_failed`; „Przetwórz ponownie” przetwarza lokalną kopię bez kontaktu z bankiem | I |
| EB-13 | DUPL 999 o tej samej treści ekonomicznej: dopięty jako źródło istniejącego wyciągu, bez nowych wpisów | I |
| EB-14 | Ta sama pozycja z pliku, z EBICS i z rekonstrukcji: jedna tożsamość wpisu, trzy źródła | J (tożsamość) + I (rejestr) |
| EB-15 | Ten sam rachunek i okres, inna treść: `statement_content_conflict`, oba dowody, nic nie nadpisane | I |
| EB-16 | Ciągłość: luka między wyciągami z EBICS a wcześniej wgranymi jest widoczna | I |
| EB-17 | Skrót klucza banku niezgodny z wzorcem albo brak wzorca: żadne zlecenie pobrania nie jest wysyłane | J |
| EB-18 | Test kontraktowy: w kodzie odbiornika tylko typy zleceń z listy dozwolonej, żadnej metody wysyłki biblioteki | J (statyczny) |
| EB-19 | Konfiguracja środowiska testowego albo adres spoza profilu: odbiornik odmawia startu z kluczami | J |
| EB-20 | Uprawnienia plików po instalacji: klucze i archiwum niedostępne dla konta serwera WWW, `incoming/` tylko do odczytu | I (harness) + ręczna na serwerze |
| EB-21 | Logi, dziennik i komunikaty bez IBAN, nazw kontrahentów, treści plików i materiału kluczy | J (przegląd wyjść na fiksturach) |
| EB-22 | Rachunek w trybie `reconcile`: odbiór i przetwarzanie nie zmieniają tabel finansowych (`FinancialSnapshot`, `tryb-uzgadniaj.md` §23) | I |
| EB-23 | Rachunek w trybie `import`: brak automatycznego `writePlan()`; paczka dostępna jako plik do zwykłego importu z podglądem | I |
| EB-24 | „Pobierz”: bez uprawnienia albo bez ważnego tokenu odmowa po stronie serwera; z nimi tylko plik żądania, bez kontaktu z bankiem z procesu WWW | I |
| EB-25 | Ekran: każdy stan i blokada ma tekst w plikach językowych z przyczyną i działaniem | I + przegląd |
| EB-26 | Próba S-2 na banku: inicjalizacja, weryfikacja kluczy, pobranie, przerwanie przed potwierdzeniem i powtórzenie bez utraty pliku | ręczna, nadzorowana, dowód poza repozytorium |

## 14. Pytania do właściciela

| Nr | Pytanie | Rekomendacja |
| --- | --- | --- |
| E-P1 | Biblioteka EBICS (nowa zależność). **Po próbie S-1 (§19): utrzymana z trzema warunkami, spełnionymi w adapterze (§20).** Sprawdzone 2026-12-18: `ebics-api/ebics-client-php`, licencja MIT, wersja 3.2.1 (27.08.2026), EBICS 3.0 i BTD, wymaga PHP ^8.5 i rozszerzeń bcmath, curl, dom, json, openssl, zip, zlib; potwierdzenie sterowane funkcją `setAckClosure`; nie weryfikuje sama skrótów kluczy banku; atrapa serwera tylko w płatnej wersji. Innych bibliotek PHP nie sprawdzono. | ta biblioteka w odbiorniku (osobny proces, §4), zablokowana wersja, po próbie S-1; licencja MIT zgodna z GPL modułu |
| E-P2 | Gdzie działa odbiornik: ten sam serwer co Dolibarr, osobny użytkownik systemu, PHP 8.5 CLI (pakiet systemowy albo kontener) | ten sam serwer, osobny użytkownik, timer systemu |
| E-P3 | Wersja camt.053 w BTD: przegląd R4 według arkusza banku 01765 podaje wersję 08 (ISO 2019) dla EBICS 3.0, a tabela mapowania SIX (fragment wyszukiwarki, nie sam dokument) podaje 04 dla odpowiednika Z53. Arkusza banku w tej sesji nie dało się pobrać (blokada sieci). | potwierdzić w arkuszu 01765 i w potwierdzeniu banku W-1; parser obsługuje obie wersje (`tryb-uzgadniaj.md` §9.4) |
| E-P4 | Retencja archiwum i dziennika (dane źródłowe księgowości) | bez usuwania automatycznego; okres według obowiązku przechowywania dokumentów, decyzja z biurem rachunkowym |
| E-P5 | Częstotliwość harmonogramu | raz dziennie rano w dni robocze + przycisk |
| E-P6 | Czy moduł ma pozwalać na import paczki EBICS na rachunku w trybie `import` (§9) | tak, wyłącznie ręcznie z podglądem |
| E-P7 | Struktura repozytorium: odbiornik w tym samym repozytorium (`ebics/`) czy osobnym | to samo repozytorium, osobny katalog i `composer.json` |
| E-P8 | Mechanizm hasła do kluczy | poświadczenie usługi systemu (szyfrowane przez system), kopia hasła offline |

## 14a. Decyzje właściciela (2026-12-19)

Właściciel przyjął wszystkie rekomendacje z §14 oraz dwie decyzje projektowe:

| Pozycja | Decyzja |
| --- | --- |
| E-P1 | `ebics-api/ebics-client-php` w odbiorniku, wersja zablokowana; ostateczne potwierdzenie po próbie S-1 (D6-0) |
| E-P2 | odbiornik na tym samym serwerze co Dolibarr, osobny użytkownik systemu, własne PHP 8.5 CLI, timer systemu |
| E-P3 | wersja camt.053 (04 czy 08) do potwierdzenia w piśmie banku W-1 (albo w arkuszu 01765); parser obsługuje obie |
| E-P4 | bez automatycznego usuwania archiwum i dziennika; okres ustalany z biurem rachunkowym według obowiązku przechowywania |
| E-P5 | raz dziennie rano w dni robocze plus przycisk „Pobierz” |
| E-P6 | na rachunku w trybie `import` paczka tylko ręcznie, z podglądem (§9) |
| E-P7 | to samo repozytorium, katalog `ebics/` z własnym `composer.json`, jedno wydanie; odbiornik opcjonalny |
| E-P8 | hasło do kluczy przez poświadczenie usługi systemu, kopia offline |
| §4 | rozdział odbiornik (osobny proces, klucze) / moduł (rejestr, kontrole, ekran) |
| §9 | brak automatycznego `writePlan()` z EBICS |

## 15. Plan przyrostów (po zatwierdzeniu)

| Przyrost | Zawartość | Zależy od | Poziom |
| --- | --- | --- | --- |
| D6-0 | Próba S-1 biblioteki bez banku; wynik dopisany do §5 i §14 | E-P1 | `deep` |
| D6-1 | Czysta logika: kontrola kontenera (§7.2 wiersz 1), odcisk wyciągu i porównanie treści ekonomicznej (§7.4), odczyt `CpyDplctInd` w `CamtParser`; EB-10, EB-13…EB-15 (część J) | — (może ruszyć przed N1) | `deep` |
| D6-2 | Odbiornik z atrapą transportu: blokada, archiwum, dziennik, kolejność potwierdzenia, przekazanie, klucze banku, lista zleceń; EB-01…EB-08, EB-17…EB-19, EB-21 | D6-0 | `deep` |
| D6-3 | Moduł: rejestracja paczek, kontrole, „Pobierz”, ekran, ponowne przetworzenie; EB-09, EB-11, EB-12, EB-16, EB-20, EB-22…EB-25 | D3 część 2 (rejestr dowodów, P6), D6-1 | `deep` |
| D6-4 | Instalacja na serwerze, procedury kluczy, próba S-2 na banku; EB-26 | W-1…W-3, D6-2, D6-3; nadzorowany | `deep` |

## 16. Stan

- 2026-12-25: **Obrona odbiornika (§22) i ciągłość wyciągów po okresie (§23) zrobione** (tryb max, sesja zadaniowa, zlecenie po przeglądzie `a29e490`, obie bramki). Bez zmian schematu, klucza importu, odcisku wyciągu, zależności i wersji. G2-3 z §20.6 zamknięte; do próby S-2 doszła lista §22.6. Dalej D6-4.
- 2026-12-19: **D6-3 zrobiony** (tryb max, sesja zadaniowa, obie bramki, §21): paczki z `incoming/` kontrolowane i rejestrowane w module, stan paczek w dwóch nowych tabelach (D63-a po analizie Fable [do potwierdzenia]), „Pobierz” tylko jako plik żądania, ponowne przetworzenie, plik rachunku `import` do zwykłego importu, sekcja „Odbiór EBICS” na `reconcile.php`, uprawnienie `ebics_fetch`. Dalej D6-4.
- 2026-12-19: D3 część 2 przyrost 2C zrobiony (`tryb-uzgadniaj.md` §29): rejestr dowodów `EvidenceRegistry::ingest()` z kanałem `ebics`, źródła na poziomie wyciągu (W-5; §7.4 poprawiony). D6-3 odblokowany w zakresie rejestru dowodów; powiązanie pliku z kontenerem paczki dokłada D6-3.
- 2026-12-19: **D6-2b zaimplementowany** (tryb max, wykonawca): adapter biblioteki, strażnik odpowiedzi (podpis, jeden segment, tylko pobranie), weryfikacja kluczy banku, lista zleceń, konfiguracja JSON z kontrolami startu, profil pierwszego banku (start odrzucony do W-1), polecenie `ebics/bin/receive`; zestaw `ebics/phpunit.xml` 57 testów na PHP 8.5; bramka 1 (§20.5); bramka 2 do uruchomienia. Dalej: D6-3 po D3 cz. 2; D6-4 po W-1…W-3.
- 2026-12-19: **D6-1 zaimplementowany** (tryb max): §17.
- 2026-12-19: **D6-0 (próba S-1) zrobiona**: założenie §5 potwierdzone, trzy warunki dla adaptera (§19). **D6-2a (rdzeń odbiornika) zaimplementowany**, obie bramki (§18). Dalej D6-2b (adapter biblioteki, konfiguracja, CLI, klucze banku).
- 2026-12-19: zatwierdzona przez właściciela, wszystkie rekomendacje przyjęte (§14a). Następny krok: D6-0 (próba S-1 biblioteki bez banku) albo D6-1 (czysta logika, może ruszyć przed N1), na słowo właściciela.
- 2026-12-18: specyfikacja napisana (tryb max), czeka na zatwierdzenie właściciela i odpowiedzi E-P1…E-P8. Decyzje (przyjęte przez właściciela 2026-12-19): rozdział odbiornik/moduł (§4), brak automatycznego zapisu dla trybu `import` (§9). Fakty o bibliotece pochodzą z odczytu jej źródeł i Packagist w tej sesji (podsumowanie, nie pełny audyt kodu); arkusz banku nieodczytany.

## 17. Przyrost D6-1: czysta logika (2026-12-19, tryb max)

Zakres z §15: kontrola kontenera (§7.2 wiersz 1), odcisk wyciągu i porównanie treści ekonomicznej (§7.4), odczyt `CpyDplctInd`. Bez bazy, bez I/O, bez ZIP: klasy w `core/class/Reconcile/`, objęte testem czystości UZG-03 (`ReconcilePurityContractTest`) i testem samodzielnego ładowania. Kod importu (`BankImport`, `EntryPlan`) nie używa `CamtParser`, więc plan importu się nie zmienia.

### 17.1 Kryteria i testy

| Kryterium | Test |
| --- | --- |
| D61-1 `CpyDplctInd` (COPY, CODU, DUPL) czytany w camt.053 v04 i v08, zapisany w `CanonicalStatement::copyDuplicateIndicator` i w `toArray()`; brak to `null`; inna wartość odrzuca dokument (`invalid_indicator`, ścieżka elementu) | `CamtParserCopyDuplicateTest` (8) |
| D61-2 Dokument powtórny (inne `Id`, numer 999, `LglSeqNb`, `MsgId`, `DUPL`) ma ten sam odcisk (klucz okresu i treść); `classify()` = `duplicate` (EB-13 J) | `StatementFingerprintTest::test_duplicate_document_has_the_same_fingerprint` |
| D61-3 Wersja komunikatu i kolejność wpisów nie zmieniają odcisku, także dla wpisów bez referencji o równych atrybutach różniących się statusem albo stornem | `…::test_message_version_and_entry_order_do_not_matter`, `…::test_reordering_entries_with_equal_composite_attributes_keeps_the_content` |
| D61-4 Ten sam rachunek i okres z inną kwotą: inna treść, `statement_content_conflict` (EB-15 J); każda zmiana ekonomiczna (saldo otwarcia i zamknięcia, brak wpisu, data księgowania i waluty, status, storno) zmienia treść; wyciągi bez okresu nie są w konflikcie przez sam okres | `…::test_same_period_with_different_money_is_a_content_conflict`, `…::test_every_economic_change_changes_the_content` (7), `…::test_statements_without_period_never_conflict_by_period` |
| D61-5 Inny rachunek, waluta albo okres: `new`; znana równa wersja wygrywa nad znaną sprzeczną | 2 testy |
| D61-6 Odcisk nie zależy od IBAN i go nie zawiera | 1 test |
| D61-7 Ta sama pozycja z pliku, z EBICS (DUPL 999) i z rekonstrukcji ma jedną tożsamość wpisu, gdy bank nadaje `AcctSvcrRef` (EB-14 J) | `…::test_same_position_from_file_ebics_and_reconstruction_has_one_identity` — zielony od razu: opisuje istniejące `EntryIdentity` |
| D61-8 Kontener: pusty, za dużo plików, nazwa niebezpieczna (`..`, podkatalog, `\`, ścieżka bezwzględna, litera dysku, plik ukryty, znak sterujący, pusta, spoza drukowalnego ASCII, dłuższa niż limit), nie-XML, nazwa powtórzona (bez wielkości liter), plik albo całość ponad limit, współczynnik kompresji ponad limit (też rozmiar skompresowany 0), opis zniekształcony (także nie-tablica, nazwa nie-tekst, rozmiar tekstem; zniekształcony rozmiar nie zaniża sumy) — odrzucenie; granice wszystkich limitów przyjęte; problem wskazuje pozycję, nie nazwę; limity muszą być dodatnie (EB-10 J) | `ContainerPolicyTest` (21) |

Decyzje (przyjęte przez właściciela 2026-12-19):

- **D61-a** Odcisk pomija szczegóły wpisów (`TxDtls`). Powód: dokument powtórny albo rekonstrukcja mogą mieć inną szczegółowość przy tych samych ruchach pieniędzy; szczegóły wiąże tożsamość szczegółu w rejestrze. Odrzucone: odcisk ze szczegółami (fałszywe konflikty).
- **D61-b** Kontener płaski, nazwy wyłącznie z drukowalnego ASCII: każdy podkatalog i każda nazwa z innymi znakami odrzucane (`ContainerPolicy`, komentarz klasy). Odrzucone: podkatalogi bez `..`, nazwy Unicode ze składaniem wielkości liter. Sprawdzić w S-2.
- **D61-c** Nieznana wartość `CpyDplctInd` odrzuca dokument, jak nieznany `CdtDbtInd`. Odrzucone: zapis surowej wartości.

### 17.2 Dowody Red

```
vendor/bin/phpunit --filter 'CamtParserCopyDuplicate|StatementFingerprint|ContainerPolicy'
Tests: 38, Assertions: 13, Errors: 35, Failures: 2.
Błędy (35): CamtParserCopyDuplicateTest::test_known_indicator_is_kept (6×), test_missing_indicator_is_null
  — LogicException: unknown_property: copyDuplicateIndicator (7);
  StatementFingerprintTest (10 z 11) — Class "…StatementFingerprint" not found;
  ContainerPolicyTest (18 z 19) — Class "…ContainerPolicy" not found.
Porażki (2): CamtParserCopyDuplicateTest::test_unknown_indicator_rejects_the_document
  (dokument z ORIG dziś przechodzi); ContainerPolicyTest::test_limits_must_be_positive
  (oczekiwany InvalidArgumentException, był Error braku klasy).

Po bramce 2 (2026-12-19), przed poprawką StatementFingerprint:
StatementFingerprintTest::test_reordering_entries_with_equal_composite_attributes_keeps_the_content
StatementFingerprintTest::test_statements_without_period_never_conflict_by_period
Tests: 16, Assertions: 65, Failures: 2.
```

Zielony od razu: D61-7 (charakterystyka istniejącej tożsamości wpisu).

### 17.3 Bramka 1

| Oś | Wynik |
| --- | --- |
| Niezaufany XML | nowe pole czytane istniejącym `text()` po wczytaniu bez `DOCTYPE` i z `LIBXML_NONET`; wartość spoza listy odrzuca dokument |
| Prywatność | odcisk z klucza rachunku podanego przez wywołującego, bez IBAN; problemy kontenera bez nazw plików |
| Pieniądze | odcisk na liczbach całkowitych w jednostkach minimalnych z modelu kanonicznego; bez float |
| Ścieżka importu | bez zmian (nie używa `CamtParser`) |
| Wpływ na silnik | `toArray()` wyciągu ma nowe pole, więc skrót w kluczu porządkowym `ReconcileEngine::statementKey()` się zmienia; skrót jest ostatnim rozstrzygnięciem kolejności, potrzebnym tylko dla wyciągów o tym samym okresie, numerze i `Id`; wyniki parowania bez zmian (pełny zestaw zielony) |

### 17.4 Kontrole

`vendor/bin/phpunit` po poprawkach z bramki 2: 449 testów OK (+49 względem 400 przed sesją D4; +45 w D6-1). `php -l` zmienionych plików na `php:8.0-cli`: czysto.

### 17.5 Bramka 2 (recenzent Opus, tylko odczyt)

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | średnia | wyciągi bez `FrToDt` miały wspólny klucz okresu, więc każdy następny dawał fałszywy konflikt | poprawione z Red: `periodKey` = null, konflikt tylko przy znanym okresie |
| G2-2 | średnia | odcisk zależał od kolejności wpisów bez referencji o równych atrybutach złożonych (numer kolejny w `EntryIdentity`) | poprawione z Red: wielozbiór atrybutów wpisu zamiast `EntryIdentity` |
| G2-3 | niska | skrót JSON+SHA-256 w trzech miejscach; błąd `json_encode` dawał pusty tekst i wspólny skrót | poprawione: `CanonicalHash::of()` z `JSON_THROW_ON_ERROR` w `EntryIdentity`, `ReconcileEngine`, `StatementFingerprint` (dla poprawnych danych skróty `EntryIdentity` bez zmian; w kluczu porządkowym silnika zmienia się tylko rozstrzygnięcie remisu) |
| G2-4 | niska | ujemny rozmiar zniekształconego wpisu zaniżał sumę | poprawione, test |
| G2-5 | niska | element listy nie-tablica rzucał TypeError | poprawione, test |
| G2-6 | niska | długość nazwy bez limitu; `strtolower` składa tylko ASCII | poprawione: limit nazwy z konfiguracji, nazwy wyłącznie ASCII (D61-b) |
| G2-7 | niska | rozjazd §7.4 i tabeli modelu w `tryb-uzgadniaj.md` §12.2; opis pola a tożsamość | poprawione |
| G2-8 | niska | brak testów granicy liczby plików, zniekształceń, salda zamknięcia, daty waluty, storna | dopisane |
| G2-9 | info | liczby Red w §17.2 nie sumowały się | poprawione (rozpisane) |
| G2-10 | info | wyrównanie `toArray()`, zawinięcie opisu fikstury | poprawione |

## 18. Przyrost D6-2a: rdzeń odbiornika z atrapą transportu (2026-12-19, tryb max)

Podział D6-2 (decyzja odwracalna, przyjęta przez właściciela 2026-12-19): **D6-2a** to rdzeń odbiornika niezależny od biblioteki — archiwum z zapisem trwałym, dziennik, blokada przebiegu, katalog przekazania, kolejność „zapis przed potwierdzeniem” — sprawdzany atrapą transportu; **D6-2b** to adapter biblioteki EBICS, plik konfiguracyjny, polecenie CLI, weryfikacja kluczy banku (§8.3), lista dozwolonych zleceń (§8.4) i odmowa startu w środowisku testowym (§8.5), po wyniku próby D6-0. Powód: rdzeń decyduje o tym, czy plik może zginąć, i da się go udowodnić bez biblioteki; adapter zależy od wyniku próby.

Kod: `ebics/src/` (E-P7), przestrzeń nazw `BankImport\Ebics`. Testy w głównym zestawie (`tests/Unit/Ebics/`), na PHP 8.1 i 8.3 w CI. Odbiornik nie ładuje Dolibarra; moduł go nie wywołuje.

### 18.1 Styk z transportem

`DownloadTransport::downloadOne(callable $persist): DownloadResult` pobiera najwyżej jedną paczkę. Transport (atrapa w testach, adapter biblioteki w D6-2b) wywołuje `$persist(string $orderData, string $transactionId): bool` po odszyfrowaniu, przed potwierdzeniem: `true` → potwierdzenie pozytywne, `false` → negatywne; wyjątek z `$persist` → brak potwierdzenia i wyjątek dalej (tak działa biblioteka według kodu `EbicsClient::downloadTransaction`; próba D6-0 to potwierdza albo obala). `DownloadResult`: brak danych albo paczka obsłużona (identyfikator transakcji).

### 18.2 Kryteria

| Nr | Kryterium | Test |
| --- | --- | --- |
| R-1 (EB-01) | brak danych: przebieg bez błędu, dziennik `run_started`, `no_data`, `run_finished`; archiwum puste | J |
| R-2 (EB-02, EB-07) | jedna paczka: `<sha256>.zip` bajtowo równy danym; zdarzenia `stored` → potwierdzenie pozytywne → `acknowledged` → `handed_over` w tej kolejności; kopia w `incoming/` równa | J |
| R-3 (EB-03) | błąd zapisu (archiwum niezapisywalne): potwierdzenie negatywne, `store_failed`, brak pliku w archiwum i w `incoming/`, przebieg kończy się po tej paczce | J |
| R-4 (EB-04) | ta sama paczka drugi raz (te same bajty): jeden plik, `duplicate_bytes`, potwierdzenie pozytywne | J |
| R-5 (EB-05) | wyjątek transportu po zapisie (błąd potwierdzenia): `ack_uncertain`, plik w archiwum i w `incoming/`, przebieg się kończy, wynik zgłasza niepewność | J |
| R-6 | wyjątek transportu przed zapisem: `transport_failed` (tylko klasa wyjątku, bez treści komunikatu), nic w archiwum | J |
| R-7 (EB-06, część) | pozostałości przerwanego zapisu (pliki tymczasowe) nie są paczkami: nie trafiają do `incoming/`, a następny przebieg je usuwa | J |
| R-8 (EB-08) | blokada zajęta: przebieg kończy się bez wywołania transportu, `run_skipped_locked`; żądania z `requests/` zostają | J |
| R-9 | żądania z `requests/` obsłużone przebiegiem są usuwane, `requests_served` z liczbą | J |
| R-10 | limit paczek na przebieg z konfiguracji: po jego osiągnięciu przebieg kończy się, reszta czeka w banku | J |
| R-11 (EB-21, część) | dziennik: wiersze JSON z czasem z zegara podanego przez wywołującego; nigdy treść paczki ani komunikat wyjątku | J |

### 18.3 Implementacja

`ebics/src/`: `DownloadTransport` (styk), `DownloadResult`, `DurableFile` (plik tymczasowy w katalogu docelowym → `fsync` → `chmod` → `rename` → `fsync` katalogu; przedrostek `.partial-`), `PackageArchive` (`<sha256>.zip`, `0600`, te same bajty = `alreadyArchived`, ta sama nazwa z inną treścią = wyjątek, nic nie nadpisane), `ReceiptJournal` (JSON w wierszu, `fsync` po każdym, pola z listy dozwolonej), `RunLock` (`flock` nieblokujący), `Spool` (kopia do `incoming/` z trybem z konfiguracji, żądania `requests/*.json`), `Receiver` (przebieg), `RunReport`. Składnia PHP 8.0 (lint CI), wykonanie wymaga PHP 8.1+ (`fsync`), odbiornik i tak działa na 8.5 (E-P2). `composer.json`: `autoload-dev` dla `BankImport\Ebics\` (tylko testy; odbiornik dostanie własny `composer.json` w D6-2b).

Decyzje (przyjęte przez właściciela 2026-12-19):

- **D62-a** Po każdej niepewności (błąd zapisu, wyjątek transportu, błąd przekazania) przebieg się kończy; następny zaczyna od stanu banku i archiwum. Odrzucone: ponawianie w tym samym przebiegu (ryzyko powtarzania błędu wobec banku).
- **D62-b** Błąd zapisu → potwierdzenie negatywne (bank zachowuje dane). Odrzucone: brak potwierdzenia (transakcja wisi do wygaśnięcia po stronie banku).
- **D62-c** Dziennik zapisuje przy wyjątku tylko nazwę klasy; komunikaty biblioteki mogą zawierać tekst odpowiedzi banku.

### 18.4 Dowody Red

```
vendor/bin/phpunit --filter ReceiverTest        (przed ebics/src/)
Tests: 11, Assertions: 1, Errors: 11.
  10× Error: Interface "BankImport\Ebics\DownloadTransport" not found
   1× Error: Class "BankImport\Ebics\PackageArchive" not found   (R-7)
```

Pierwsza implementacja: 10/11 zielonych; R-3 nie przechodził, bo test odbierał archiwum prawo zapisu przez `chmod 0500`, a testy w kontenerze biegną jako root. Poprawiony test (archiwum zastąpione plikiem) → 11/11. `PackageArchiveTest` (2) dopisany po implementacji jako test charakterystyki (bez Red): niezgodna treść pod nazwą skrótu, uprawnienia `0600` i trybu `incoming/`.

### 18.5 Bramka 1

| Oś | Wynik |
| --- | --- |
| Utrata pliku | potwierdzenie pozytywne tylko po `stored`/`duplicate_bytes` (R-2 sprawdza archiwum i dziennik w chwili potwierdzenia); błąd zapisu → negatywne (R-3); niepewność → paczka w archiwum i w `incoming/` (R-5) |
| Duplikaty | te same bajty → jeden plik (R-4); moduł i tak rozpoznaje treść ekonomiczną (§17) |
| Przerwanie | plik docelowy powstaje wyłącznie przez `rename` po `fsync`; pozostałości `.partial-*` usuwane na starcie (R-7) |
| Prywatność | dziennik: lista dozwolonych pól, klasa wyjątku bez komunikatu (R-6, R-11) |
| Współbieżność | `flock` nieblokujący; żądania zostają przy zajętej blokadzie (R-8) |
| Ograniczenia | `fsync` katalogu działa na Linuksie; na innych systemach może nie być dostępny (odbiornik jest dla Linuksa, E-P2). Pełne przerwanie procesu (sygnał w środku zapisu) nie jest testowane jednostkowo; dowodem jest kolejność operacji i R-7 |

### 18.6 Bramka 2 (recenzent Opus, tylko odczyt)

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | **wysoka** | brak odtworzenia `incoming/` z archiwum: przerwanie albo błąd między potwierdzeniem a przekazaniem gubiły paczkę dla modułu (bank już potwierdzony) | poprawione z Red: każdy przebieg najpierw przekazuje paczki z archiwum, których nie ma w `incoming/` (`Receiver::recoverHandovers`) |
| G2-2 | średnia | `rename()` po cichu zastępuje istniejący cel | poprawione z Red: archiwum tworzy nazwę przez `link()` (odmowa przy istniejącym celu); wyścig dwóch procesów → ponowne sprawdzenie skrótu |
| G2-3 | średnia | brak testów: błąd dziennika przy `stored` (bez potwierdzenia), błąd przekazania, duplikat w środku przebiegu | dopisane; pierwszy z Red (raport zgłaszał niepewność zamiast błędu), drugi pokrywa test G2-1, trzeci zielony od razu |
| G2-4 | średnia | istniejący plik w archiwum (np. po przerwaniu przed `fsync` katalogu) potwierdzany bez utrwalenia | poprawione: `DurableFile::syncExisting()` przed potwierdzeniem duplikatu (bez testu: `fsync` nieobserwowalny w teście) |
| G2-5 | niska | przyczyna błędu niewidoczna (tylko klasa) | poprawione z Red: `ReceiverFailure` z własnym kodem, pole `reason` w dzienniku |
| G2-6 | niska | wartości pól dziennika niesprawdzane; niepoprawne UTF-8 od banku blokowało paczkę | poprawione z Red: tylko wartości skalarne, `JSON_INVALID_UTF8_SUBSTITUTE` |
| G2-7 | niska | nowy plik dziennika bez `fsync` katalogu | poprawione |
| G2-8 | niska | wyjątek z `$persist` (np. dziennik) raportowany jako niepewne potwierdzenie | poprawione z Red (test G2-3): `failed`, potwierdzenie na pewno nie odeszło |
| G2-9 | niska | brak danych po zapisie gubił przekazanie | poprawione z Red: `ack_uncertain` i przekazanie |
| G2-10 | niska | żądania zużywane także po nieudanym przebiegu, nieopisane | opisane: D62-d |
| G2-11 | niska | istniejąca kopia w `incoming/` przyjmowana bez sprawdzenia | poprawione z Red: kopia o innej treści zastępowana z archiwum, treść archiwum sprawdzana względem nazwy |
| G2-12 | info | powielony przepis na nazwę w teście, zbędny alias `TEMP_PREFIX`, pełna nazwa klasy w teście | poprawione |
| G2-13 | info | uchwyt nie zamykany przy błędzie `fsync`; `glob` z `[`/`*` w ścieżce | poprawione: `scandir` (`DurableFile::names`) |
| G2-14 | info | `PackageArchiveTest` bez Red | przyjęte jako odstępstwo, zapisane w §18.4; testy dopisane po bramce 2 mają Red |

Dowód Red poprawek bramki 2 (przed zmianą `ebics/src/`): `Tests: 21, Assertions: 76, Failures: 7` — 2 w `PackageArchiveTest` (cel zastąpiony; uszkodzona kopia zostawiona), 5 w `ReceiverTest` (brak odtworzenia przekazania; raport bez `failed`; brak `reason`; UTF-8 blokuje paczkę; brak przekazania po „brak danych”). Po poprawkach: 21/21, pełny zestaw 470 OK, lint PHP 8.0 czysty.

Dodatkowe decyzje (przyjęte przez właściciela 2026-12-19):

- **D62-d** Żądania z `requests/` są zużywane przez każdy przebieg, który doszedł do pobierania, także nieudany; przebieg zapisuje wynik w dzienniku, a ekran modułu pokazuje stan z dziennika. Odrzucone: ponawianie żądań do skutku (pętla wobec banku).
- **D62-e** Moduł nie usuwa plików z `incoming/` (retencja według E-P4); brak kopii oznacza zaległość do odtworzenia z archiwum. Gdyby moduł miał kiedyś usuwać kopie, odtworzenie musi przejść na dziennik przekazań.
- Znane ograniczenie: uszkodzony plik w archiwum (nazwa ≠ treść) daje przy każdym przebiegu potwierdzenie negatywne dla tej paczki i `reason = archive_content_mismatch`; naprawa ręczna (procedura w D6-4).

## 19. Próba S-1 biblioteki (D6-0, 2026-12-19, tryb max)

Bez banku i bez sieci (`--network none`): atrapa banku za `HttpClientInterface`, klucze i certyfikaty wygenerowane lokalnie, dane fikcyjne. Biblioteka `ebics-api/ebics-client-php` v3.2.1 (`c0cd3d4`), PHP 8.5 (obraz Dolibarra + `bcmath`). Kod próby: `docs/spikes/ebics-s1/`. Wykonawca: agent Opus (tryb max), raport sprawdzony w sesji przez odczyt źródeł biblioteki (`EbicsClient::downloadTransaction`, `transferReceipt`, `ResponseHandler::verifyAuthSignature`).

| Pytanie (§5) | Wynik |
| --- | --- |
| Żądanie BTD | `<AdminOrderType>BTD</AdminOrderType><BTDOrderParams><Service><ServiceName>EOP</ServiceName><Scope>CH</Scope><Container containerType="ZIP"/><MsgName version="08">camt.053</MsgName></Service>…`, H005. EBICS 3.0 wymaga certyfikatów X.509 (bez nich `CertificateEbicsException`) |
| Co dostaje funkcja potwierdzenia | `getOrderData()` = kontener ZIP bajt w bajt jak u banku (SHA-256 równe) |
| Kolejność | inicjalizacja → funkcja (zapis) → potwierdzenie; w chwili wywołania funkcji potwierdzenia nie ma |
| `true` / `false` | `ReceiptCode` 0 / 1; przy `false` wywołanie wraca normalnie z danymi (bez wyjątku) |
| Wyjątek w funkcji | żadne potwierdzenie nie odchodzi; wyjątek wychodzi bez zmian (klasa, komunikat, kod) |
| Błąd potwierdzenia | wyjątek z `post()` wychodzi; kod 091101 → `TxUnknownTxidException`, 061099 → `InternalErrorException`; 011001 bez wyjątku. Funkcja zawsze już wykonana |
| 090005 | `NoDownloadDataAvailableException` (kod 90005); funkcja niewywołana, bez potwierdzenia |
| Podpis odpowiedzi | **odpowiedź bez `AuthSignature` jest przyjmowana**; podpisana kluczem banku przyjęta; zmieniona po podpisie odrzucona (`SignatureEbicsException`) przed funkcją |
| Wiele segmentów | **odpowiedź transferu zgodna ze schematem H005 (bez `TransactionKey`) kończy się `TypeError`** w `ResponseHandler.php:157`, przed funkcją i bez potwierdzenia (nic nie ginie, ale paczka nie da się pobrać); z `TransactionKey` w każdej odpowiedzi działa |
| Limity | z kodu (nie testowane): Base64, AES i zlib odrzucają dane ponad 10 MB |

Wniosek: założenie §5 („zapis w funkcji, potem potwierdzenie; wyjątek ⇒ brak potwierdzenia”) **potwierdzone**; `Receiver` (D6-2a) i atrapa `ScriptedTransport` odpowiadają zachowaniu biblioteki. E-P1 utrzymane z trzema warunkami dla D6-2b ([do potwierdzenia]):

1. **Wymuszenie podpisu banku:** adapter opakowuje klienta HTTP i odrzuca każdą odpowiedź na zlecenia pobrania bez `AuthSignature`, zanim zobaczy ją biblioteka (biblioteka sama tego nie robi).
2. **Wiele segmentów:** błąd biblioteki zgłosić autorowi; do poprawki adapter odmawia paczek wielosegmentowych czytelnym błędem (`multi_segment_unsupported`) zamiast `TypeError`, a odbiór dzienny mieści się w jednym segmencie. Odrzucone: wstrzykiwanie klucza transakcji do odpowiedzi transferu (zmiana treści odpowiedzi banku w adapterze). Rozmiar segmentu i paczki sprawdzić w S-2.
3. **Certyfikaty X.509** dla EBICS 3.0: procedura kluczy (§8.2) obejmuje certyfikaty; które (samopodpisane czy wystawione) — według wymagań banku w W-1.

## 20. Przyrost D6-2b: adapter biblioteki, konfiguracja, CLI (2026-12-19, tryb max)

Zakres z §18 (podział D6-2) i trzy warunki z §19. Kod w `ebics/src/` (przestrzeń `BankImport\Ebics`), polecenie `ebics/bin/receive`, profil banku `ebics/profiles/`. Odbiornik dostaje własny pakiet Composera (`ebics/composer.json`, PHP ^8.5, `ebics-api/ebics-client-php` w wersji dokładnie 3.2.1, `ebics/composer.lock` w repozytorium, `ebics/vendor/` poza repozytorium). Moduł (główny `composer.json`) nie zależy od biblioteki (E-P1, E-P7). Testy D6-2b w osobnym zestawie `ebics/phpunit.xml` (`ebics/tests/`) na PHP 8.5 z bcmath, wyłącznie z atrapą banku w procesie (`docker run --network none`); rdzeń z D6-2a zostaje w głównym zestawie. Składnia `ebics/src` i `ebics/tests` zgodna z PHP 8.0 (lint CI).

### 20.1 Elementy

| Element | Rola |
| --- | --- |
| `EbicsLibraryTransport` (`DownloadTransport`) | przed każdym zleceniem sprawdza klucze banku (`BankKeyVerifier`); buduje zlecenie BTD (EBICS 3.0, H005) z `BtdParameters`, bez zakresu dat; `RequestContext::setAckClosure` wywołuje `$persist($transaction->getOrderData(), $transaction->getId())` i zwraca jego wynik; `NoDownloadDataAvailableException` → `DownloadResult::noData()`, każdy inny wyjątek wychodzi bez zmian. Klient HTTP biblioteki to zawsze `DownloadResponseGuard` wokół klienta podanego z zewnątrz. Wynik biblioteki bez parsowania (format „text”): odbiornik nie rozpakowuje niezaufanego kontenera, robi to moduł (§7.2) |
| `DownloadResponseGuard` (`HttpClientInterface`) | §19 warunek 1 i 2 oraz druga linia EB-18: wysyła tylko żądania `ebicsRequest` H005 w fazie `Initialisation` z typem zlecenia z listy pobrań (`AllowedOrders::DOWNLOAD`) albo `Receipt`; żądanie fazy `Transfer` nigdy nie wychodzi (`multi_segment_unsupported`); odpowiedź bez dokładnie jednego `AuthSignature` w korzeniu `ebicsResponse` → `response_unsigned`; odpowiedź inicjalizacji z `NumSegments` > 1 albo `lastSegment="false"` → `multi_segment_unsupported` — wszystko zanim odpowiedź zobaczy biblioteka |
| `BankKeyVerifier` | §8.3: dla klucza uwierzytelnienia (X002) i szyfrowania (E002) banku w pliku kluczy porównuje skrót certyfikatu ze wzorcem z konfiguracji i sprawdza, że klucz publiczny w pliku kluczy jest kluczem z certyfikatu |
| `AllowedOrders` | §8.4: stała lista typów zleceń (pobranie: BTD; klucze: INI, HIA, HPB) |
| `BtdParameters` | parametry BTD (usługa, zakres, komunikat, wersja, kontener) z profilu i konfiguracji |
| `ReceiverConfig` | wczytanie i walidacja pliku konfiguracyjnego JSON i profilu banku, kontrole startu (§8.5, §10) |
| `ReceiverApplication`, `ExitCode`, `bin/receive` | złożenie: konfiguracja → hasło (poświadczenie usługi) → plik kluczy → `Receiver` z `EbicsLibraryTransport` → jeden przebieg → kod wyjścia |

Co porównuje `BankKeyVerifier` (ustalone w źródłach biblioteki 3.2.1): dla EBICS 3.0 biblioteka liczy skrót klucza banku w `DigestResolverV3::confirmDigest()` (ten sam, który drukuje w liście inicjalizacyjnym `BankLetterService`): `bin2hex(openssl_x509_fingerprint(certyfikat, 'sha256'))`, czyli SHA-256 certyfikatu X.509 w postaci DER, szesnastkowo małymi literami. Odbiornik woła ten sam `DigestResolverV3`, nie liczy skrótu sam. Wzorzec z konfiguracji może mieć spacje, dwukropki i wielkie litery (zapis z listu banku) — przed porównaniem są usuwane; po normalizacji musi mieć 64 znaki szesnastkowe. Klucz publiczny biblioteka bierze przy weryfikacji podpisu z pola klucza, nie z certyfikatu; plik kluczy przechowuje oba osobno, więc odbiornik sprawdza też ich zgodność (moduł i wykładnik). **Do sprawdzenia z listem banku w W-1:** czy bank podaje skrót certyfikatu (jak wyżej), czy skrót samego klucza publicznego (EBICS 2.x); w drugim przypadku zmienia się tylko funkcja skrótu w `BankKeyVerifier`.

### 20.2 Konfiguracja

Plik konfiguracyjny odbiornika to JSON (poza katalogiem WWW, właściciel użytkownik odbiornika), profil banku to JSON w `ebics/profiles/<nazwa>.json`. Klucze pliku konfiguracyjnego: `environment` (`production` | `test`), `profile` (nazwa profilu), `bank` (`url`, `host_id`, `partner_id`, `user_id`), `btd` (opcjonalnie: nadpisania parametrów profilu), `bank_key_digests` (`authentication`, `encryption`), `keyring` (`file`, `password_credential`), `paths` (`archive`, `journal`, `lock`, `incoming`, `requests`), `incoming_mode` (ósemkowo, np. `"0640"`), `max_packages_per_run`, `http` (`timeout_seconds`, `connect_timeout_seconds`). Nieznany klucz, brak klucza, zły typ, pusta wartość → odmowa startu z kodem i ścieżką klucza (bez wartości). Hasło do pliku kluczy: plik poświadczenia `password_credential` w katalogu `$CREDENTIALS_DIRECTORY` (mechanizm poświadczeń usługi systemd, E-P8), nigdy w pliku konfiguracyjnym.

Kontrole startu (każda kończy się kodem `ExitCode::START_REFUSED` bez żadnego żądania do banku): `environment = test` (odbiornik ma zawsze klucze, więc w środowisku testowym nie startuje wcale, §8.5, W-4); adres banku nie `https` albo z danymi logowania; host adresu spoza `allowed_hosts` profilu (pusta lista = każdy host odrzucony); profil nieznany albo bez kompletu parametrów BTD po nałożeniu nadpisań; wersja EBICS profilu inna niż 3.0; wzorzec skrótu klucza banku w złym formacie; brak katalogów z `paths`; brak pliku kluczy albo plik dostępny dla grupy lub innych (§8.1); zapis dla grupy lub innych albo dowiązanie w ścieżkach z §22.3; brak poświadczenia z hasłem.

Profil pierwszego banku (`ebics/profiles/postfinance.json`): EBICS 3.0, usługa EOP, zakres CH, komunikat camt.053, kontener ZIP, **bez wersji komunikatu** (E-P3: 04 czy 08 potwierdza W-1, administrator wpisuje ją w `btd.message_version`) i z **pustą listą hostów** (adres serwera zna dopiero list banku; host dopisuje się w przeglądzie zmiany profilu). Do tego czasu start jest odrzucany.

### 20.3 Kryteria i testy

| Nr | Kryterium | Test (`ebics/tests/`) |
| --- | --- | --- |
| B-1 | zlecenie BTD H005 z parametrami z `BtdParameters` (inne wartości niż profil pierwszego banku, więc nic wpisanego na sztywno), bez zakresu dat; `$persist` dostaje kontener bajt w bajt i identyfikator transakcji banku; `true` → `ReceiptCode` 0, wynik `handled(tx)` | `EbicsLibraryTransportTest::test_b1_btd_order_from_parameters_persists_exact_bytes_then_positive_receipt` |
| B-2 | `false` z `$persist` → `ReceiptCode` 1, wynik `handled(tx)` | `…::test_b2_negative_persist_result_sends_negative_receipt` |
| B-3 | brak danych (090005, podpisany) → `noData()`, `$persist` niewywołany, bez potwierdzenia | `…::test_b3_no_data_is_no_data_without_persist_or_receipt` |
| B-4 | wyjątek z `$persist` wychodzi bez zmian, potwierdzenie nie odchodzi; inny błąd banku (np. 091101 przy potwierdzeniu) wychodzi jako wyjątek biblioteki | `…::test_b4_persist_exception_propagates_without_receipt`, `…::test_b4_other_bank_error_propagates` |
| B-5 | przez `Receiver` (rdzeń D6-2a): paczka w archiwum i w `incoming/` przed pozytywnym potwierdzeniem; dziennik `stored`, `acknowledged`, `handed_over` | `…::test_b5_receiver_with_library_archives_before_positive_receipt` |
| B-6 (§19 w. 1) | odpowiedź bez podpisu na inicjalizację z danymi, na „brak danych” i na potwierdzenie → `ReceiverFailure('response_unsigned')`; przy inicjalizacji `$persist` niewywołany i brak potwierdzenia; podpis zmieniony po podpisaniu odrzuca biblioteka (charakterystyka, zmiana w `header`); podpis w `body`, podwójny albo w obcej przestrzeni nazw → `response_unsigned` (charakterystyka, po bramce 2) | `DownloadResponseGuardTest::test_b6_*` (7) |
| B-7 (§19 w. 2) | `NumSegments` 2 albo `lastSegment="false"` → `multi_segment_unsupported`; jedno żądanie do banku, bez `$persist`, transferu i potwierdzenia | `…::test_b7_*` (2) |
| B-8 (EB-18, w czasie pracy) | strażnik nie wysyła żądania inicjalizacji innego typu niż z `AllowedOrders::DOWNLOAD`, żądania fazy `Transfer` ani żądania bez fazy | `…::test_b8_*` (3) |
| B-9 (EB-17) | zgodne skróty i klucz = certyfikat → pobranie idzie; niezgodny skrót (X002 albo E002), brak wzorca, brak certyfikatu banku, klucz publiczny ≠ klucz certyfikatu → `ReceiverFailure`, **zero żądań do banku**; wzorzec w zapisie z listu (spacje, wielkie litery) przyjęty | `BankKeyVerifierTest` (8) |
| B-10 (EB-18) | test kontraktowy: w kodzie `ebics/src` i `ebics/bin` (bez komentarzy) tylko klasy zleceń biblioteki z `AllowedOrders`; żaden identyfikator ani tekst z „upload” ani typ BTU/FUL; skaner znajduje BTD (niepusty) i wykrywa wstawione naruszenie | `AllowedOrdersContractTest` (3) |
| B-11 (§10) | konfiguracja wzorcowa wczytana; nadpisanie parametru BTD; brak klucza, nieznany klucz, zły typ, niepoprawny JSON, zły wzorzec skrótu, brak katalogu → odmowa z kodem i ścieżką klucza bez wartości | `ReceiverConfigTest` |
| B-12 (EB-19) | `environment = test` → `test_environment_with_keys`; host spoza listy profilu, pusta lista, adres nie-https → odmowa; plik kluczy dostępny dla innych → odmowa | `ReceiverConfigTest::test_b12_*` |
| B-13 | profil pierwszego banku z repozytorium: parametry BTD jak w §2, pusta lista hostów, bez wersji komunikatu → start odrzucony | `ReceiverConfigTest::test_b13_*` |
| B-14 | kod wyjścia: 0 (pobrano albo brak danych), 1 `failed` (ma pierwszeństwo), 2 `uncertain`, 3 blokada zajęta, 78 odmowa startu — nazwane stałe | `ExitCodeTest` |
| B-15 | `ReceiverApplication` z atrapą banku: przebieg z paczką → 0, archiwum; niezgodny klucz banku → 1, zero żądań, dziennik `transport_failed` z `bank_key_mismatch`; potwierdzenie bez podpisu → 2; odmowa startu → 78, na stderr tylko kod; `bin/receive` bez `--config` i z konfiguracją odrzuconą → 78 (proces potomny, bez sieci) | `ReceiverApplicationTest` |
| B-16 (EB-21) | dziennik i stderr bez treści paczki, IBAN z fikstury, tekstu odpowiedzi banku i haseł we wszystkich scenariuszach B-15 | `ReceiverApplicationTest::test_b16_*` |

Uruchomienie: zestaw odbiornika `cd ebics && composer install` (repozytorium VCS z `no-api`: źródło przez https, commit `c0cd3d4`; w CI `--prefer-dist`) (biblioteka wymaga PHP 8.5; poza kontenerem z PHP 8.5 dodać `--ignore-platform-req=php --ignore-platform-req=ext-bcmath`), potem `docker build -t ebics-spike-php:8.5 docs/spikes/ebics-s1/docker` i `docker run --rm --network none -v "$PWD":/w -w /w/ebics ebics-spike-php:8.5 vendor/bin/phpunit`; CI: zadanie `ebics` (PHP 8.5, bcmath). Główny zestaw bez zmian: `vendor/bin/phpunit`.

### 20.4 Dowody Red

Wszystkie testy napisane przed kodem `ebics/src/` tego przyrostu (bez `AllowedOrders`, `BtdParameters`, `DownloadResponseGuard`, `BankKeyVerifier`, `EbicsLibraryTransport`, `ReceiverConfig`, `ExitCode`, `ReceiverApplication`, `bin/receive`, `profiles/`):

```
docker run --rm --network none … ebics-spike-php:8.5 vendor/bin/phpunit      (PHP 8.5.14, PHPUnit 12.5.50)
Tests: 57, Assertions: 17, Errors: 54, Failures: 2, Warnings: 2.
Błędy (54): Class "BankImport\Ebics\EbicsLibraryTransport" not found (18: B-1…B-9 przez transport),
  "…\ReceiverConfig" not found (16), "…\ExitCode" not found (12: B-14 i B-15/B-16 przez stałe),
  "…\DownloadResponseGuard" not found (3: B-8), "…\ReceiverApplication" not found (2),
  "…\BankKeyVerifier" not found (1: normalizacja), "…\AllowedOrders" not found (1), JsonException (1: brak profilu).
Porażki (2): AllowedOrdersContractTest — „skaner musi widzieć zlecenie pobrania (test nie jest pusty)”
  (brak kodu adaptera); EbicsLibraryTransportTest::test_b4_other_bank_error_propagates („zapis był przed
  potwierdzeniem”: 0 wywołań). Ostrzeżenia (2): brak ebics/bin/receive i ebics/profiles/postfinance.json.
```

Zielony od razu: `AllowedOrdersContractTest::test_b10_comments_are_not_code` (sprawdza sam skaner testu, nie kod odbiornika). Pierwsza implementacja: 56/57; porażka `test_b11_reference_configuration_loads` z kolejności kluczy w oczekiwanej tablicy (poprawiony test: porównanie bez kolejności), potem 57/57.

Kontrola siły testów (mutacje kodu, każda cofnięta): bez wymuszenia podpisu 4 porażki; bez odmowy wielu segmentów w odpowiedzi inicjalizacji 1 (dwa segmenty zatrzymuje i tak odmowa żądania transferu — druga linia); bez weryfikacji kluczy 6; bez zgodności klucz–certyfikat 1; bez odmowy środowiska testowego 2; bez kodu `failed` 3; bez listy zleceń w strażniku 1.

### 20.5 Bramka 1

| Oś | Wynik |
| --- | --- |
| Utrata pliku | `$persist` jest funkcją potwierdzenia biblioteki: potwierdzenie pozytywne tylko po zapisie i wpisie `stored` (B-5 sprawdza archiwum i dziennik w chwili potwierdzenia); wyjątek z `$persist` → brak potwierdzenia (B-4); odmowy strażnika przy inicjalizacji są przed zapisem i bez potwierdzenia (bank zatrzymuje dane); odmowa odpowiedzi na potwierdzenie → `ack_uncertain`, paczka w archiwum (B-15) |
| Autentyczność banku | podpis wymagany na każdej odpowiedzi (B-6), klucz banku zgodny z listem i z certyfikatem przed każdym zleceniem (B-9); zmieniona odpowiedź odrzucana przez bibliotekę — sprawdzone tylko dla zmiany w podpisanym `header` (zob. §20.6 G2-3) |
| Wyłącznie odbiór | lista zleceń statycznie (B-10) i w czasie pracy (B-8): strażnik nie wysyła niczego poza inicjalizacją BTD i potwierdzeniem |
| Niezaufane dane | odbiornik nie rozpakowuje kontenera (format „text”); konfiguracja i profil to JSON (bez wykonywania kodu), każdy klucz sprawdzany, nieznane odrzucane |
| Prywatność (EB-21) | stderr: kod przyczyny i klasa wyjątku; dziennik bez zmian w zasadach (§18); B-16 sprawdza brak IBAN, nazwy pliku z kontenera, tekstu odpowiedzi banku, hasła, materiału PEM i adresu banku. Rejestrator biblioteki (`ArrayLogger`) trzyma tekst odpowiedzi banku tylko w pamięci procesu i niczego nie zapisuje |
| Sekrety | hasło tylko z poświadczenia usługi; plik kluczy `0600` wymagany (start odrzucony przy bitach grupy/innych); cURL wyłącznie HTTPS z weryfikacją certyfikatu i bez przekierowań |
| Duplikacja | opis wyjątku jeden (`Receiver::describe`, teraz publiczny, używany też przez polecenie); normalizacja skrótu jedna (`BankKeyVerifier::normalizeDigest`, używana przez konfigurację); `FakeEbicsBank` przenosi atrapę z próby S-1 (zamrożony dowód w `docs/spikes/`) i podpis z pomocnika testów biblioteki (niedostępny przez autoload, składnia 8.5) |
| Wartości na sztywno | parametry BTD, host, ścieżki, limity, tryb plików, czasy HTTP z konfiguracji/profilu; stałe nazwane: fazy i przestrzeń nazw H005, kody wyjścia, opcje cURL, wzorce nazw |
| Ograniczenia | ścieżka produkcyjna cURL (`ReceiverApplication` bez wstrzykniętego klienta) nie jest wykonywana w testach (zakaz łączenia z bankiem); próba S-2 (EB-26) |

Decyzje (przyjęte przez właściciela 2026-12-19):

- **D62b-a** Konfiguracja i profil w JSON. Odrzucone: plik PHP zwracający tablicę (kod wykonywany z prawami użytkownika, który ma klucze; komentarze zastępuje §20.2).
- **D62b-b** `environment = test` zawsze odmawia startu (odbiornik zawsze ma klucze, §8.5 dosłownie). Odrzucone: rozpoznawanie „kluczy produkcyjnych” po liście skrótów (lista certyfikatów produkcyjnych na serwerze testowym, krucha).
- **D62b-c** Profil pierwszego banku bez wersji komunikatu i z pustą listą hostów; start odrzucony do W-1. Odrzucone: wersja 08 i host z przeglądu R4 jako domyślne (fakt niepotwierdzony, E-P3).
- **D62b-d** Weryfikacja kluczy banku w transporcie przed każdym zleceniem: niezgodność to `transport_failed` z przyczyną w dzienniku (widoczna w module), kod 1; żądania z `requests/` zużyte (D62-d). Odrzucone: sprawdzenie tylko przy starcie polecenia (brak wpisu w dzienniku, transport bez zabezpieczenia).
- **D62b-e** Kody wyjścia 0/1/2/3/78, `failed` przed `uncertain`; blokada zajęta to 3 (w D6-4 jednostka systemd z `SuccessExitStatus=3`, jeśli ma nie alarmować). Odrzucone: blokada jako 0 (żądanie wyraźnie odróżnialne).
- **D62b-f** Odpowiedź bez podpisu odrzucana także dla „brak danych” i błędów banku (`response_unsigned` zamiast kodu banku). Odrzucone: przepuszczanie niepodpisanych błędów (podrobione „brak danych” ukrywałoby paczki). Do sprawdzenia w S-2, czy bank podpisuje odpowiedzi błędów (schemat H005 wymaga `AuthSignature`).
- **D62b-g** Strażnik odmawia też żądania transferu (druga linia warunku 2). Odrzucone: tylko kontrola odpowiedzi inicjalizacji.
- **D62b-h** Biblioteka z repozytorium VCS w `ebics/composer.json`: Packagist podaje dla 3.2.1 commit `11c2caf`, którego nie ma w repozytorium (znacznik `v3.2.1` wskazuje `c0cd3d4`, ten z próby S-1; instalacja z Packagist się wywraca). `composer.lock` blokuje `c0cd3d4`. Odrzucone: metadane Packagist (nieinstalowalne), `dev-master#c0cd3d4` (bez wersji).
- **D62b-i** Wynik zlecenia bez parsowania (format „text”). Odrzucone: `zip_files` (rozpakowanie niezaufanego kontenera w procesie z kluczami, a wyjątek parsera po pozytywnym potwierdzeniu dawałby fałszywe `ack_uncertain`).
- **D62b-j** Komplet pięciu parametrów BTD wymagany. Odrzucone: opcjonalny zakres i kontener dla innych banków (zmiana przy następnym profilu).
- **D62b-k** Skrót klucza banku = SHA-256 certyfikatu (jak `DigestResolverV3`) plus zgodność klucza z certyfikatem; do sprawdzenia z listem banku w W-1 (§20.1).

Bramka 2 (niezależny recenzent Opus, tylko odczyt): do uruchomienia przez sesję główną przed dodaniem do indeksu.

Otwarte: zgłoszenie błędu wielu segmentów autorowi biblioteki (§19 w. 2, poza repozytorium); instrukcja instalacji odbiornika (jednostka systemd, poświadczenie, uprawnienia katalogów) w D6-4; wpis w `ChangeLog.md` dopiero, gdy odbiornik da się użyć (D6-3/D6-4).

### 20.6 Bramka 2 (recenzent Opus, tylko odczyt, sesja główna)

0 wysokich. Wszystkie twarde wymagania potwierdzone przez recenzenta: na zewnątrz wychodzi tylko inicjalizacja BTD H005 i potwierdzenie; dokładnie jeden `AuthSignature` w korzeniu każdej odpowiedzi; klucze banku sprawdzane przed `executeDownloadOrder`; zapis przed potwierdzeniem zgodny z 3.2.1; odmowa startu dla `environment=test` i pustej listy hostów; lock: tylko biblioteka `c0cd3d4` i zależności deweloperskie PHPUnit.

| # | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2-1 | średnia | `FileKeyringManager::loadKeyring()` niczego nie odszyfrowuje: złe hasło przechodziło start i każdy przebieg harmonogramu kończył się kodem 1 zamiast 78 | poprawione z Red: start sprawdza klucz prywatny podpisu hasłem (`CryptService::checkPrivateKey`) → `keyring_password_wrong`, kod 78; brak klucza → `keyring_incomplete` |
| G2-2 | średnia | brak testów podpisu w `body`, podwójnego, w obcej przestrzeni nazw | dopisane (3, charakterystyka — strażnik już odrzucał); atrapa banku: `signaturePlacement` |
| G2-3 | niska | biblioteka przyjmuje `DigestValue` obejmujący tylko `header`; gdyby bank podpisywał tylko nagłówek, `DataEncryptionInfo` i `ReturnCode` w `body` nie byłyby uwierzytelnione | **zamknięte w §22** (podpis samego `header` odrzucany: `response_body_unsigned`); wcześniej: otwarte, do S-2: sprawdzić, co podpisuje bank (H005 wymaga `authenticate="true"` także w `body`); jeśli tylko nagłówek — strażnik liczy skrót sam. Twierdzenie w §20.5 zawężone |
| G2-4 | niska | inny wyjątek niż `ReceiverFailure` przy starcie szedł do domyślnej obsługi PHP (komunikat i ślad stosu na stderr) | poprawione: odmowa startu z klasą i własnym kodem; test (charakterystyka) |
| G2-5 | niska | `incoming_mode` dopuszczał zapis dla grupy i innych | poprawione z Red: `mode & 0022` → odmowa |
| G2-6 | niska | adres banku: port dowolny, `HTTPS://` odrzucane, brak testów sztuczek | poprawione z Red: tylko port domyślny, schemat bez rozróżniania wielkości liter, odrzucane `\`, `@`, `#`, odstępy; testy (port, kropka na końcu, `\@`, `#@`, wielkie litery) |
| G2-7 | niska | lock: źródło `git@github.com` (SSH), pusty `shasum` | poprawione: repozytorium VCS z `no-api: true`, lock odtworzony — źródło `https://github.com/...` na `c0cd3d4`; `shasum` archiwum GitHuba pusty (archiwum generowane), pinem jest commit |
| G2-8 | niska | paczka modułu (`release.yml`) zawierała `ebics/` w katalogu WWW Dolibarra | poprawione: `--exclude 'ebics'` (odbiornik instalowany osobno, D6-4) [do potwierdzenia] |
| G2-9 | info | liczba testów `BankKeyVerifierTest`, nieaktualny „następny krok”, opis kodu 78 | poprawione |
| G2-10 | info | stała przestrzeni nazw powielona w atrapie; `BtdParameters::toArray()` tylko w testach | atrapa używa `DownloadResponseGuard::NAMESPACE_H005`; `toArray()` zostaje (porównania w testach) |
| G2-11 | info | `ebics/bin/receive` poza lintem PHP 8.0; brak `failOnDeprecation` | lint dodany w CI; deprecacje biblioteki na 8.5 tylko wyświetlane (nie nasz kod) |

Dowód Red poprawek bramki 2 (zestaw odbiornika, przed zmianą `ebics/src/`): `Tests: 65, Errors: 1, Failures: 3` — `ReceiverApplicationTest::test_b15_wrong_keyring_password_refuses_start_without_any_request` (kod 1 zamiast 78), `ReceiverConfigTest::test_b12_bank_url_tricks_are_refused` (przyjęty `https://…:8443/…`), `test_b12_scheme_and_host_are_case_insensitive` (`bank_url_not_allowed` dla `HTTPS://`), `test_b11_incoming_mode_with_group_or_other_write_is_refused`. Po poprawkach: 65/65.

Znane i otwarte (dla D6-4): zgłoszenie błędu wielu segmentów autorowi biblioteki; rozbieżność Packagist (3.2.1 → commit spoza repozytorium biblioteki) — sygnał ostrzegawczy łańcucha dostaw, instalacja przypięta do commitu z repozytorium; procedura instalacji, jednostka timera, certyfikaty X.509 i weryfikacja przepisu na skrót klucza banku z listem banku (W-1).

## 21. Przyrost D6-3: moduł — rejestracja paczek, kontrole, „Pobierz”, ekran (2026-12-19, tryb max, `deep`)

**Status: zrobiony 2026-12-19, obie bramki (§21.7, §21.8).** Sesja zadaniowa linii BankImport, polecenie sesji głównej (tryb max). Zakres z §15: EB-09, EB-11, EB-12, EB-16, EB-20, EB-22…EB-25, część I dla EB-13 i EB-15 przez paczkę. Poza zakresem: połączenie z bankiem i instalacja odbiornika (D6-4, nadzorowany), zadanie harmonogramu Dolibarra (D63-g), podbicie wersji (0.0.18), nowe zależności (rozszerzenie PHP `zip` jest w obrazie Dolibarra; bez niego moduł odmawia z kodem, D63-h). Gałąź `claude/d6-3`.

### 21.1 Schemat (analiza Fable, [do potwierdzenia])

Decyzja o danych trwałych z niejednoznacznością (§7.1 każe zapisać kontener w `llx_bankimport_evidence` przez `ingest()`, co jest sprzeczne z D2C-b, D2C-d i sygnaturą `ingest()`), więc sesja zleciła jedną analizę Fable (tylko odczyt). Wynik przyjęty jako **D63-a [do potwierdzenia]**:

- **`llx_bankimport_package`** (jedyna tabela ze stanem zmiennym, tylko stan modułu): `rowid`, `entity`, `sha256` (kontener, równy nazwie pliku w `incoming/`), `filesize`, `state` (`processing` | `complete` | `incomplete` | `parse_failed` | `rejected`), `reason` (wyłącznie kod), `reason_entry` (pozycja pliku w kontenerze, jak `ContainerPolicy`), `date_claim` (zajęcie przebiegu), `date_creation`, `fk_user_creat`, `date_processed`, `fk_user_processed`. Klucz `UNIQUE(entity, sha256)`.
- **`llx_bankimport_package_entry`** (wiersze pozycji kontenera): `rowid`, `fk_package`, `entry_index` (pozycja w katalogu centralnym ZIP), `sha256` i `filesize` pliku, `statement_count`, `outcome` (kod: `ok` albo powód), `manual_import` (plik ma wyciąg rachunku w trybie `import`, §9), `fk_evidence` (dowód, gdy plik zarejestrowano dla rachunku w trybie `reconcile`; inaczej NULL). Klucze `UNIQUE(fk_package, entry_index)`, indeksy `fk_evidence`, `sha256`.
- Relacja plik–kontener jest N:M (ten sam plik camt z wgrania i z dwóch paczek to jeden dowód i kilka wierszy pozycji); `evidence.channel` mówi tylko o pierwszym wczytaniu.
- **ZIP tylko przez SHA-256:** źródłem prawdy jest archiwum odbiornika (§5), kopia robocza w `incoming/`; pliki camt trafiają do archiwum modułu przez `ingest()`, więc przebudowa rejestru (D2C-o) nie potrzebuje kontenera.
- **Kolumn nie ma (UZG-63, §8.6):** nazwy plików z kontenera, IBAN ani `Othr/Id`, `MsgId` ani `Stmt/Id`, identyfikatory EBICS (HostID, PartnerID, UserID, transakcja), ścieżki, wolny tekst błędu, `fk_account` w pozycji (rachunek jest w `stmt_source`).
- Odrzucone: kontener jako wiersz dowodu (`ingest()` wymaga rachunku i treści camt, kolumny typu komunikatu z domeną camt, dowód niezmienny a stan paczki zmienny); kolumna `fk_container` w dowodzie (relacja N:M, zmiana niezmiennego wiersza); brak tabel i stan liczony przy każdym widoku (parsowanie wszystkich kontenerów przy widoku, brak śladu i blokady, `parse_failed` „naprawiałby się” bez decyzji administratora, §7.3); kopia ZIP w katalogu dokumentów modułu (podwójne bajty i retencja, D2C-d); blokada `flock`/`GET_LOCK` (kilka serwerów WWW, PostgreSQL); licznik wyciągów w wierszu paczki (powiela pozycje).
- **§7.1 poprawiony** (zdanie o dowodzie kontenera): paczka ma wiersz w `llx_bankimport_package`, dowodami są pliki camt; ten sam SHA-256 pliku nie tworzy nowego dowodu, ale może dodać wiersz pozycji i źródła drugiego rachunku (D2C-e). Stany `stored`, `acknowledged`, `ack_uncertain` są stanami odbiornika (dziennik, §6); `complete`, `incomplete`, `parse_failed`, `rejected` są stanami modułu (tabela paczek). Ekran pokazuje oba źródła.

### 21.2 Przebieg w module

1. **Konfiguracja** (stałe Dolibarra bieżącego podmiotu, §10; pola na stronie ustawień poza D6-3, D63-c): `BANKIMPORT_EBICS_INCOMING` (katalog `incoming/`, tylko odczyt), `BANKIMPORT_EBICS_REQUESTS` (katalog `requests/`, zapis), `BANKIMPORT_EBICS_JOURNAL` (opcjonalnie: dziennik odbiornika do odczytu), `BANKIMPORT_EBICS_ACCOUNTS` (identyfikatory rachunków Dolibarra przypisanych do użytkownika EBICS, po przecinku), limity kontenera `BANKIMPORT_EBICS_MAX_ENTRIES`, `…_MAX_NAME_BYTES`, `…_MAX_ENTRY_BYTES`, `…_MAX_TOTAL_BYTES`, `…_MAX_RATIO` (brak = nazwane wartości domyślne w kodzie), `BANKIMPORT_EBICS_CLAIM_MINUTES` (przeterminowanie zajęcia), `BANKIMPORT_EBICS_REQUEST_WARN_HOURS` (ostrzeżenie o nieobsłużonym żądaniu). Odbiornik bez konfiguracji: sekcja ekranu niewidoczna, moduł działa jak dotąd.
2. **Nowe paczki:** pliki `incoming/` o nazwie `<sha256>.zip` (inne nazwy, w tym pozostałości `.partial-*` odbiornika, są pomijane) bez wiersza w `llx_bankimport_package`.
3. **Zajęcie:** `INSERT` wiersza paczki ze stanem `processing` (klucz unikalny); przy ponownym przetworzeniu warunkowy `UPDATE` (stan inny niż `complete` i inny niż świeże `processing`). Zero zmienionych wierszy = inny przebieg pracuje, paczka pominięta.
4. **Kontener** (klej `EbicsInbox`): SHA-256 pliku równy nazwie (`container_hash_mismatch`), rozmiar pliku w limicie całości, ZIP otwierany tylko do odczytu z kontrolą spójności (`container_unreadable`), opis pozycji z katalogu centralnego → `ContainerPolicy::check()`; pozycja zaszyfrowana → `entry_encrypted`; dopiero po przyjęciu listy treść każdej pozycji czytana z ograniczeniem do zadeklarowanego rozmiaru + 1 bajt (inna długość → `entry_size_mismatch`). Odrzucenie: stan `rejected`, bez wierszy pozycji, nic nie rozpakowane na dysk.
5. **Kontrola paczki** (czysta klasa `Reconcile\PackageCheck`, w pamięci, §7.2): dla każdego pliku `CamtParser::parse()` (`parse_failed`); dla każdego wyciągu rachunki przypisane z `AccountMatch` (brak zgodnego: `currency_mismatch`, gdy identyfikator zgadza się z którymś rachunkiem, inaczej `account_unknown`); rachunek w trybie `unset` → `account_mode_unset`; `StatementChecks::run()` z rekordem `account_match` blokujące → `statement_checks_blocking`; dla rachunku `reconcile` plan rejestru (`StatementRegister::plan()`: `statement_field_too_long`). Stan: jakikolwiek `parse_failed` → `parse_failed` (ma pierwszeństwo: powodem jest wtedy pierwszy plik nieparsowalny, także gdy wcześniejszy plik ma inny problem); inny problem → `incomplete` z pierwszym problemem w kolejności pozycji; inaczej `complete`.
6. **Rejestracja (tylko `complete`, całość albo nic):** dla każdej pary (plik, rachunek `reconcile`) `EvidenceRegistry::ingest()` z kanałem `ebics` (każde w swojej transakcji, D2C-p); rachunki `import` nie dostają rejestracji ani zapisu (§9), plik ma `manual_import = 1`. Odmowa `ingest()` (np. `register_rebuild_needed`) → `incomplete` z jej kodem; to, co już zarejestrowano, zostaje (idempotentne), ponowne przetworzenie dokańcza.
7. **Zapis stanu na końcu** w jednej transakcji: pozycje paczki (zastąpione), stan, powód, czas i użytkownik przetworzenia; zajęcie zwolnione. Przerwany przebieg zostawia `processing` z przeterminowanym zajęciem → „Przetwórz ponownie”.
8. **„Przetwórz ponownie”** (paczka `parse_failed`, `incomplete`, `rejected` albo przeterminowane `processing`) to ta sama ścieżka na lokalnej kopii z `incoming/`, bez kontaktu z bankiem i bez pliku żądania (§7.3).
9. **„Pobierz”:** plik żądania `requests/<czas>-<losowy>.json` (podmiot, identyfikator użytkownika, czas; zapis obok i zmiana nazwy) — nic więcej; proces WWW nie łączy się z bankiem. Ekran pokazuje liczbę oczekujących żądań i ostrzega, gdy najstarsze czeka dłużej niż `BANKIMPORT_EBICS_REQUEST_WARN_HOURS`.
10. **Dziennik odbiornika** (opcjonalny odczyt, czysta klasa `Reconcile\ReceiptJournalView`): ostatnie `JOURNAL_TAIL_BYTES` pliku, wiersze JSON; ostatni przebieg (czas, liczby, wynik), ostatni stan odbiornika każdej paczki po SHA-256 (`stored`, `duplicate_bytes`, `acknowledged`, `ack_uncertain`; `handed_over` jako znacznik), ostatni błąd z kodem przyczyny (`transport_failed`, `store_failed`, `handover_failed`, `negative_receipt` — ten ostatni bez SHA-256, więc tylko jako błąd przebiegu). Nazwy zdarzeń są stałymi modułu równymi stałym `ebics/src/ReceiptJournal` (test kontraktowy; moduł nie ładuje kodu odbiornika, który nie wchodzi do paczki modułu, §20.6 G2-8).
11. **Plik do zwykłego importu (§9, EB-23):** dla pozycji z `manual_import = 1` paczki `complete` odnośnik „Pobierz plik do importu” (uprawnienia `import` i `ebics_fetch`, token) wydaje plik camt z kopii w `incoming/` (SHA-256 pozycji sprawdzany) pod nazwą ze skrótu; użytkownik wczytuje go zwykłym importem z podglądem. Moduł nie zmienia strony importu ani ścieżki zapisu (AGENTS.md, „Nigdy bez właściciela”).

Uprawnienie `bankimport` / `ebics_fetch` (numer modułu + 2, domyślnie nienadane, §11) dla „Pobierz”, przetworzenia i ponownego przetworzenia; widok sekcji wymaga uprawnienia strony (`reconcile`). Sekcja „Odbiór EBICS” jest na ekranie `reconcile.php` nad wyborem rachunku (paczka dotyczy użytkownika EBICS, nie jednego rachunku).

### 21.3 Kryteria akceptacji

| Id | Kryterium | Weryfikacja |
| --- | --- | --- |
| D63-1 (EB-09) | paczka z kilkoma wyciągami (dwa rachunki, dwie waluty, dwa pliki): każdy sprawdzony; `complete` tylko, gdy wszystkie przeszły; jeden zły plik → żaden plik paczki nie jest zarejestrowany | J (`PackageCheck`) + I |
| D63-2 (EB-11) | rachunek z pliku nieprzypisany → `account_unknown`; waluta niezgodna → `currency_mismatch`; paczka `incomplete` z powodem i pozycją; IBAN nie trafia do tabel modułu, logu debug ani na stronę | J + I |
| D63-3 (EB-12) | plik nieparsowalny → `parse_failed`; „Przetwórz ponownie” przetwarza kopię lokalną (zmiana przypisania rachunku → `complete`), bez pliku żądania i bez kontaktu z bankiem | I, E |
| D63-4 (EB-16) | wyciąg z paczki z numerem po luce względem wcześniej wgranego: przerwa widoczna w ciągłości rejestru i na ekranie wyniku | I, E |
| D63-5 (EB-20) | moduł działa z `incoming/` tylko do odczytu dla serwera WWW i niczego tam nie zapisuje ani nie usuwa; katalog archiwum odbiornika (`0700`, inny właściciel) jest dla niego nieczytelny i niepotrzebny | I (harness); reszta ręcznie w D6-4 |
| D63-6 (EB-22) | rachunek `reconcile`: przetworzenie paczek nie zmienia żadnej tabeli poza `bankimport_*` ani pliku poza katalogiem modułu (`InstanceSnapshot`, `FinancialSnapshot`) | I, E |
| D63-7 (EB-23) | rachunek `import`: brak rejestracji i `writePlan()` (zero nowych linii); plik dostępny do pobrania (prawa `import` + `ebics_fetch`, token), bajt w bajt równy plikowi z kontenera | I, E |
| D63-8 (EB-24) | „Pobierz”, przetworzenie, ponowne przetworzenie i pobranie pliku: bez uprawnienia albo bez ważnego tokenu odmowa po stronie serwera i brak zapisu (tabele, `requests/`); z nimi „Pobierz” zapisuje wyłącznie plik żądania | E |
| D63-9 (EB-25) | każdy stan paczki i odbiornika, każdy powód (`ContainerPolicy`, `PackageCheck`, kleju, odmowy rejestru) i każdy komunikat sekcji ma klucz w `en_US` i `de_DE`; tekst mówi przyczynę i działanie | K (`ReconcileTextsTest`) + przegląd |
| D63-10 (EB-10, klej) | kontener złośliwy (nazwa `../`, za dużo pozycji, bomba, zła suma, nie-ZIP, pozycja zaszyfrowana): `rejected`, zero wierszy pozycji, nic nie rozpakowane na dysk | I |
| D63-11 (EB-13, EB-15 przez paczkę) | DUPL 999 tej samej treści w paczce: dodatkowe źródło istniejącego wyciągu; ten sam okres, inna treść: `statement_content_conflict`, nic nie nadpisane | I |
| D63-12 | idempotencja i współbieżność: ponowne przetworzenie `complete` niczego nie zmienia; paczka zajęta przez inny przebieg pominięta; przerwany przebieg (`processing` przeterminowane) dokończony | I |
| D63-13 | dziennik odbiornika: ostatni przebieg i stan odbiornika paczki (`ack_uncertain` widoczny, EB-05 część I); wiersz uszkodzony pominięty; nazwy zdarzeń równe stałym odbiornika | J, K, E |
| D63-14 | schemat: kolumny i klucze z §21.1, brak kolumn zakazanych; deskryptor: uprawnienie `ebics_fetch` = numer + 2, domyślnie nienadane; inwentarz zapisu (`WritePathChokePointTest`) rośnie tylko o zapisy tabel paczek; aktualizacja z `431b9c1` i `v0.0.18` tworzy nowe tabele bez zmian danych | J, K, I (`upgrade.sh`) |

### 21.4 Decyzje sesji [do potwierdzenia]

- **D63-a** Schemat według §21.1 (analiza Fable).
- **D63-b** Paczka całość albo nic: jeden problem dowolnego pliku blokuje rejestrację wszystkich (§7.2 „nie jest podstawą uzgadniania”). Odrzucone: rejestracja plików poprawnych (paczka częściowo podstawą uzgadniania). Wyjątek: odmowa `ingest()` po czystej kontroli (rzadka: błąd bazy, przebudowa rejestru) zostawia już zarejestrowane pliki; paczka `incomplete`, ponowne przetworzenie dokańcza.
- **D63-c** Konfiguracja w stałych Dolibarra (strona „Inne ustawienia”), bez pól na stronie ustawień modułu (jak D2E-h, D2F-b); opis w `INSTALL.md`. Odrzucone: pola w `admin/setup.php` (dochodzą razem z instalacją odbiornika w D6-4, gdy znane będą ścieżki docelowe).
- **D63-d** Przetwarzanie przyciskiem „Przetwórz odebrane paczki” (POST, token, `ebics_fetch`), nie przy samym otwarciu ekranu (GET nie zapisuje, D2E-d). Odrzucone: zapis przy GET.
- **D63-e** Plik rachunku `import` wydawany do pobrania (prawa `import` i `ebics_fetch`), a nie przekazywany wprost do podglądu importu. Powód: przekazanie zmieniałoby stronę i ścieżkę importu, która pisze do tabel banku. Odrzucone: przycisk „Importuj” na ekranie modułu.
- **D63-f** Rachunek w trybie `unset` przypisany do użytkownika EBICS → `account_mode_unset` (paczka `incomplete`, działanie: wybrać tryb i przetworzyć ponownie). Odrzucone: pominięcie wyciągu (plik zginąłby z widoku).
- **D63-g** Zadanie harmonogramu Dolibarra (cron) poza D6-3: w D6-4 razem z jednostką timera odbiornika. Odrzucone: wpis `cronjobs` w deskryptorze teraz (klasa w przestrzeni nazw, użytkownik zadania, brak próby na serwerze).
- **D63-h** Brak rozszerzenia `zip` → odmowa `zip_unavailable` przy przetwarzaniu (moduł bez odbiornika działa jak dotąd). Odrzucone: własny czytnik ZIP (kod do utrzymania, ryzyko bezpieczeństwa).
- **D63-i** Wartości domyślne limitów kontenera: 100 pozycji, nazwa 255 bajtów, pozycja `BankImport::MAX_FILE_SIZE` (ten sam limit co wgrany plik), całość 50 MB, współczynnik kompresji 200. Do sprawdzenia w S-2.
- **D63-j** Uprawnienie strony bez zmian (`reconcile`): użytkownik rachunków `import` potrzebuje też go, żeby zobaczyć sekcję EBICS. Odrzucone: osobna strona odbioru (druga strona z tym samym widokiem paczek); do zmiany, jeśli okaże się uciążliwe.

### 21.5 Implementacja

| Element | Rola |
| --- | --- |
| `Reconcile\PackageCheck` (czysta) | §21.2 pkt 5: parser, `AccountMatch` dla każdego rachunku użytkownika EBICS, `StatementChecks::run()` z rekordem `account_match`, plan rejestru; stan, powód, pozycja; `registers()` = całość albo nic |
| `Reconcile\ReceiptJournalView` (czysta) | §21.2 pkt 10: ostatni przebieg, stan odbiornika paczki, ostatni błąd z kodem; nazwy zdarzeń = stałe `ebics/src/ReceiptJournal` (test kontraktowy) |
| `EbicsInbox` (klej) | katalog `incoming/` (tylko `<sha256>.zip`, tylko odczyt), kontener (`ZipArchive` `RDONLY` + `CHECKCONS`, skrót = nazwa, `ContainerPolicy`, pozycja zaszyfrowana, odczyt z limitem rozmiaru), zajęcie (`INSERT` / warunkowy `UPDATE`), rejestracja przez `EvidenceRegistry::ingest()`, zapis stanu w jednej transakcji, żądanie „Pobierz” (`.partial-…tmp` → `….json`), oczekujące żądania, dziennik, plik do importu |
| `DolibarrLedger::assigned()` | rachunek bieżącego podmiotu w dowolnym trybie (numery w pamięci); `open()` i `assigned()` dzielą `fetch()` i `ledgerAccount()` (bez powielenia) |
| `reconcile.php` | sekcja „Odbiór EBICS” nad wyborem rachunku; akcje `ebicsfetch`, `ebicsprocess`, `ebicsreprocess`, `ebicsdownload` (POST, token, `ebics_fetch`; pobranie także `import`; `nosniff`, nazwa ze skrótu) |
| SQL, deskryptor, teksty | `llx_bankimport_package(.key).sql`, `llx_bankimport_package_entry(.key).sql`; uprawnienie 104003 `ebics_fetch`; klucze `BANKIMPORT_Ebics_*` en/de (każdy stan, zdarzenie i powód z przyczyną i działaniem) |
| Dokumentacja | `INSTALL.md` (konfiguracja, uprawnienie), `PERMISSIONS.md`, `ChangeLog.md` („Niewydane”), §7.1 poprawiony |

### 21.6 Dowody Red i mutacje

```
vendor/bin/phpunit (PackageCheckTest, ReceiptJournalViewTest, RegisterSchemaTest; przed kodem)
Tests: 29, Assertions: 152, Errors: 20.
  10× Class "BankImport\Reconcile\PackageCheck" not found
   4× Class "BankImport\Reconcile\ReceiptJournalView" not found (+1: test kontraktowy stałych)
   5× Class "BankImport\EbicsInbox" not found (schemat, uprawnienie, lista tabel harnessu)
ReconcileTextsTest: Failed opening required core/class/EbicsInbox.php
WritePathChokePointTest (po kleju, przed inwentarzem): 2 porażki — 5 nowych zapisów EbicsInbox, `DolibarrLedger::fetch` zamiast `open`

tests/harness/run-integration.sh --filter EbicsInboxTest (harness bez nowych tabel)
Tests: 12, Assertions: 28, Failures: 10 — Table 'dolibarr.llx_bankimport_package' doesn't exist (8),
  'unreadable' zamiast null (1), brak przerwy w ciągłości i źródeł (2 testy bez rejestracji)

tests/harness/run-integration.sh --filter EbicsPageTest (reconcile.php z HEAD, reszta bieżąca)
Tests: 5, Assertions: 19, Failures: 5 — brak sekcji, brak odmowy, brak pliku żądania, stan null
```

Klej `EbicsInbox` powstał przed testami integracyjnymi (po testach jednostkowych schematu i tekstów, które go wymagały); jego Red to brak tabel i brak strony, a siłę testów sprawdzają mutacje (każda wprowadzona w drzewie zamontowanym w harnessie, po 3 s na opcache, potem cofnięta z kopii):

| Nr | Mutacja | Wyłapana przez |
| --- | --- | --- |
| M1 | `PackageCheck::registers()` zawsze `true` | `test_d63_1_one_bad_file_registers_nothing` |
| M2 | brak kontroli skrótu kontenera | `test_d63_10_*` — **pierwsza wersja testu przepuściła** (stała zła nazwa `000…0`: wiersz z poprzedniego przebiegu zasłaniał wynik); nazwa losowa, potem wyłapana |
| M3 | ponowne zajęcie bez warunku stanu | `test_d63_3_*`, `test_d63_12_*` |
| M4 | strona bez kontroli `ebics_fetch` | `EbicsPageTest::test_d63_8_without_the_fetch_right_*` |
| M5 | plik do importu bez warunku `manual_import = 1` | `test_d63_1_d63_6_*` (asercja dopisana po przeglądzie mutacji) |
| M6 | pobranie bez kontroli prawa `import` | `test_d63_8_without_the_fetch_right_*` |
| M7 | wyciąg rachunku `import` rejestrowany | `PackageCheckTest`, `test_d63_7_*` |
| M8 | powód paczki jako surowy kod na stronie | `test_d63_6_d63_9_*` |

Niesprawdzone mutacją: odczyt pozycji z limitem „rozmiar + 1” (kontener kłamiący o rozmiarze trudno zbudować `ZipArchive`; zabezpieczenie zostaje, `entry_size_mismatch`).

Znalezisko w testach (poprawione): dwa testy tworzyły paczkę o tej samej treści w tej samej sekundzie, więc ZIP miał ten sam SHA-256 i drugi test widział cudzy wiersz (tylko na świeżym harnessie); treści fikstur są teraz unikalne na przebieg.

### 21.7 Bramka 1 (sesja, od repozytorium na zewnątrz)

| Oś | Wynik |
| --- | --- |
| Brak zapisów finansowych | `EbicsInbox` pisze tylko do swoich dwóch tabel (`WritePathChokePointTest::test_d63_14_*`), dowody przez istniejące `ingest()`; rachunek `import` bez rejestracji i `writePlan()` (`test_d63_7_*`, `FinancialSnapshot`); przebieg HTTP nie zmienia nic poza tabelami i katalogiem modułu (`InstanceSnapshot`, D63-6) |
| Niezaufany kontener | nic nie jest rozpakowywane na dysk; lista sprawdzana przed odczytem treści; odczyt ograniczony do zadeklarowanego rozmiaru + 1; skrót = nazwa; `CHECKCONS`; pozycje zaszyfrowane odrzucane; parser bez zmian (`LIBXML_NONET`, bez `DOCTYPE`) |
| Rachunek, waluta, podmiot | `AccountMatch` jak w uzgadnianiu; rachunki tylko bieżącego podmiotu (`DolibarrLedger::assigned()` przez `AccountModeStore::read()`); `ingest()` ponownie sprawdza tryb i podmiot |
| Uprawnienia i CSRF | `CSRFCHECK_WITH_TOKEN` strony obejmuje nowe akcje; `ebics_fetch` przed każdą akcją EBICS, `import` dla pobrania; testy E z mutacjami |
| Prywatność | w tabelach kody, skróty i pozycje; bez nazw plików z kontenera, IBAN, identyfikatorów EBICS; log tylko skrót kontenera; test D63-2 przeszukuje tabele i log debug; strona bez IBAN (D63-9) |
| Współbieżność i przerwanie | zajęcie kluczem unikalnym i warunkowym `UPDATE`; przerwanie zostawia `processing` → „Przetwórz ponownie” po `BANKIMPORT_EBICS_CLAIM_MINUTES`; `ingest()` idempotentne |
| Poprawione w bramce 1 | plik tymczasowy żądania kończył się na `.json` — odbiornik (`Spool::pendingRequests()`) mógł go wziąć i usunąć przed zmianą nazwy (teraz `.partial-….json.tmp`); pobranie bez `X-Content-Type-Options: nosniff`; ustawienia liczbowe 0 lub puste (np. stała usunięta w trakcie żądania) dawały limit 0 — teraz wartość niedodatnia = domyślna |
| Ograniczenia | kontener do 50 MB i pliki do 10 MB są trzymane w pamięci procesu WWW w czasie przetwarzania (limity w konfiguracji); PostgreSQL nieuruchomiony (brak w harnessie; zajęcie przez `affected_rows`, bez `GET_LOCK`) |

### 21.8 Bramka 2 (jeden recenzent Opus, tylko odczyt, `git diff 431b9c1 HEAD`)

0 wysokich, 3 średnie, 7 niskich, 3 informacyjne.

| Nr | Waga | Zgłoszenie | Status |
| --- | --- | --- | --- |
| G2D63-1 | średnia | koniec przebiegu (`finish`) pisał stan i pozycje po samym `rowid`: przebieg dłuższy niż `BANKIMPORT_EBICS_CLAIM_MINUTES`, przejęty przez drugi, nadpisałby jego wynik | poprawione: zajęcie ma znacznik czasu, `finish` najpierw `UPDATE … WHERE state='processing' AND date_claim=<własne>`; zero wierszy → wycofanie i `package_busy` (wynik drugiego przebiegu zostaje). **Bez testu**: wyścig dwóch procesów nie ma szwu w harnessie; sprawdzone przeglądem |
| G2D63-2 | średnia | każdy błąd `INSERT` zajęcia traktowany jak „zajęte”, po cichu pomijany, a ekran mówił „0 przetworzonych” | poprawione: po błędzie odczyt wiersza — jest → `package_busy`, nie ma → błąd w logu i odmowa `unreadable` (komunikat na ekranie). **Bez testu** (błąd bazy przy działającym odczycie trudno wywołać); sprawdzone przeglądem |
| G2D63-3 | średnia | `PackageCheck` łapał każdy `InvalidArgumentException` z planu rejestru (błędy `Money`/`CalendarDate` stawały się powodem paczki bez tekstu); niezgodnie z `ingest()` | poprawione: tylko `statement_field_too_long`, reszta wychodzi jak w `ingest()` |
| G2D63-4 | niska | `reasons()` bez `not_reconcile_mode` (tryb zmieniony między kontrolą a `ingest()`) | poprawione: stała przeniesiona do `AccountModePolicy::NOT_RECONCILE_MODE` (czysta klasa), `DolibarrLedger::REFUSED_NOT_RECONCILE_MODE` jest jej aliasem; w `reasons()` i w teście tekstów |
| G2D63-5 | niska | kod przyczyny ostatniego błędu odbiornika bez tekstu | poprawione z Red: teksty en/de dla każdego kodu `ReceiverFailure` z `ebics/src` (32) i nowego `entry_hash_mismatch`; test kontraktowy czyta kody ze źródeł odbiornika (`ReconcileTextsTest::test_d63_9_*`, Red: brak klucza) |
| G2D63-6 | niska | podpowiedź „pobierz plik do importu” także bez przycisku | poprawione: tylko gdy przycisk jest na stronie |
| G2D63-7 | niska | limity po pozycji tablicy, wzorzec skrótu w dwóch miejscach, kontrola `numFiles` bez komentarza, zapytanie o uprawnienia skopiowane w zasiewie i teście, literał ustawienia w teście | poprawione: `SETTING_MAX_*` i limity po nazwie, `ReceiptJournalView::SHA256` jedynym wzorcem (`isSha256()`), komentarz, `HarnessFixtures::moduleRights()`, stała w teście |
| G2D63-8 | niska | luki testów: (a) wyścig `INSERT` zajęcia, (b) przerwany przebieg po częściowej rejestracji, (c) EB-16 tylko w rejestrze i z mylącym komentarzem, (d) nagłówki pobrania, (e) `entity = 1`, (f) `test_d63_11` bez stanu `complete` | (b)–(f) poprawione (charakterystyka: nowe asercje zielone od razu; EB-16 na ekranie — `EbicsPageTest::test_d63_4_*`; ciągłość to łańcuch sald, opisane w teście); (a) bez testu, jak G2D63-2 |
| G2D63-9 | niska | dokumentacja: §4 pkt 4, kolejność powodów w §21.2 pkt 5, `negative_receipt` w §21.2 pkt 10, `de_CH` w §11, stan projektu | poprawione |
| G2D63-10 | niska | lista paczek bez limitu przy każdym widoku; rachunki czytane dla każdej paczki | poprawione: `LIST_LIMIT` (50 najnowszych), pozycje tylko tych paczek; `accounts()` raz na żądanie. Skan `incoming/` i odczyt skrótów zostają (potrzebne do „nowych paczek”) |
| G2D63-11 | info | liczenie żądań pomijało pliki z kropką (odbiornik bierze każde `*.json`); pozostałość `.partial-*.json.tmp` po awarii nie jest sprzątana | liczenie jak w odbiorniku; sprzątanie pozostałości w `requests/` do D6-4 (odbiornik) |
| G2D63-12 | info | rachunek z `BANKIMPORT_EBICS_ACCOUNTS` usunięty albo z innego podmiotu po cichu pomijany, a tekst `account_unknown` mówi „przypisz” | tekst mówi także „albo niedostępny w tym podmiocie” |
| G2D63-13 | info | niezgodny skrót pliku do importu zgłaszany jako `entry_size_mismatch` | poprawione: `entry_hash_mismatch` z tekstem |

### 21.9 Kryteria i dowody

| Id | Dowód | Wynik |
| --- | --- | --- |
| D63-1 (EB-09) | `PackageCheckTest::test_d63_1_*` (2), `EbicsInboxTest::test_d63_1_*` (2), M1 | zielone |
| D63-2 (EB-11) | `PackageCheckTest::test_d63_2_*` (2), `EbicsInboxTest::test_d63_2_*` (tabele i log debug bez IBAN), `EbicsPageTest::test_d63_6_d63_9_*` (strona bez IBAN) | zielone |
| D63-3 (EB-12) | `EbicsInboxTest::test_d63_3_*`, `EbicsPageTest::test_d63_3_*`, M3 | zielone |
| D63-4 (EB-16) | `EbicsInboxTest::test_d63_4_*` (rejestr), `EbicsPageTest::test_d63_4_*` (ekran wyniku) | zielone |
| D63-5 (EB-20) | `EbicsInboxTest::test_d63_5_*` (`incoming/` `0555`, archiwum odbiornika `0000`); własność katalogów i konto serwera WWW ręcznie w D6-4 | zielone w części harnessu |
| D63-6 (EB-22) | `EbicsInboxTest::test_d63_1_d63_6_*`, `EbicsPageTest::test_d63_6_d63_9_*` (`InstanceSnapshot`, `FinancialSnapshot`) | zielone |
| D63-7 (EB-23) | `PackageCheckTest::test_d63_7_*`, `EbicsInboxTest::test_d63_7_*`, `EbicsPageTest::test_d63_7_*` (bajt w bajt, nazwa ze skrótu, `nosniff`), M5, M7 | zielone |
| D63-8 (EB-24) | `EbicsPageTest::test_d63_8_*` (2: prawa i token, tylko plik żądania), `EbicsInboxTest::test_d63_8_*`, M4, M6 | zielone |
| D63-9 (EB-25) | `ReconcileTextsTest::test_d63_9_*`, `test_2e5_*` (klucze strony), `EbicsPageTest` (brak surowych kluczy), M8; przegląd tekstów (przyczyna i działanie) | zielone |
| D63-10 (EB-10) | `EbicsInboxTest::test_d63_10_*` (7 rodzajów kontenera), M2 | zielone |
| D63-11 (EB-13, EB-15) | `EbicsInboxTest::test_d63_11_*` | zielone |
| D63-12 | `EbicsInboxTest::test_d63_12_*` (ponowienie, zajęty, przerwany, przerwany po częściowej rejestracji); wyścig zajęcia i utrata zajęcia bez testu (G2D63-1, -2) | zielone w zakresie testów |
| D63-13 | `ReceiptJournalViewTest` (5, w tym kontrakt stałych), `EbicsInboxTest::test_d63_13_*`, `EbicsPageTest::test_d63_6_d63_9_*` (`ack_uncertain`, ostatni błąd) | zielone |
| D63-14 | `RegisterSchemaTest::test_d63_14_*` (4), `WritePathChokePointTest::test_d63_14_*`, `UpgradeTest` przez `upgrade.sh 431b9c1` (47 asercji) i `upgrade.sh v0.0.18` (53) | zielone |

### 21.10 Kontrole

`vendor/bin/phpunit` (PHP 8.3) 748 zielonych, 9 pomijanych (schematy ISO); `tests/harness/run-integration.sh` na świeżym harnessie (Dolibarr 24.0.4, MariaDB 11.4, PHP 8.5, PHP jako `www-data`) 123 zielone (105 + 18), deprecacje tylko znane (§23.5, §27.8 w `tryb-uzgadniaj.md`); `tests/harness/upgrade.sh 431b9c1` i `upgrade.sh v0.0.18` zielone; `php -l` całego repozytorium (bez `vendor`) na `php:8.0-cli` czysto. Nieuruchomione: zestaw `ebics/` (bez zmian w `ebics/`; CI), PostgreSQL (brak w harnessie), przeglądarka (sekcja bez JavaScriptu), formater i analiza statyczna (brak w `composer.json`), połączenie z bankiem (D6-4). Wersja 0.0.18 bez zmian.

### 21.11 Następny krok

D6-4 (nadzorowany, po W-1…W-3): instalacja odbiornika na serwerze (użytkownik, katalogi i ich właściciele — reszta EB-20, jednostka timera, poświadczenie hasła), zadanie harmonogramu Dolibarra albo wyzwolenie przetwarzania po przekazaniu (D63-g), sprzątanie pozostałości w `requests/`, pola konfiguracji na stronie ustawień (D63-c), próba S-2 (EB-26). Do decyzji właściciela: D63-a…j.

## 22. Obrona odbiornika po przeglądzie (2026-12-25, tryb max, `deep`)

Zlecenie właściciela z 2026-12-24 po przeglądzie `a29e490`. Odbiornik nie był jeszcze używany z bankiem; wszystkie próby na atrapie. Każde zgłoszenie potwierdzone najpierw testem Red.

### 22.1 Podpis i budowa odpowiedzi (E-1)

`DownloadResponseGuard` wymaga dokładnej budowy H005, zanim odpowiedź zobaczy biblioteka; inaczej `response_unsigned`:

- korzeń `ebicsResponse` ma dokładnie `header`, `AuthSignature`, `body` w tej kolejności i nigdzie w dokumencie nie ma drugiego takiego elementu;
- jeden `ReturnCode` w `body`, najwyżej jeden `DataTransfer`, w nim po jednym `DataEncryptionInfo` i `OrderData`;
- `header`, `DataEncryptionInfo` i `ReturnCode` w `body` mają `authenticate="true"`; atrybutu `authenticate` nie ma nigdzie indziej poza `TimestampBankParameter`;
- bez `DOCTYPE`.

Sprawdzone z definicją `ebics_response_H005.xsd`: znacznik uwierzytelnienia mają `header`, `body/DataTransfer/DataEncryptionInfo` (tylko inicjalizacja), `body/ReturnCode` i opcjonalny `body/TimestampBankParameter`. `OrderData` nie jest podpisane w samym H005; chroni je klucz transakcji z podpisanego `DataEncryptionInfo`.

Podpis, który nie obejmuje `body`, jest odrzucany: `response_body_unsigned` (zamyka G2-3 z §20.6).

### 22.2 Kopie, pliki i dziennik (E-3, E-4, drobne)

- `Spool::hasCopy()` porównuje skrót: uszkodzona kopia w `incoming/` jest naprawiana z archiwum w następnym przebiegu.
- `bin/receive` zaczyna od `umask(0077)`; `DurableFile::openPrivate()` tworzy plik tymczasowy, blokadę i dziennik tylko dla właściciela także przy innym umask. Szersze prawa nadaje dopiero jawny `chmod`.
- Wiersz dziennika urwany (np. brak miejsca) nie skleja się z następnym: przed nowym wierszem powstaje koniec wiersza, a urwany zostaje jako ślad.
- Odpowiedź 011001 na pozytywne potwierdzenie: `receipt_not_accepted`, w dzienniku `ack_uncertain` zamiast `acknowledged`; paczka jest w archiwum, a ponowne pobranie rozpozna ją jako `duplicate_bytes`. Ekran modułu pokazuje przyczynę jako ostatni błąd (`ReceiptJournalView`).
- Paczka ponad 10 MB Base64: `package_too_large` przed zapisem i bez potwierdzenia. Praktyczna granica jest niższa: tylko jeden segment, zwykle do 1 MB Base64 (S-2). Limit 50 MB dotyczy modułu (treść rozpakowana), opisane w `INSTALL.md`.
- Wyzerowany plik w archiwum modułu: nic nie jest usuwane ani nadpisywane; jaśniejszy komunikat `archive_mismatch` i procedura w `INSTALL.md`.

### 22.3 Prawa plików (E-5)

Start jest odrzucany kodem `path_writable_by_others:<klucz>` albo `path_is_link:<klucz>`, gdy grupa lub inni mogą pisać do pliku konfiguracji, poświadczenia, pliku kluczy, katalogu któregokolwiek z nich, archiwum albo `incoming/`, lub gdy któraś z tych ścieżek jest dowiązaniem. Poświadczenie z hasłem czytelne dla wszystkich: `path_readable_by_others:<klucz>`. Odczyt dla grupy jest dozwolony, bo serwer WWW czyta `incoming/`; `requests/` jest poza kontrolą, bo serwer WWW tam pisze. Poprawna instalacja z podziałem użytkowników startuje (test); tabela praw w `INSTALL.md`.

### 22.4 Decyzje sesji [do potwierdzenia]

- **D22-a** Osobny kod `response_body_unsigned`, żeby w próbie z bankiem odróżnić bank podpisujący za mało od odpowiedzi o innej budowie.
- **D22-b** `TimestampBankParameter` może być podpisany albo nie: odbiornik go nie używa, a biblioteka dopuszcza oba warianty.
- **D22-c** 011001 daje `ack_uncertain`, nie nowe zdarzenie dziennika (moduł i liczniki bez zmian).
- **D22-d** Nowy (także pusty) dziennik ma prawa z `incoming_mode` (czyta go moduł); istniejący zachowuje swoje.
- **D22-e** Dziennik, blokada i `requests/` poza kontrolą praw; nie są też sprawdzane właściciel ani katalogi nadrzędne. Odrzucone: kontrola całej ścieżki, bo odmawiałaby poprawnym instalacjom w katalogach systemowych.

### 22.5 Dowody

Część testów strażnika jest prowadzona poza repozytorium.

Red (odbiornik, przed zmianą strażnika): `Tests: 84, Errors: 4, Failures: 14`. Red E-4, E-5: 98 testów, 12 porażek. Red E-3, E-4 i dziennika w `tests/Unit/Ebics`: 25 testów, 1 błąd, 3 porażki. Test procedury wyzerowanego pliku był zielony od razu (charakterystyka).

Mutacje: 19, wyłapane 16. Niewyłapane: warunki pozycji `header` i `AuthSignature` w korzeniu (każdy z osobna wynika z pozostałych warunków) oraz `openPrivate` w `DurableFile::write()` (stan przejściowy, nieobserwowalny po zapisie; sama `openPrivate` ma test).

### 22.6 Do sprawdzenia w próbie S-2

1. Które elementy odpowiedzi mają `authenticate="true"` i czy skrót obejmuje `body`, także w odpowiedzi na potwierdzenie. Odmowa `response_unsigned` albo `response_body_unsigned` przy prawdziwym banku oznacza zatrzymanie próby i analizę, nie złagodzenie strażnika.
2. Czy bank wysyła `TimestampBankParameter` i czy go podpisuje.
3. Czy odpowiedzi błędów i „brak danych” są podpisane (D62b-f).
4. Kod odpowiedzi na pozytywne i negatywne potwierdzenie (011000, 011001).
5. Rozmiar paczki dziennej i liczba segmentów (odbiornik przyjmuje jeden).
6. Czy kontrola praw przepuszcza prawdziwe katalogi i poświadczenie dostarczone przez systemd (przy `DynamicUser=yes` katalog stanu usługi jest dowiązaniem).

## 23. Ciągłość wyciągów po okresie (E-2, 2026-12-25, tryb max, `deep`)

Bank może co roku numerować wyciągi od 1. Łańcuch układany po numerze zgłaszał wtedy fałszywą przerwę albo ukrywał prawdziwą.

- `StatementContinuity::order()` jest jedną definicją kolejności: początek okresu, koniec okresu, numer przy tym samym okresie.
- Gdy choć jeden wyciąg waluty nie ma okresu, cały łańcuch tej waluty idzie po numerze jak dotąd (mieszanie obu porządków nie byłoby przechodnie). Inne waluty bez wpływu.
- `StatementChecks::continuity()` i `EvidenceRegistry::continuity()` podają okres (`FrToDt`; kolumny `date_from`, `date_to` już istnieją). Pierwszy zarejestrowany wyciąg na styku z trybem `import` to pierwszy w czasie, nie ten o najniższym numerze.
- **Ograniczenie:** tabela trybu `import` (`llx_bankimport_statement`) nie ma dat, więc ciągłość importu i wybór poprzednika na styku `import → reconcile` nadal idą po numerze. Przejście na tryb `reconcile` dokładnie na przełomie roku może nie znaleźć poprzednika. Zmiana wymaga schematu i osobnej zgody.

Red: 4 porażki jednostkowe i 2 integracyjne (`*_yearly_restart*`), w tym fałszywa przerwa i przeoczona luka. Mutacje: 8 z 8 wyłapanych.

## 24. Bramki §22 i §23

Bramka 1 (sesja): bez zgłoszeń. Bramka 2: (jeden recenzent Opus, tylko odczyt, diff od `a29e490`): 0 wysokich, 2 średnie, 5 niskich, 4 informacyjne.

| Zgłoszenie | Waga | Status |
| --- | --- | --- |
| Zakres opisu i testów strażnika | średnia | poprawione: opisana jest wymagana budowa odpowiedzi; część testów strażnika jest prowadzona poza repozytorium (decyzja sesji głównej, `AGENTS.md`) |
| Limit 10 MB mylący, praktycznie jeden segment | średnia | poprawione w `INSTALL.md`, tekstach i §22.2 |
| Dziennik zostawał z prawami 0600 po nieudanym pierwszym zapisie | niska | poprawione z Red: pusty plik jest nowym dziennikiem, prawa przed zapisem |
| Przyczyna przy `ack_uncertain` nie była pokazywana na ekranie | niska | poprawione z Red |
| Poświadczenie z hasłem czytelne dla wszystkich przechodziło start | niska | poprawione z Red |
| Tabela praw bez blokady i poświadczenia, test z innymi prawami katalogu | niska | poprawione |
| Pozostałe | niska, info | przekazane sesji głównej albo dopisane do §22.6 |

Recenzent czytał diff od `a29e490`, którego pierwsza część była już zatwierdzona lokalnie.
