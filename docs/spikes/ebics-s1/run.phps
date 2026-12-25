<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/autoload.php';

use EbicsApi\Ebics\Contexts\BTDContext;
use EbicsApi\Ebics\Contexts\RequestContext;
use EbicsApi\Ebics\Contracts\EbicsClientInterface;
use EbicsApi\Ebics\EbicsClient;
use EbicsApi\Ebics\Factories\Crypt\RSAFactory;
use EbicsApi\Ebics\Factories\SignatureFactory;
use EbicsApi\Ebics\Models\Bank;
use EbicsApi\Ebics\Models\DownloadTransaction;
use EbicsApi\Ebics\Models\EbicsClientOptions;
use EbicsApi\Ebics\Models\Keyring;
use EbicsApi\Ebics\Models\User;
use EbicsApi\Ebics\Models\X509\BankX509Generator;
use EbicsApi\Ebics\Orders\BTD;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use EbicsApi\Ebics\Services\Processor\Base64Encoder;
use EbicsApi\Ebics\Services\RandomService;
use EbicsApi\Ebics\Services\TransactionKeyResolver;
use EbicsApi\Ebics\Tests\Helpers\SigningHttpClient;
use Spike\EventLog;
use Spike\FakeBank;
use Spike\TamperingClient;

const OUT = __DIR__ . '/out';
const FAKE_URL = 'https://fake-bank.invalid/ebics'; // never contacted: HTTP client is the in-process fake
const USER_PASS = 'fake-user-pass';
const BANK_PASS = 'fake-bank-pass';

@mkdir(OUT, 0777, true);

// ---------- crypto helpers (library classes) ----------
$aes = new AESEncryptor(new TransactionKeyResolver());
$rsaFactory = new RSAFactory($aes);
$crypt = new CryptService($rsaFactory, $aes, new RandomService(), new Base64Encoder());
$sigFactory = new SignatureFactory($rsaFactory);

// ---------- fictitious bank, user, keys ----------
$bank = new Bank('FAKEHOST', FAKE_URL);
$user = new User('FAKEPARTNER', 'FAKEUSER');
$keyring = new Keyring(Keyring::VERSION_30);
$keyring->setPassword(USER_PASS);
$x509 = new BankX509Generator();           // EBICS 3.0 needs X.509 certs (self-signed, local)
$x509->setCertificateOptionsByBank($bank);
$keyring->setCertificateGenerator($x509);
(new EbicsClient($bank, $user, $keyring))->createUserSignatures(); // A006/E002/X002 generated locally
$bankX = $crypt->generateKeyPair(BANK_PASS);
$bankE = $crypt->generateKeyPair(BANK_PASS);
// as if HPB was done: only bank public keys + certificates in the keyring
$bankSigX = $sigFactory->createSignatureX($bankX->getPublicKey());
$bankSigX->setCertificateContent($sigFactory->createSignatureXFromKeys($bankX, $x509)->getCertificateContent());
$bankSigE = $sigFactory->createSignatureE($bankE->getPublicKey());
$bankSigE->setCertificateContent($sigFactory->createSignatureEFromKeys($bankE, $x509)->getCertificateContent());
$keyring->setBankSignatureX($bankSigX);
$keyring->setBankSignatureE($bankSigE);

// ---------- order data: ZIP container with two fictitious camt.053 ----------
function camt(string $id, string $amt): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">'
        . "<BkToCstmrStmt><GrpHdr><MsgId>$id</MsgId><CreDtTm>2026-12-18T06:00:00</CreDtTm></GrpHdr>"
        . "<Stmt><Id>$id-S</Id><Acct><Id><IBAN>CH4299999000000000001</IBAN></Id></Acct>"
        . "<Ntry><Amt Ccy=\"CHF\">$amt</Amt><CdtDbtInd>CRDT</CdtDbtInd></Ntry></Stmt></BkToCstmrStmt></Document>";
}
$zipPath = OUT . '/bank_container.zip';
@unlink($zipPath);
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE);
$zip->addFromString('camt053_FAKE_0001.xml', camt('FAKE-0001', '100.00'));
$zip->addFromString('camt053_FAKE_0002.xml', camt('FAKE-0002', '250.50') . str_repeat("<!-- pad -->\n", 400));
$zip->close();
$zipBytes = file_get_contents($zipPath);
$zipSha = hash('sha256', $zipBytes);

function receiptXml(string $xml): string
{
    return preg_match('#<TransferReceipt.*?</TransferReceipt>#s', $xml, $m) ? $m[0] : '(no TransferReceipt)';
}

/**
 * @param callable(EventLog,string):(?callable) $closureFactory
 */
