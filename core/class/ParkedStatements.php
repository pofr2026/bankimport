<?php

namespace BankImport;

/**
 * The uploaded statement between its preview and the confirmation (docs/specs/obrona-stron.md §5). The
 * file holds bank data, so it lies outside the web root, only the session that uploaded it reaches it,
 * and it goes with the confirmation, the cancellation, a preview that cannot be confirmed, or the next
 * visit of anyone to the import page after MAX_AGE_SECONDS.
 */
final class ParkedStatements
{
    public const MAX_AGE_SECONDS = 3600;

    private const SESSION_KEY = 'bankimport_parked';
    private const TOKEN_BYTES = 16;

    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /**
     * @param array<string, mixed> $upload element of $_FILES
     * @return string|null name of the file for the forms of the page; null when it could not be stored
     */
    public function park(array $upload): ?string
    {
        dol_mkdir($this->directory);
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $moved = dol_move_uploaded_file($upload['tmp_name'], $this->directory . '/' . $token, 1, 0, $upload['error']);
        if (!is_numeric($moved) || $moved <= 0) {
            return null;
        }
        $_SESSION[self::SESSION_KEY][$token] = true;
        return $token;
    }

    /** Path of a file this session parked; null when there is none under this name. */
    public function path(string $token): ?string
    {
        $path = $this->directory . '/' . $token;
        return isset($_SESSION[self::SESSION_KEY][$token]) && is_file($path) ? $path : null;
    }

    public function drop(string $token): void
    {
        $path = $this->path($token);
        if ($path !== null) {
            dol_delete_file($path);
        }
        unset($_SESSION[self::SESSION_KEY][$token]);
    }

    /** Files of previews that were left without an answer, whoever uploaded them. */
    public function dropAbandoned(): void
    {
        $limit = time() - self::MAX_AGE_SECONDS;
        foreach (glob($this->directory . '/*') ?: array() as $path) {
            if (is_file($path) && filemtime($path) < $limit) {
                dol_delete_file($path);
            }
        }
    }
}
