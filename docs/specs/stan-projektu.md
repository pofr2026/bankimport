# Stan projektu

Stan na 2026-12-16.

- Wersja modułu: 0.0.18. Import plików CAMT.053 i jednego profilu CSV z podglądem i zatwierdzeniem; zapis linii bankowych do Dolibarra.
- Testy: jednostkowe dla czystych klas (`tests/`). Brak testów integracyjnych na Dolibarrze.
- Tryb „uzgadniaj”: specyfikacja D2 napisana (`docs/specs/tryb-uzgadniaj.md`), status [do potwierdzenia], czeka na zatwierdzenie właściciela i odpowiedzi na pytania P1–P12 z jej §16. Kodu trybu jeszcze nie ma; schemat bazy bez zmian.
- Następny krok: D3 część 1, czysta logika bez bazy i UI (parser do modelu kanonicznego camt.053/.054, kontrole wyciągu, silnik parowania) według §12 i kryteriów oznaczonych „Część 1” w §13 specyfikacji. D3 część 2 (baza, ekrany, blokada w `writePlan()`) i D0a (IBAN w notatkach, `phpmin`) czekają na decyzje właściciela.
- Znane braki: brak unikalnego indeksu klucza importu, waluta z pliku nie jest sprawdzana, szczegóły paczek (TxDtls) są spłaszczane, CAMT.054 nie jest obsługiwany, plik źródłowy nie jest archiwizowany.
