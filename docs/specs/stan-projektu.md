# Stan projektu

Stan na 2026-12-16.

- Wersja modułu: 0.0.18. Import plików CAMT.053 i jednego profilu CSV z podglądem i zatwierdzeniem; zapis linii bankowych do Dolibarra.
- Testy: jednostkowe dla czystych klas (`tests/`). Brak testów integracyjnych na Dolibarrze.
- Następny kierunek: tryb „uzgadniaj” (porównanie wyciągu z istniejącymi liniami Dolibarra, bez tworzenia zapisów finansowych), wybierany dla rachunku obok obecnego trybu importu. Wymaga specyfikacji w `docs/specs/`.
- Znane braki: brak unikalnego indeksu klucza importu, waluta z pliku nie jest sprawdzana, szczegóły paczek (TxDtls) są spłaszczane, CAMT.054 nie jest obsługiwany, plik źródłowy nie jest archiwizowany.
