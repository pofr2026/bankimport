# BankImport: zasady dla agentów

Zasady repozytorium dla każdego agenta pracującego nad **BankImport**: publicznym modułem Dolibarra do wczytywania wyciągów bankowych (CAMT, CSV) i ich uzgadniania z Dolibarrem. Moduł jest uniwersalny: kod, testy i dokumentacja nie zawierają odniesień do konkretnej firmy ani jej danych.

<!-- PROCES-WSPOLNY v1.0 START: tekst identyczny we wszystkich repozytoriach projektu; wzorzec w melody-meads-ops/proces/. Nie edytuj kopii, zmień wzorzec i roześlij. -->
## Proces wspólny v1.0

Ten rozdział jest wspólny dla wszystkich repozytoriów projektu. Rozdział „Ten projekt” niżej dopisuje to, co dotyczy tylko tego repozytorium; jeśli coś w nim jest bardziej szczegółowe, ma pierwszeństwo. Zasady zmienia tylko właściciel i tylko wprost; zadanie nigdy ich nie zmienia.

### Hierarchia instrukcji

Przed zaplanowaniem lub wykonaniem zadania, które zmienia zachowanie:

1. Przeczytaj dokument stanu projektu wskazany w „Ten projekt”.
2. Znajdź właściwą specyfikację przez indeks specyfikacji i przeczytaj tę jedną, nie sąsiednie.
3. Obejrzyj istniejący kod i testy, zanim zaproponujesz nowy kod lub abstrakcję.

Stary plan sprzeczny z kodem lub z dokumentem stanu nie obowiązuje: nazwij sprzeczność i ustal zamierzone zachowanie, zanim podejmiesz istotną decyzję.

### Jedna sesja na przyrost

Jeden przyrost VSDD prowadzi jedna sesja: rozpoznanie, implementacja, testy i przegląd zostają w niej. Pracy nad jednym przyrostem nie dzieli się między agentów. Subagenci są dozwoleni wyłącznie tak, jak opisują to tryby pracy niżej i mechanika w `CLAUDE.md`. Umiejętność (skill) zachęcająca do równoległych agentów nie jest pozwoleniem.

### VSDD: Verified Spec-Driven Development

> Specyfikacja definiuje, TDD buduje, harness testowy dowodzi.

Dla każdego zadania zmieniającego zachowanie:

1. Zdefiniuj albo potwierdź zachowanie, zakres, rzeczy poza zakresem, przypadki brzegowe i kryteria akceptacji w specyfikacji.
2. Każdemu kryterium nadaj sposób weryfikacji (test jednostkowy, integracyjny, kontraktowy, end-to-end, migracyjny albo ręczny).
3. Przed implementacją wskaż brakujący harness: fikstury, buildery, atrapy (zegar, sieć, API Dolibarra), izolowane bazy, konfigurację CI.
4. Logikę nietrywialną implementuj małymi cyklami Red-Green-Refactor. Nowy test musi najpierw upaść z oczekiwanego powodu. W trybie nadzorowanym pokaż ten Red właścicielowi; w trybach bez nadzoru zapisz dowód w specyfikacji.
5. Uruchom właściwą weryfikację i podaj, które kryteria akceptacji dowodzi.

Nie zaczynaj implementacji, gdy istotne zachowanie jest niejednoznaczne. Zapytaj o decyzję, gdy różne rozsądne interpretacje zmieniają zachowanie produktu, dane trwałe, bezpieczeństwo, pieniądze lub podatki, zgodność fiskalną albo publiczne interfejsy.

Zmiany wyłącznie w dokumentacji, formatowaniu, kodzie generowanym i inne mechaniczne nie wymagają sztucznych cykli TDD, ale wymagają proporcjonalnej weryfikacji.

### Podstawowe zasady kodu

