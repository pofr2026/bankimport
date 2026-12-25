<?php

namespace BankImport\Tests\Support\Integration;

/**
 * A logged-in browser session against the harness web server (same container), built on the curl
 * extension already present in the Dolibarr image: no new dependency. Used where D4 must prove the
 * server side refuses a forged request (R2-B4), which calling PHP classes directly cannot show.
 */
final class HttpSession
{
    private const TIMEOUT_SECONDS = 30;
    /** Longest wait of one step of postTogether() for network activity. */
    private const PUMP_SECONDS = 0.05;

    private string $cookieJar;

    /** @var array<string, string> headers of the last response (lower-case names; the last value of each) */
    public array $lastHeaders = [];

    /** HTTP status of the last response. */
    public int $lastStatus = 0;

    private function __construct()
    {
        $jar = tempnam(sys_get_temp_dir(), 'bi-cookies-');
        if ($jar === false) {
            throw new \RuntimeException('No cookie jar');
        }
        $this->cookieJar = $jar;
    }

    public function __destruct()
    {
        @unlink($this->cookieJar);
    }

    public static function loginAsHarnessAdmin(): self
    {
        return self::loginAs((string) getenv('BI_HARNESS_ADMIN_LOGIN'), (string) getenv('BI_HARNESS_ADMIN_PASSWORD'));
    }

    public static function loginAs(string $login, string $password): self
    {
        $session = new self();
        $loginPage = $session->get('/index.php');
        $session->post('/index.php', [
            'token'         => self::token($loginPage),
            'actionlogin'   => 'login',
            'loginfunction' => 'loginfunction',
            'username'      => $login,
            'password'      => $password,
        ]);
        if (strpos($session->get('/index.php'), 'name="actionlogin"') !== false) {
            throw new \RuntimeException('Harness login failed for ' . $login);
        }
        return $session;
    }

    public function get(string $path): string
    {
        return $this->request($path, null);
    }

    /** @param array<string, string|\CURLFile> $fields */
    public function post(string $path, array $fields): string
    {
        return $this->request($path, $fields);
    }

    /** The CSRF token of the first form on the page. */
    public static function token(string $html): string
    {
        return self::hiddenField($html, 'token');
    }

    /** The token Dolibarr announces in the page head for the next request (pages without a form). */
    public static function metaToken(string $html): string
    {
        if (preg_match('/<meta name="anti-csrf-newtoken" content="([^"]*)"/', $html, $m) !== 1) {
            throw new \RuntimeException('Page announces no CSRF token');
        }
        return html_entity_decode($m[1]);
    }

    public static function hiddenField(string $html, string $name): string
    {
        $quoted = preg_quote($name, '/');
        if (preg_match('/name="' . $quoted . '"\s+value="([^"]*)"/', $html, $m) !== 1) {
            throw new \RuntimeException('Hidden field ' . $name . ' not found');
        }
        return html_entity_decode($m[1]);
    }

    public static function hasHiddenField(string $html, string $name): bool
    {
        return preg_match('/name="' . preg_quote($name, '/') . '"\s+value="/', $html) === 1;
    }

    /**
     * Sends one POST per session at the same time and runs $whileOpen while the server works on them.
     *
     * @param list<array{0: self, 1: string, 2: array<string, string>}> $requests session, path, fields
     * @param callable $whileOpen called once with a function that lets the requests proceed one step
     * @return list<string> pages in the order of $requests
     */
    public static function postTogether(array $requests, callable $whileOpen): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as [$session, $path, $fields]) {
            $handles[] = $handle = $session->handle($path, $fields);
            curl_multi_add_handle($multi, $handle);
        }
        $pump = static function () use ($multi): int {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, self::PUMP_SECONDS);
            return $running;
        };
        try {
            $whileOpen($pump);
        } finally {
            while ($pump() > 0);
        }
        return array_map(static fn($handle): string => self::body($handle, curl_multi_getcontent($handle)), $handles);
    }

    private function request(string $path, ?array $fields): string
    {
        $curl = $this->handle($path, $fields);
        $body = curl_exec($curl);
        $this->lastStatus = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return self::body($curl, $body);
    }

    /** @param string|bool|null $body what curl read; the page, or an exception for a failed request */
    private static function body(\CurlHandle $curl, $body): string
    {
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $status === 0 || $status >= 500) {
            throw new \RuntimeException('HTTP ' . $status . ' for ' . curl_getinfo($curl, CURLINFO_EFFECTIVE_URL) . ': ' . curl_error($curl));
        }
        return $body;
    }

    private function handle(string $path, ?array $fields): \CurlHandle
    {
        $curl = curl_init((string) getenv('BI_HARNESS_BASE_URL') . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECONDS,
        ]);
        $this->lastHeaders = [];
        curl_setopt($curl, CURLOPT_HEADERFUNCTION, function ($handle, string $line): int {
            if (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $this->lastHeaders[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        });
        if ($fields !== null) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $fields);
        }
        return $curl;
    }
}