function scenario(string $name, array $bankOpts, ?callable $closureFactory, string $wrap = 'none'): FakeBank
{
    global $bank, $user, $keyring, $crypt, $aes, $zipBytes, $zipSha, $bankX;
    echo "\n===== $name =====\n";
    $dir = OUT . '/' . preg_replace('/\W+/', '_', $name);
    @mkdir($dir, 0777, true);
    $log = new EventLog();
    $fake = new FakeBank(
        $log, $crypt, $aes, $keyring->getUserSignatureE()->getPublicKey(), $zipBytes,
        $bankOpts['segments'] ?? 1,
        $bankOpts['initReturnCode'] ?? '000000',
        $bankOpts['receiptMode'] ?? 'ok',
        $bankOpts['receiptReturnCode'] ?? '011000',
        $bankOpts['transferWithKey'] ?? false
    );
    $http = $fake;
    if ($wrap === 'sign' || $wrap === 'tamper') {
        $http = new SigningHttpClient($fake, $bankX, BANK_PASS);
    }
    if ($wrap === 'tamper') {
        $http = new TamperingClient($http);
    }
    $options = (new EbicsClientOptions())
        ->setHttpClient($http)
        ->setSchemaDir(__DIR__ . '/../lib/doc/schema');
    $client = new EbicsClient($bank, $user, $keyring, $options);

    $btdContext = BTDContext::resolveInstance()
        ->setServiceName('EOP')
        ->setScope('CH')
        ->setMsgName('camt.053')
        ->setMsgNameVersion('08')
        ->setContainerType('ZIP')
        ->setParserFormat(EbicsClientInterface::FILE_PARSER_FORMAT_ZIP_FILES);
    $reqCtx = new RequestContext();
    if ($closureFactory !== null) {
        $reqCtx->setAckClosure($closureFactory($log, $dir));
    }
    $order = new BTD($btdContext, new DateTime('2026-12-01'), new DateTime('2026-12-18'), $reqCtx);

    try {
        $result = $client->executeDownloadOrder($order);
        $log->add('caller: executeDownloadOrder returned ' . get_class($result));
        $files = $result->getDataFiles();
        echo 'result data sha256 == bank zip: ' . var_export(hash('sha256', $result->getData()) === $zipSha, true)
            . '; dataFiles: ' . implode(',', array_keys($files)) . "\n";
        $receipt = $result->getTransaction()->getReceipt();
        if ($receipt) {
            echo 'transaction->getReceipt() ReturnCode: '
                . $receipt->getElementsByTagName('ReturnCode')->item(0)->nodeValue . "\n";
        }
    } catch (Throwable $e) {
        $log->add('caller: caught ' . get_class($e) . ' message="' . $e->getMessage() . '" code=' . $e->getCode());
        if ($e->getPrevious()) {
            $log->add('caller: previous ' . get_class($e->getPrevious()));
        }
    }
    foreach ($fake->received as $i => $r) {
        file_put_contents(sprintf('%s/%02d_%s_request.xml', $dir, $i + 1, $r['phase']), $r['xml']);
        if ($r['phase'] === 'Receipt') {
            echo "Receipt request body: " . receiptXml($r['xml']) . "\n";
        }
    }
    echo "events:\n  " . implode("\n  ", $log->events) . "\n";
    return $fake;
}

// closure: persist first, then ack
$storeAndAck = function (bool $ret = true) use ($zipSha) {
    return fn(EventLog $log, string $dir) => function (DownloadTransaction $t) use ($log, $dir, $zipSha, $ret) {
        $log->add('closure: start (segments=' . count($t->getSegments()) . ', receipt set=' . var_export((new ReflectionProperty($t, 'receipt'))->isInitialized($t), true) . ')');
        $data = $t->getOrderData();
        $path = "$dir/stored_package.zip";
        $fh = fopen($path, 'xb');
        fwrite($fh, $data);
        fflush($fh);
        fclose($fh);
        $log->add('closure: stored ' . strlen($data) . ' B, sha256 equal to bank ZIP=' . var_export(hash('sha256', $data) === $zipSha, true)
            . ' sha256=' . substr(hash('sha256', $data), 0, 16) . '…');
        $log->add('closure: return ' . var_export($ret, true));
        return $ret;
    };
};

echo "bank ZIP sha256 = $zipSha (" . strlen($zipBytes) . " B)\n";

// 1 + 3a
$fake = scenario('3a closure stores, returns true', [], $storeAndAck(true));
$init = $fake->received[0]['xml'];
preg_match('#<OrderDetails>.*?</OrderDetails>#s', $init, $m);
echo "1) BTD init OrderDetails: " . ($m[0] ?? '?') . "\n";
preg_match('#<ebicsRequest[^>]*>#', $init, $m);
echo "1) root: " . ($m[0] ?? '?') . "\n";
echo "1) contains AuthSignature: " . var_export(str_contains($init, 'AuthSignature'), true) . "\n";

// 3b
scenario('3b closure returns false', [], $storeAndAck(false));
// 3c
scenario('3c closure throws', [], fn(EventLog $log) => function () use ($log) {
    $log->add('closure: throwing DomainException');
    throw new DomainException('storage failed (fake)', 4242);
});
// 3d
scenario('3d1 receipt post() throws', ['receiptMode' => 'throw'], $storeAndAck(true));
scenario('3d2 receipt ReturnCode 091101', ['receiptMode' => 'error', 'receiptReturnCode' => '091101'], $storeAndAck(true));
scenario('3d3 receipt ReturnCode 061099', ['receiptMode' => 'error', 'receiptReturnCode' => '061099'], $storeAndAck(true));
scenario('3d4 receipt ReturnCode 011001 (skipped)', ['receiptMode' => 'error', 'receiptReturnCode' => '011001'], $storeAndAck(true));
// 3e
scenario('3e 2 segments, transfer without TransactionKey', ['segments' => 2], $storeAndAck(true));
scenario('3e 2 segments, transfer with TransactionKey', ['segments' => 2, 'transferWithKey' => true], $storeAndAck(true));
// 3f
scenario('3f init 090005', ['initReturnCode' => '090005'], $storeAndAck(true));
// default (no closure)
scenario('no closure', [], null);
// 3g
scenario('3g signed responses', ['segments' => 2, 'transferWithKey' => true], $storeAndAck(true), 'sign');
scenario('3g tampered signed responses', [], $storeAndAck(true), 'tamper');