- Zaczynaj od przypadku użycia: dla kogo, w jakiej sytuacji, co dostaje. Infrastruktura jest dozwolona, gdy nazywa przypadek, któremu służy. Kod jest kosztem, nie produktem.
- Nie modyfikuj rdzenia Dolibarra. Rozszerzaj go mechanizmami modułów: deskryptor, hooki, triggery, własne endpointy, strony i tabele. Potrzebę zmiany rdzenia zgłoś właścicielowi.
- Preferuj kod, którego nie trzeba utrzymywać, w tej kolejności: to, co już jest w repozytorium, Dolibarr, platforma PHP lub przeglądarki, obecna zależność, dobrze utrzymana biblioteka, własna implementacja. Nowa zależność wymaga decyzji właściciela.
- Bez wartości wpisanych na sztywno: reguły biznesowe, waluty, stawki MWST, precyzja zaokrągleń, teksty dla użytkownika, adresy usług, ścieżki, sekrety, limity czasu. Każda wartość trafia do konfiguracji Dolibarra, modelu domeny, plików językowych albo nazwanej stałej.
- Bez duplikacji: zanim dodasz pomocnika, poszukaj istniejącej implementacji. To samo zachowanie domenowe w kilku miejscach dostaje jedną wspólną implementację; przypadkowe podobieństwo nie uzasadnia abstrakcji.
- Komentarze wyjaśniają intencję, niezmienniki, kompromisy i obejścia, a nie powtarzają kod.
- Kod prosty, jawny i deterministyczny. I/O, sieć, magazyn i framework na krawędziach; logika domeny testowalna niezależnie.
- Wszystko, co przychodzi z zewnątrz (dane użytkownika, pliki bankowe, payloady, żądania), jest niezaufane i walidowane na granicy systemu.
- Pieniądze: w JavaScript liczby całkowite w jednostkach minimalnych, nigdy binarny float; w PHP funkcje cen i zaokrągleń Dolibarra. Zgodność kwot z Dolibarrem jest testowana, nie zakładana.
- Teksty widoczne dla użytkownika w plikach językowych modułu.
- Każde obliczenie pieniędzy i MWST oraz każda ścieżka zapisu ma testy zachowania.
- **Żadnych prawdziwych danych firm ani osób** w kodzie, testach, fiksturach, logach i dokumentacji. Tylko dane fikcyjne z poprawnymi sumami i powiązaniami.
- Nie edytuj plików generowanych ani dostarczonych z zewnątrz (vendor); generuj je ze źródeł.

### Weryfikacja i definicja ukończenia

Zanim uznasz zadanie zmieniające zachowanie za ukończone:

- uruchom formatery i analizę statyczną dla zmienionych plików i usuń nowe zgłoszenia;
- w cyklach TDD uruchamiaj najmniejsze właściwe testy, na koniec pełny właściwy zestaw, a pełny zestaw zawsze, gdy zmiana może dotknąć wspólnego zachowania, danych trwałych, pieniędzy, MWST, synchronizacji albo instalacji modułu;
- zainstaluj lub zaktualizuj moduł na prawdziwym Dolibarrze, gdy zmienił się deskryptor, SQL, uprawnienia albo hooki;
- sprawdź każde kryterium akceptacji i podaj dowód w raporcie;
- przejrzyj końcowy diff: niepowiązane zmiany, duplikacja, wartości na sztywno, nieaktualne komentarze, brakujące testy;
- zakończ raportem, które moduły (katalogi) się zmieniły i dlaczego, po jednym wierszu;
- zmiana widoczna dla użytkownika dodaje jeden punkt do dziennika zmian w tym samym commicie, opisany słowami użytkownika. Po ukończeniu funkcji zaproponuj najmniejsze podbicie wersji `X.Y.Z`, ale **nigdy nie podbijaj wersji bez słowa właściciela**;
- nowa specyfikacja dodaje wiersz do indeksu specyfikacji w tym samym commicie;
- **każdy commit zostawia dokumenty stanu prawdziwe**: status specyfikacji, dokument stanu projektu, indeks. Aktualizujesz je na końcu, po testach i przeglądzie. Plik przekazania opisujący ukończone zadanie przepisujesz dla następnego albo usuwasz.

