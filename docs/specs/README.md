# Indeks specyfikacji

Każda nowa specyfikacja dodaje tu jeden wiersz w tym samym commicie.

| Specyfikacja | Obszar | Status |
| --- | --- | --- |
| [Tryb „uzgadniaj”](tryb-uzgadniaj.md) | uzgadnianie wyciągu z liniami Dolibarra bez zapisów finansowych (D2) | [do potwierdzenia]; poziom `deep`; czeka na zatwierdzenie właściciela. D3 część 1 (czysta logika) zaimplementowana, po obu bramkach, zatwierdzona `9ff6a73` (§18); D0a domknięty poza B-4 (§24); D4: harness i testy braku zapisów, blokada jako przygotowany Red (§23); analiza zależności D3 części 2 od N1 z podziałem na przyrosty i decyzjami W-0…W-10 (§25); przyrost 2P (2P-1…2P-6, §26; 2P-6 bez walidacji na schematach ISO, brak dostępu); przyrost 2A: magazyn trybu rachunku i blokada importu (§27, obie bramki); przyrost 2B: klej tylko do odczytu, `ReconcileService` i `DolibarrLedger` (§28, obie bramki); przyrost 2C: archiwum dowodu i rejestr wyciągów, `EvidenceRegistry` (§29, obie bramki); przyrost 2D: rejestr decyzji, `DecisionRegister` (§30, obie bramki); przyrost 2E: ekran wyniku z decyzjami `reconcile.php`, uprawnienie `reconcile` (§31, obie bramki); przyrost 2F: odsyłacz do natywnego uzgodnienia, numer wyciągu, „potwierdzone natywnie” (§32, obie bramki); przyrost 2G: odbiór R2-B1…R2-B4 i UZG-63 na harnessie, D3 część 2 „teraz” zamknięta, elementy po E13 i po N1 w §33.4 (§33, obie bramki); przyrost porządkowy: deprecacje PHP 8.2–8.5 usunięte bez zmiany parsowania (§34, obie bramki) |
| [Odbiór EBICS](odbior-ebics.md) | pobieranie wyciągów camt.053 przez EBICS 3.0 (BTD) jednym odbiornikiem, trwały zapis przed potwierdzeniem (D6) | zatwierdzona 2026-12-19 (§14a); poziom `deep`; D6-1 (czysta logika) zrobiony (§17); D6-0 próba biblioteki (§19); D6-2a rdzeń odbiornika (§18); D6-2b adapter, konfiguracja, CLI (§20, obie bramki); D6-3 moduł: rejestracja paczek, kontrole, „Pobierz”, ekran (§21, obie bramki) |

Wcześniejsze notatki techniczne są w `docs/spikes/`.
