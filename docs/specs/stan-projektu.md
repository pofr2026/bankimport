# Stan projektu

Stan na 2026-12-16.

- Wersja modułu: 0.0.18. Import plików CAMT.053 i jednego profilu CSV z podglądem i zatwierdzeniem; zapis linii bankowych do Dolibarra.
- Testy: jednostkowe dla czystych klas (`tests/`), 367 testów. Brak testów integracyjnych na Dolibarrze, brak analizy statycznej i formatera w `composer.json`.
- Tryb „uzgadniaj”: specyfikacja D2 (`docs/specs/tryb-uzgadniaj.md`), status [do potwierdzenia], pytania P1–P13 w jej §16. **D3 część 1 (czysta logika w `core/class/Reconcile/`: `Money`, parser camt.053/.054 do modelu kanonicznego, kontrole wyciągu, tożsamość wpisu, dopinanie camt.054, silnik parowania, walidator decyzji, mostek sald, polityka trybu) jest zaimplementowana i zielona w drzewie roboczym, po obu bramkach, jeszcze niezatwierdzona w Git: czeka na commit sesji głównej.** Klasy nie są jeszcze wywoływane przez żaden ekran ani przez import; schemat bazy i ścieżka importu bez zmian. Decyzje podjęte bez właściciela (D1–D29), dowody Red i zgłoszenia obu bramek: §18 specyfikacji.
- Następny krok: commit D3 część 1; decyzja właściciela o §12.5 (`RemittanceRef::parseTxDtls()`, od niej zależy UZG-19 i odczyt referencji strukturalnych) oraz o D1–D29 i P13; próba na plikach banku (P3). D3 część 2 (baza, ekrany, blokada w `writePlan()`) i D0a (IBAN w notatkach, `phpmin`) czekają na decyzje właściciela.
- Znane braki: brak unikalnego indeksu klucza importu, waluta z pliku nie jest sprawdzana, szczegóły paczek (TxDtls) są spłaszczane, CAMT.054 nie jest obsługiwany, plik źródłowy nie jest archiwizowany.