Nigdy nie twierdź, że kontrola przeszła, jeśli jej nie uruchomiono. Gdy nie da się jej uruchomić, podaj polecenie, powód i pozostałe ryzyko.

### Bramki przeglądu

Każdy commit zmieniający zachowanie przechodzi **dwa** przeglądy, po zielonym zestawie testów i czystej analizie statycznej, przed dodaniem do indeksu Git. Każde zgłoszenie oceń, popraw to, co jest prawdziwe, uruchom bramki ponownie i zapisz zgłoszenia ze statusem w specyfikacji przyrostu.

1. **Przegląd w sesji: poprawność, pieniądze, synchronizacja, bezpieczeństwo.** Prowadzi go sesja, która pisała kod, bo tylko ona zna niezmienniki przyrostu. Pracuj od repozytorium na zewnątrz (szukaj zachowania, zanim uznasz je za nowe), nie czytaj diffu od góry, przytakując mu.
2. **Niezależny przegląd jakości: świeży kontekst, tylko odczyt.** Recenzent bez historii sesji czyta niezatwierdzony diff pod kątem jakości, wartości na sztywno, duplikacji w całym repozytorium, martwego kodu, komentarzy powtarzających kod i wydajności.

Nieudane uruchomienie recenzenta można powtórzyć raz. Jeśli nadal się nie da, przejdź na przegląd w sesji **i powiedz to wprost**. Bramki nigdy nie pomija się po cichu.

### Git

- Push tylko na wyraźne polecenie właściciela albo na podstawie jego stałej decyzji zapisanej w „Ten projekt” (np. push na `main` po każdym zamkniętym przyroście). Bez wydań, bez podbicia wersji i bez force push bez słowa właściciela.
- Jeden deweloper: ukończona praca trafia na `main` przez fast-forward, bez pull requestów; ich rolę pełnią bramki.
- Commit, gdy przyrost jest zamknięty, a bramki zielone; nigdy w połowie kroku i nigdy na czerwonym zestawie.
- Nie pomijaj hooków (`--no-verify`).
- Push raz na zamknięty przyrost, nie po każdym commicie pośrednim; gdy jest CI, sprawdź jego wynik po pushu.
- Przed poleceniem, które może skasować niezatwierdzoną pracę, przeczytaj `git status` i zachowaj to, co tam jest.

### Tryby pracy

Tryb uruchamia właściciel, podając jego nazwę. Bez nazwy obowiązuje tryb nadzorowany. W każdym trybie bramki jakości są identyczne: VSDD z zaobserwowanym Red, oba przeglądy, formatowanie, analiza statyczna, pełny zestaw testów i reguła dziennika zmian. Brak obserwatora to powód, żeby być bardziej rygorystycznym, a nie szybszym.

| | Nadzorowany | Nocny | Nocny plus | Max |
| --- | --- | --- | --- | --- |
| Uruchomienie | domyślny | „tryb nocny” | „tryb nocny plus” | „tryb max” |
| Kto patrzy | właściciel | nikt | nikt | nikt albo właściciel z doskoku |
| Praca | zadanie po zadaniu | kolejka bez przerw do pauzy | jak nocny | do końca kolejki lub budżetu |
| Subagenci | tylko recenzent | tylko recenzent | wykonawca, potem recenzent, kolejno | wykonawcy, gdy opłaca się to tokenowo; recenzent |
| Model wykonawcy | według poziomu zadania | według poziomu zadania | Opus | Haiku, Sonnet, Opus albo Fable według trudności |
| Decyzje bez właściciela | brak | brak | odwracalne, oznaczone | odwracalne, oznaczone |
| Raport | stan w specyfikacji | stan w specyfikacji | raport poranny | raport końcowy |

#### Tryb nocny

