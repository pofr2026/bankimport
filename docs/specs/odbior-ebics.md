---
execution_tier: deep
---

# Odbiór wyciągów przez EBICS (pakiet D6)

- **Status: zatwierdzona przez właściciela 2026-12-19** (wszystkie rekomendacje E-P1…E-P8 i decyzje z §4 i §9 przyjęte, §14a). Napisana 2026-12-18 w trybie max. Implementacja jeszcze nie ruszyła: kolejność według §15, start D6-0 na słowo właściciela; połączenie z bankiem dopiero po W-1…W-3. E-P3 (wersja camt.053) to fakt do potwierdzenia w W-1, nie decyzja.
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
4. **Moduł** czyta `incoming/` (zadanie Dolibarra albo przy otwarciu ekranu), rejestruje każdą paczkę jako dowód tą samą ścieżką co wgrany plik (`tryb-uzgadniaj.md` §5, §11) i pokazuje stan z dziennika (tylko odczyt).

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

## 6. Archiwum i dziennik odbioru

- Archiwum: katalog odbiornika poza katalogiem WWW i katalogiem dokumentów Dolibarra, właściciel: użytkownik odbiornika; moduł ma tylko odczyt `incoming/`. Nazwa pliku z SHA-256, bez nazw nadanych przez bank albo użytkownika.
- Plik w archiwum jest niezmienny; ponowne pobranie tych samych bajtów (ten sam SHA-256) nie tworzy drugiego pliku, tylko wpis dziennika `duplicate_bytes`.
- Dziennik: plik dopisywany wierszami JSON (jeden wiersz na zdarzenie): czas, przebieg, zdarzenie, identyfikator transakcji EBICS, kod odpowiedzi banku, SHA-256, rozmiar, liczby. **Nigdy treść danych, IBAN, nazwy kontrahentów ani materiał kluczy.**
- Retencja archiwum i dziennika: §14 E-P4. Do decyzji nic nie jest usuwane automatycznie.

## 7. Przetwarzanie paczki w module

### 7.1 Rejestracja

Paczka z `incoming/` staje się dowodem w rejestrze (`tryb-uzgadniaj.md` §11, `llx_bankimport_evidence`) z kanałem `ebics` i SHA-256 kontenera. Każdy plik z kontenera jest osobnym dowodem podrzędnym (komunikat camt.053) ze swoim SHA-256. Ten sam SHA-256 już zarejestrowany: brak nowych wierszy (jak `tryb-uzgadniaj.md` §5).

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
- Wyciąg o odcisku już znanym: nowy dowód jest dopinany jako dodatkowe źródło tego samego wyciągu (`llx_bankimport_entry_source`), bez nowych wpisów; oznaczenie DUPL i numer 999 są tylko zapisywane.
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
- Teksty w plikach językowych (`de_CH`, `en_US` i dotychczasowe), każda blokada mówi, dlaczego i co zrobić (ADR-0003 K4).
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
| E-P1 | Biblioteka EBICS (nowa zależność). Sprawdzone 2026-12-18: `ebics-api/ebics-client-php`, licencja MIT, wersja 3.2.1 (27.08.2026), EBICS 3.0 i BTD, wymaga PHP ^8.5 i rozszerzeń bcmath, curl, dom, json, openssl, zip, zlib; potwierdzenie sterowane funkcją `setAckClosure`; nie weryfikuje sama skrótów kluczy banku; atrapa serwera tylko w płatnej wersji. Innych bibliotek PHP nie sprawdzono. | ta biblioteka w odbiorniku (osobny proces, §4), zablokowana wersja, po próbie S-1; licencja MIT zgodna z GPL modułu |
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

- 2026-12-19: **D6-1 zaimplementowany** (tryb max): §17.
- 2026-12-19: **D6-0 (próba S-1) zrobiona**: założenie §5 potwierdzone, trzy warunki dla adaptera (§19). **D6-2a (rdzeń odbiornika) zaimplementowany**, obie bramki (§18). Dalej D6-2b (adapter biblioteki, konfiguracja, CLI, klucze banku).
- 2026-12-19: zatwierdzona przez właściciela, wszystkie rekomendacje przyjęte (§14a). Następny krok: D6-0 (próba S-1 biblioteki bez banku) albo D6-1 (czysta logika, może ruszyć przed N1), na słowo właściciela.
- 2026-12-18: specyfikacja napisana (tryb max), czeka na zatwierdzenie właściciela i odpowiedzi E-P1…E-P8. Decyzje [do potwierdzenia]: rozdział odbiornik/moduł (§4), brak automatycznego zapisu dla trybu `import` (§9). Fakty o bibliotece pochodzą z odczytu jej źródeł i Packagist w tej sesji (podsumowanie, nie pełny audyt kodu); arkusz banku nieodczytany.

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

Decyzje [do potwierdzenia]:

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

Podział D6-2 (decyzja odwracalna, [do potwierdzenia]): **D6-2a** to rdzeń odbiornika niezależny od biblioteki — archiwum z zapisem trwałym, dziennik, blokada przebiegu, katalog przekazania, kolejność „zapis przed potwierdzeniem” — sprawdzany atrapą transportu; **D6-2b** to adapter biblioteki EBICS, plik konfiguracyjny, polecenie CLI, weryfikacja kluczy banku (§8.3), lista dozwolonych zleceń (§8.4) i odmowa startu w środowisku testowym (§8.5), po wyniku próby D6-0. Powód: rdzeń decyduje o tym, czy plik może zginąć, i da się go udowodnić bez biblioteki; adapter zależy od wyniku próby.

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

Decyzje [do potwierdzenia]:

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

Dodatkowe decyzje [do potwierdzenia]:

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