- **Pracuj bez przerw** przez uzgodnioną kolejkę. Nie pytaj o to, co rozstrzygają kolejka i plany. Prawdziwe blokady (decyzja o schemacie, istotna niejednoznaczność produktu, pieniądze, MWST lub podatki z dwiema rozsądnymi interpretacjami) zapisz w specyfikacji i zgłoś, a najpierw zrób wszystko, co może iść bez odpowiedzi.
- **Pauzuj przed wyczerpaniem budżetu tokenów, nigdy w połowie kroku.** Przed każdą pauzą stan musi być bezpieczny: zielony zestaw, ukończona praca przejrzana i zatwierdzona, stan i następny krok zapisane w specyfikacji.
- **Długość pierwszej pauzy** uzgadniasz z właścicielem na starcie. Potem każde wybudzenie wznawia pracę, jeśli kolejka nie jest pusta. Zatrzymaj się i czekaj tylko wtedy, gdy następny element naprawdę wymaga odpowiedzi właściciela, i powiedz której.
- **Push** tylko tak, jak pozwala rozdział Git i „Ten projekt”. Kolejka bez nadzoru nigdy nie zawiera wydania.

#### Tryb nocny plus

Tryb nocny z dwoma dodatkami: niewielka pomoc agentów i odwracalne decyzje bez właściciela. Obowiązuje każda zasada trybu nocnego, chyba że ten punkt mówi inaczej.

- **Start (właściciel przy komputerze):** sesja pokazuje kolejkę z zależnościami i zadaje naraz wszystkie otwarte pytania, każde z rekomendacją; uzgadnia budżet (godzina końca albo liczba przyrostów) i pierwszą pauzę; sprawdza listę uprawnień, bo jedno okno zgody zatrzymuje całą noc.
- **Wariant oszczędny jest domyślny:** najwyżej jeden subagent naraz, najpierw wykonawca (Opus, we własnym worktree, prowadzi bramkę 1 i swoje testy celowane), potem recenzent bramki 2. Szerszą równoległość właściciel włącza wprost albo przez tryb max.
- **Sesja główna integruje:** pełny zestaw, testy end-to-end, analiza statyczna zintegrowanego drzewa, wszystko, co dotyka prawdziwego Dolibarra, dokumenty stanu, commit i push.
- **Decyzje odwracalne** (UX, nazewnictwo, wariant w obrębie specyfikacji) sesja podejmuje sama i oznacza w specyfikacji jako **[do potwierdzenia]**, z powodem i odrzuconą alternatywą; trafiają też do dziennika decyzji w raporcie.
- **Warunki zatrzymania:** przy blokadzie przejdź do następnego niezależnego zadania; dwa niepowodzenia tego samego testu z niejasnego powodu odkładają zadanie; gdy wszystko jest zablokowane albo budżet wyczerpany, napisz raport i zakończ w stanie bezpiecznym.
- **Raport poranny** w katalogu raportów wskazanym w „Ten projekt”, zatwierdzony z ostatnim commitem nocy: commity, kontrole uruchomione i nieuruchomione z wynikami, dziennik decyzji [do potwierdzenia], odłożone zadania z powodem, prompt startowy następnej sesji.

#### Tryb max

Tryb do pracy bez przerw aż do zakończenia kolejki. Obowiązują wszystkie zasady trybu nocnego plus, z tymi zmianami:

- **Praca do końca:** sesja kończy, gdy kolejka jest pusta, budżet wyczerpany albo wszystkie pozostałe zadania czekają na decyzję właściciela.
- **Agenci tylko wtedy, gdy to się opłaca tokenowo:** zadanie dostaje osobnego agenta, gdy brief i raport kosztują mniej niż wykonanie go w sesji głównej. Brief zawiera gotowe ścieżki i kryterium ukończenia, raport agenta ma najwyżej kilkanaście wierszy.
- **Model według trudności:** Haiku do wyszukiwania, Sonnet do pracy mechanicznej, Opus do zwykłych przyrostów, Fable do najtrudniejszych zadań poziomu `deep` (schemat, pieniądze i MWST, synchronizacja, bezpieczeństwo, istotna niejednoznaczność), gdy wyższy koszt jest uzasadniony.
- **Równoległość tylko dla zadań niezależnych,** każde we własnym worktree, na rozłącznych plikach. Zadania dotykające schematu, protokołu synchronizacji lub kodu decydującego o kwocie, stawce, zaokrągleniu, płatności czy numerze dokumentu idą kolejno, z jednym wykonawcą naraz.
- **Recenzent bramki 2** pozostaje jeden: Opus, tylko odczyt, jeden naraz.
- **Raport końcowy** jak poranny, plus lista zadań przekazanych agentom (model i uzasadnienie) oraz zużycie budżetu.

#### Nigdy bez właściciela (w żadnym trybie bez nadzoru)

Migracje opublikowanych danych, zmiany opublikowanego protokołu lub formatu, zachowanie pieniędzy, MWST lub podatków z dwiema rozsądnymi interpretacjami, wydanie i podbicie wersji, nowa zależność, usuwanie danych, zmiana licencji, wpisy `git stash`. Takie zadanie się odkłada, nie zgaduje. „Ten projekt” może dopisać kolejne pozycje.

### Przegląd kodu na życzenie

„Zrób code review”, `/code-review` i podobne oznaczają systematyczny przegląd bieżącego diffu lub gałęzi. Wynik to lista zgłoszeń od najpoważniejszych, z plikiem i wierszem, bez zmian w kodzie, chyba że właściciel prosi o poprawki (`--fix`). Osie: poprawność (przypadki brzegowe, pieniądze), bezpieczeństwo (uprawnienia Dolibarra, CSRF, SQL, XSS, wycieki danych), czytelność i utrzymanie, testy, architektura (bez zmian rdzenia, granice modułów). „Ten projekt” może dodać osie. `/code-review ultra` (płatny przegląd w chmurze) uruchamia tylko właściciel.
<!-- PROCES-WSPOLNY v1.0 KONIEC -->

## Ten projekt

### Dokumenty

- Dokument stanu: `docs/specs/stan-projektu.md`. Indeks specyfikacji: `docs/specs/README.md`.
- Instalacja i konfiguracja: `INSTALL.md`, `SETUP_GUIDE.md`, uprawnienia: `PERMISSIONS.md`.
- Polecenia: `composer install`, testy jednostkowe `vendor/bin/phpunit` (konfiguracja `phpunit.xml`).

### Zasady zawsze obowiązujące (przeniesione z dotychczasowego `CLAUDE.md`)

1. **Ścisłe TDD (red-green-refactor).** Najpierw test, który upada z oczekiwanego powodu, potem kod produkcyjny. W trybie nadzorowanym pokaż Red właścicielowi przed implementacją; w trybach bez nadzoru zapisz dowód w specyfikacji.
2. **Bez duplikacji logiki.** Ta sama logika w dwóch lub więcej miejscach trafia do jednego wspólnego pomocnika (np. klasa w `core/class/`, jak `FeeSplitter` czy `EntryPlan`).
3. **Bez wartości na sztywno.** Magiczne liczby i teksty idą do nazwanych stałych albo konfiguracji.
4. **Najpierw ponowne użycie.** Przed nową logiką sprawdź, czy istniejące dane, pomocnik albo natywne API Dolibarra już to zapewnia (np. `num_releve` zamiast własnego zakresu).

Jeśli zmiana łamałaby którąś z tych zasad, zatrzymaj się i zgłoś to, zamiast działać po cichu.

### Weryfikacja specyficzna

- Harness: dziś tylko testy jednostkowe czystych klas. Ścieżki zapisu do Dolibarra wymagają testów integracyjnych na jednorazowym Dolibarrze (do zbudowania); do tego czasu ich zmiana to przyrost `deep` z próbą na kopii.
- Fikstury: wyłącznie wyciągi fikcyjne z poprawnymi saldami i sumami; żadnych prawdziwych IBAN, nazw ani kwot.
- Dziennik zmian: `ChangeLog.md`, sekcja „Niewydane” na górze.
- Przegląd w sesji (bramka 1) sprawdza dodatkowo: brak podwójnych linii przy ponownym imporcie i nakładających się wyciągach, odporność parsera na niezaufany XML (bez encji zewnętrznych), zgodność rachunku, waluty i podmiotu, uprawnienia i CSRF, brak jawnego IBAN w notatkach i logach.

### Tryby bez nadzoru

- Raport poranny i końcowy: `docs/night-reports/RRRR-MM-DD.md`.
- Nigdy bez właściciela, dodatkowo: każda zmiana ścieżki, która zapisuje do tabel banku lub płatności Dolibarra; zmiana znaczenia klucza importu; zmiana wydawcy, numeru modułu lub licencji.

### Decyzje właściciela

| Data | Decyzja |
| --- | --- |
| 2026-12-16 | Wspólny proces v1.0 dla wszystkich repozytoriów projektu, tryb max, zasady po polsku. |
| 2026-12-16 | Push na `main` po każdym zamkniętym przyroście. Bez wydań, bez podbicia wersji, bez force push. |
| 2026-12-19 | Specyfikacja D6 Odbiór EBICS zatwierdzona (E-P1…E-P8 według rekomendacji); decyzje sesji z D6-1, D6-2a i D6-2b przyjęte w całości. Zgoda na zgłoszenie błędu autorowi `ebics-api/ebics-client-php` (bez danych firmy). |
| 2026-12-19 | D3 część 2 (`docs/specs/tryb-uzgadniaj.md` §25.7): W-0…W-10 przyjęte według rekomendacji. P6 zmienione: schemat budujemy teraz na danych fikcyjnych; publiczne wydanie z rejestrem decyzji dopiero po potwierdzeniu przepisu tożsamości w N1. Zgoda na zmianę ścieżki zapisu w 2A (blokada dodaje tylko odmowy). Priorytet: narzędzie uniwersalne, nie pod jedną firmę. |
| 2026-12-19 | Zatwierdzona specyfikacja EntryReview H2, decyzja W1: osobny przyrost BankImport — parser czyta rachunek kontrahenta (`RltdPties/{Dbtr|Cdtr}Acct/Id`: IBAN i `Othr/Id`) i kod operacji `BkTxCd` (`Domn/Cd`, `Fmly/Cd`, `SubFmlyCd`, `Prtry`; W2) do modelu **tylko w pamięci** (poza `toArray()`, tożsamościami, odciskami, skrótami treści, tabelami i logami); fasada tylko do odczytu z numerem wersji kontraktu i kontrolą prawa `reconcile`; K1 §4a uzupełniony o te pola. Wersja BankImport bez podbicia do osobnej decyzji. |
| 2026-12-19 | Wersja modułu podbita do **0.1.0** (D3 cz. 2 „teraz”, D6-3, H2 W1, porządki PHP). To nie jest publiczne wydanie: wydanie z rejestrem decyzji dopiero po potwierdzeniu przepisu tożsamości w N1 (W-1). Bez tagu (tag ustawia właściciel). |
| 2026-12-24 | Właściciel do sesji głównej: „Podejmij decyzję, się potrafi się Fable o rekomendacje. Działaj samodzielnie” oraz na dziś tryb max z wieloma agentami bez ograniczeń. Sesja główna rozstrzyga otwarte pytania projektowe i zapisuje je z powodem, do wglądu; lista „Nigdy bez właściciela” bez zmian. |
| 2026-12-24 | **Decyzje sesji głównej** (po rekomendacji Fable, do wglądu): (1) P9: pola `Sammlerreferenz=` i `GlaeubigerId=` w notatce zostają (opisują wierzyciela i paczkę, są śladem do wyjaśnienia polecenia zapłaty); (2) minimalny Dolibarr to **24.0.2** we wszystkich dokumentach i w deskryptorze; tego samego dnia zmienione z 23.0, a potem z 24.0, bo rdzeń do 24.0.1 włącznie (sprawdzone 23.0.3, 24.0.0, 24.0.1) nie zaznacza linii w liście otwieranej z ekranu uzgadniania, a 24.0.2 to pierwsza wersja z zielonym pełnym zestawem (`tryb-uzgadniaj.md` §37.5, §38); CI sprawdza tylko 24, a TakePOS Next i EntryReview wymagają 24; (3) testy integracyjne z harnessu trafiają do CI. |
| 2026-12-24 | Zgoda na naprawę potwierdzonych błędów importu „bez zmiany już zapisanych linii, bez zmiany tabel i bez wydawania nowej wersji”: „Tak, napraw te błędy importu w BankImport (zlecaj w osobnych czatach)”. Obejmuje zmianę ścieżki zapisu do `llx_bank` tylko dla poprawek opisanych w `docs/specs/poprawki-importu.md`; nie obejmuje zmiany schematu, znaczenia klucza importu, istniejących linii, wydania, wersji, tagu ani nowej zależności. |
| 2026-12-25 | **Decyzja sesji głównej** (do wglądu): część testów strażnika odpowiedzi odbiornika EBICS (`ebics/src/DownloadResponseGuard.php`) jest prowadzona poza repozytorium. |
| 2026-12-25 | Zgoda na szybszy duży import. Pytanie: „Duży import: moduł wczyta znane operacje raz, zamiast szukać ich w bazie dla każdej pozycji. Zapisywane dane się nie zmienią.” Odpowiedź: „Tak, zgadzam się na wszystkie trzy zmiany w BankImport”. Rozszerza zgodę z 2026-12-24 o tę zmianę ścieżki importu (`docs/specs/poprawki-importu.md` §8), z tymi samymi granicami. |
| 2026-12-25 | Zgoda na zmianę D2E-c, przekazana przez sesję główną. Pytanie: „b) Ekran uzgadniania: domyślnie ostatnie 12 miesięcy, z informacją o starszych niewyjaśnionych pozycjach i możliwością wybrania całości.” Odpowiedź: „Tak, zgadzam się na wszystkie trzy zmiany w BankImport”. Dotyczy tylko ekranu; domyślny zakres kontraktu odczytu `read-1` (wszystkie pliki) bez zmian. Warunki i stan: `docs/specs/tryb-uzgadniaj.md` §39.5. |
| 2026-12-25 | Zgoda na zapis nowych linii bankowych bez znaków HTML. Pytanie: „Czy mam wypchnąć na main publicznego repozytorium BankImport zmianę zapisu wszystkich pięciu pól (referencja, numer wyciągu, nazwa kontrahenta, tytuł, bank) i wpisać Twoją zgodę do `AGENTS.md`?” Odpowiedź: „Tak”. Obejmuje tylko nowe linie według `docs/specs/obrona-stron.md` §6; klucz importu, zapisane linie i schemat bez zmian. |
| 2026-12-25 | Zgoda na nazwę kontrahenta z plików camt .08, przekazana przez sesję główną. Pytanie: „Czy zgadzasz się, żeby BankImport zapisywał w nowych liniach właściwą nazwę kontrahenta z plików w wersji .08?” Odpowiedź: „Tak, zapisuj właściwą nazwę kontrahenta z plików .08”. Obejmuje tylko nazwę w nowych liniach z referencją banku (`docs/specs/poprawki-importu.md` §11); zapisane linie, kwoty i klucz importu bez zmian. |
| 2026-12-25 | **Decyzja sesji głównej** (do wglądu): ekran uzgadniania i kontrakt `read-1` też podają kontrahenta z plików camt .08 zamiast zlecającego (`docs/specs/tryb-uzgadniaj.md` §41). Postać kontraktu, tożsamości, odciski i decyzje bez zmian. |
| 2026-12-25 | **Decyzje sesji głównej** (do wglądu), `docs/specs/poprawki-importu.md` §13: (1) wpis z referencją „0” rozpoznany tylko przez drugie ustawienie podziału opłat daje uwagę zamiast cichego „już zaimportowane”, w jednym komunikacie; (2) wpisy .08 bez referencji, które różnią się tylko kontrahentem, są rozróżniane w jednym pliku, a między plikami to znane ograniczenie, bo zapis innej nazwy wykracza poza zgodę; (3) linia bez klucza importu z tym samym dniem, kwotą i nazwą to dla „0” możliwy wpis ręczny: uwaga bez zapisu. |
