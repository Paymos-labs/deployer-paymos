<?php

declare(strict_types=1);

namespace Deployer\Tests;

use Deployer\Deployer;
use Deployer\Exception\ConfigurationException;
use Deployer\Exception\Exception;
use Deployer\Host\Localhost;
use Deployer\PaymosStandaloneRuntime;
use Deployer\Task\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Deployer\paymos_authorization_header;
use function Deployer\paymos_canonical_query;
use function Deployer\paymos_decode_verified_webhook;
use function Deployer\paymos_format_error_detail;
use function Deployer\paymos_http_request;
use function Deployer\paymos_is_blocked_ip;
use function Deployer\paymos_mask_key;
use function Deployer\paymos_parse_problem_details;
use function Deployer\paymos_redact_secrets;
use function Deployer\paymos_sign_request;
use function Deployer\paymos_sign_webhook_payload;
use function Deployer\paymos_string_to_sign;
use function Deployer\paymos_validate_api_url;
use function Deployer\paymos_validate_bool_option;
use function Deployer\paymos_validate_credentials;
use function Deployer\paymos_validate_project_id;
use function Deployer\paymos_validate_timeout;
use function Deployer\paymos_validate_webhook_secret;
use function Deployer\paymos_validate_webhook_url;
use function Deployer\paymos_verify_webhook_signature;
use function Deployer\set;

final class PaymosRecipeTest extends TestCase
{
    private const CONTRACT_SHA256 = 'd1f162106fe7583f1843b197f37bc652bc36513d619b1eafef6dc38f5a7bf975';

    private ?Deployer $deployer = null;

    private ?BufferedOutput $bufferedOutput = null;

    /** @var resource|null */
    private $serverProc = null;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        if (class_exists(Deployer::class)) {
            $console = new Application();
            $input = new ArrayInput([]);
            $output = new BufferedOutput();
            $this->bufferedOutput = $output;
            $this->deployer = new Deployer($console);
            $this->deployer['input'] = $input;
            $this->deployer['output'] = $output;
            Context::push(new Context(new Localhost()));
        } else {
            PaymosStandaloneRuntime::reset();
        }

        require $this->recipePath();
    }

    protected function tearDown(): void
    {
        if ($this->serverProc !== null) {
            @proc_terminate($this->serverProc);
            @proc_close($this->serverProc);
            $this->serverProc = null;
        }

        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];

        if ($this->deployer !== null) {
            Context::pop();
            $this->deployer = null;
            $this->bufferedOutput = null;
        }
    }

    private function recipePath(): string
    {
        foreach ([
            __DIR__ . '/../contrib/paymos.php',
            __DIR__ . '/../../../contrib/paymos.php',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        self::fail('Could not locate contrib/paymos.php.');
    }

    private function contractPath(): string
    {
        foreach ([
            __DIR__ . '/fixtures/contract.json',
            __DIR__ . '/../../fixtures/contract.json',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        self::fail('Could not locate contract.json fixture.');
    }

    /**
     * @return array<string, mixed>
     */
    private function loadContract(): array
    {
        $path = $this->contractPath();
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function runTask(string $name): void
    {
        if ($this->deployer !== null) {
            $task = $this->deployer->tasks->get($name);
            $task->run(Context::get());
            return;
        }

        self::assertArrayHasKey($name, PaymosStandaloneRuntime::$tasks);
        (PaymosStandaloneRuntime::$tasks[$name]['body'])();
    }

    private function fetchOutput(): string
    {
        if ($this->bufferedOutput !== null) {
            return $this->bufferedOutput->fetch();
        }

        $joined = implode("\n", PaymosStandaloneRuntime::$output);
        PaymosStandaloneRuntime::$output = [];

        return $joined;
    }

    /**
     * Start a real loopback PHP HTTP server for integration tests.
     *
     * @return array{url: string, log_file: string}
     */
    private function startLoopbackServer(string $routerPhpCode): array
    {
        $probeSocket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($probeSocket, 'Unable to allocate loopback port: ' . $errstr);
        $socketName = stream_socket_get_name($probeSocket, false);
        fclose($probeSocket);
        self::assertIsString($socketName);
        $colon = strrpos($socketName, ':');
        self::assertNotFalse($colon);
        $port = (int) substr($socketName, $colon + 1);

        $routerFile = tempnam(sys_get_temp_dir(), 'paymos_router_');
        $logFile = tempnam(sys_get_temp_dir(), 'paymos_log_');
        self::assertIsString($routerFile);
        self::assertIsString($logFile);

        $this->tempFiles[] = $routerFile;
        $this->tempFiles[] = $logFile;

        file_put_contents($logFile, json_encode([]));
        $fullRouter = str_replace('__LOG_FILE__', var_export($logFile, true), $routerPhpCode);
        file_put_contents($routerFile, $fullRouter);

        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerFile];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        self::assertIsResource($proc, 'Failed to start loopback PHP HTTP server.');
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->serverProc = $proc;

        $ready = false;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $eNo, $eStr, 0.2);
            if ($conn !== false) {
                fclose($conn);
                $ready = true;
                break;
            }
            usleep(25000);
        }
        self::assertTrue($ready, 'Loopback test HTTP server did not become ready in time.');

        return [
            'url' => 'http://127.0.0.1:' . $port,
            'log_file' => $logFile,
        ];
    }

    // -------------------------------------------------------------------------
    // 1. Canonical Contract Conformance Vectors (20/20 + ProblemDetails)
    // -------------------------------------------------------------------------

    public function testContractFixtureIntegritySha256(): void
    {
        $raw = file_get_contents($this->contractPath());
        self::assertIsString($raw);
        $actual = hash('sha256', str_replace("\r\n", "\n", $raw));
        self::assertSame(self::CONTRACT_SHA256, $actual);
    }

    public function testAllThreeRequestSigningConformanceVectors(): void
    {
        $vectors = $this->loadContract()['vectors'];

        // 1) POST with JSON body
        $post = $vectors['post_signing'];
        self::assertSame(
            'AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
            paymos_sign_request(
                $post['api_secret'],
                paymos_string_to_sign($post['timestamp'], $post['method'], $post['path'], $post['query'], $post['body']),
            ),
        );
        self::assertSame(
            $post['authorization'],
            paymos_authorization_header(
                $post['api_key'],
                $post['api_secret'],
                $post['timestamp'],
                $post['method'],
                $post['path'],
                $post['query'],
                $post['body'],
            ),
        );

        // 2) POST with empty body (must sign empty body hash "", NEVER sha256(""))
        $empty = $vectors['post_empty_body_signing'];
        self::assertSame(
            '3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
            paymos_sign_request(
                $empty['api_secret'],
                paymos_string_to_sign($empty['timestamp'], $empty['method'], $empty['path'], $empty['query'], $empty['body']),
            ),
        );
        self::assertSame(
            $empty['authorization'],
            paymos_authorization_header(
                $empty['api_key'],
                $empty['api_secret'],
                $empty['timestamp'],
                $empty['method'],
                $empty['path'],
                $empty['query'],
                $empty['body'],
            ),
        );

        // 3) GET with RFC 3986 sorted query parameters and repeated keys
        $get = $vectors['get_query_signing'];
        $canonicalQuery = paymos_canonical_query([
            'status' => ['paid_over', 'paid'],
            'project_id' => 'prj/a',
            'limit' => '50',
        ]);
        self::assertSame($get['query'], $canonicalQuery);
        self::assertSame('', paymos_canonical_query(['status' => []]));
        self::assertSame(
            'O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
            paymos_sign_request(
                $get['api_secret'],
                paymos_string_to_sign($get['timestamp'], $get['method'], $get['path'], $canonicalQuery, $get['body']),
            ),
        );
    }

    public function testDualV1WebhookConformanceVectorAndControlCharRejection(): void
    {
        $vector = $this->loadContract()['vectors']['webhook'];
        self::assertSame(
            '8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b',
            paymos_sign_webhook_payload($vector['secret'], $vector['raw_body'], $vector['timestamp']),
        );
        self::assertTrue(
            paymos_verify_webhook_signature(
                $vector['header'],
                $vector['raw_body'],
                $vector['secret'],
                $vector['tolerance_seconds'],
                $vector['now'],
            ),
        );
        self::assertFalse(
            paymos_verify_webhook_signature(
                $vector['header'] . "\r\n",
                $vector['raw_body'],
                $vector['secret'],
                $vector['tolerance_seconds'],
                $vector['now'],
            ),
        );
        self::assertFalse(
            paymos_verify_webhook_signature(
                "\n" . $vector['header'],
                $vector['raw_body'],
                $vector['secret'],
                $vector['tolerance_seconds'],
                $vector['now'],
            ),
        );
        self::assertFalse(
            paymos_verify_webhook_signature(
                $vector['header'],
                $vector['raw_body'] . ' ',
                $vector['secret'],
                $vector['tolerance_seconds'],
                $vector['now'],
            ),
        );
        self::assertFalse(
            paymos_verify_webhook_signature(
                $vector['header'],
                $vector['raw_body'],
                $vector['secret'],
                $vector['tolerance_seconds'],
                $vector['now'] + $vector['tolerance_seconds'] + 1,
            ),
        );
    }

    public function testAllSixteenTonWebhookConformanceVectors(): void
    {
        $fixtures = $this->loadContract()['vectors']['ton_webhooks'];
        self::assertCount(16, $fixtures['vectors']);

        foreach ($fixtures['vectors'] as $vector) {
            $event = paymos_decode_verified_webhook(
                $vector['header'],
                $vector['raw_body'],
                $fixtures['secret'],
                300,
                $fixtures['now'],
            );

            self::assertSame($vector['event_id'], $event['event_id'], $vector['name']);
            self::assertSame($vector['event_type'], $event['event_type'], $vector['name']);
            self::assertSame($vector['version'], $event['version'], $vector['name']);
            self::assertSame($fixtures['now'], $event['occurred_at'], $vector['name']);

            foreach ($vector['expect'] as $expected) {
                $cursor = $event['data'];
                foreach ($expected['path'] as $key) {
                    self::assertIsArray($cursor, $vector['name']);
                    self::assertArrayHasKey($key, $cursor, $vector['name']);
                    $cursor = $cursor[$key];
                }
                self::assertSame($expected['value'], $cursor, $vector['name']);
            }

            self::assertFalse(
                paymos_verify_webhook_signature(
                    $vector['header'],
                    $vector['raw_body'] . ' ',
                    $fixtures['secret'],
                    300,
                    $fixtures['now'],
                ),
                $vector['name'],
            );
        }
    }

    public function testProblemDetailsConformanceVectorsAndErrorsOnlyFormatting(): void
    {
        $vectors = $this->loadContract()['vectors']['problem_details'];

        $flat = paymos_parse_problem_details(json_encode($vectors['flat'], JSON_THROW_ON_ERROR), 409);
        self::assertNotNull($flat);
        self::assertSame('conflict', $flat['code']);
        self::assertSame('client_request_id', $flat['field']);

        $multi = paymos_parse_problem_details(json_encode($vectors['multi'], JSON_THROW_ON_ERROR), 400);
        self::assertNotNull($multi);
        self::assertSame('validation_failed', $multi['code']);
        self::assertNull($multi['field']);
        self::assertCount(1, $multi['errors']);
        self::assertSame('field_required', $multi['errors'][0]['code']);

        // Errors-only ProblemDetails keeps top-level code/field null while still producing redacted diagnostic text
        $errorsOnlyJson = json_encode([
            'errors' => [
                ['field' => 'project_id', 'code' => 'field_required', 'message' => 'Required for sk_test_secret99'],
            ],
        ], JSON_THROW_ON_ERROR);
        $parsedErrorsOnly = paymos_parse_problem_details($errorsOnlyJson, 400);
        self::assertNotNull($parsedErrorsOnly);
        self::assertNull($parsedErrorsOnly['code']);
        self::assertNull($parsedErrorsOnly['field']);
        $formatted = paymos_format_error_detail($errorsOnlyJson, 400);
        self::assertStringContainsString('project_id: Required for [REDACTED]', $formatted);
        self::assertStringNotContainsString('sk_test_secret99', $formatted);
    }

    // -------------------------------------------------------------------------
    // 2. Strict API Host Lock & Loopback Opt-In
    // -------------------------------------------------------------------------

    public function testApiUrlLockAndLoopbackOptIn(): void
    {
        $prod = paymos_validate_api_url('https://api.paymos.io');
        self::assertSame('https://api.paymos.io', $prod['base_url']);
        self::assertFalse($prod['is_loopback']);

        $prodPort = paymos_validate_api_url('https://api.paymos.io:443/');
        self::assertSame('https://api.paymos.io', $prodPort['base_url']);
        self::assertFalse($prodPort['is_loopback']);

        foreach (['http://127.0.0.1:8080', 'http://localhost:8080/', 'http://[::1]:8080'] as $loopUrl) {
            $loop = paymos_validate_api_url($loopUrl, true);
            self::assertTrue($loop['is_loopback']);
            self::assertSame(rtrim($loopUrl, '/'), $loop['base_url']);
        }

        $rejectedUrls = [
            ['http://127.0.0.1:8080', false],
            ['http://localhost:8080', false],
            ['http://[::1]:8080', false],
            ['http://api.paymos.io', true],
            ['https://other.paymos.io', true],
            ['https://evil.example.com', true],
            ['https://api.paymos.io.evil.example', true],
            ['https://api.paymos.io:8443', true],
            ['https://api.paymos.io/v1', true],
            ['https://user:pass@api.paymos.io', true],
            ['http://127.1:8080', true],
            ['http://0.0.0.0:8080', true],
            ['http://[::ffff:127.0.0.1]:8080', true],
            ['http://127.0.0.1:8080/extra', true],
            ['http://127.0.0.1:70000', true],
            ['http://user:pass@127.0.0.1:8080', true],
        ];

        foreach ($rejectedUrls as [$candidate, $allowLoopback]) {
            try {
                paymos_validate_api_url($candidate, $allowLoopback);
                self::fail('Expected API URL rejection for: ' . $candidate);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStrictBooleanOptionValidationRejectsTruthyNonBooleans(): void
    {
        self::assertTrue(paymos_validate_bool_option(true, 'paymos_allow_loopback_http'));
        self::assertFalse(paymos_validate_bool_option(false, 'paymos_allow_loopback_http'));

        foreach (['true', '1', 1, 0, 'false', null, []] as $bad) {
            try {
                paymos_validate_bool_option($bad, 'paymos_allow_loopback_http');
                self::fail('Expected strict boolean failure.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // -------------------------------------------------------------------------
    // 3. Strict SSRF & Self-Target Guard on paymos_webhook_url (IPv6 Global Unicast Allowlist)
    // -------------------------------------------------------------------------

    public function testWebhookUrlSsrfAndSelfTargetGuards(): void
    {
        $valid = paymos_validate_webhook_url('https://shop.example.com/webhooks/paymos');
        self::assertSame('https', $valid['scheme']);
        self::assertSame('shop.example.com', $valid['host']);
        self::assertSame(443, $valid['port']);
        self::assertFalse($valid['is_loopback']);

        $validPublicIp = paymos_validate_webhook_url('https://1.1.1.1/webhooks/paymos');
        self::assertSame('1.1.1.1', $validPublicIp['host']);

        $validLoop = paymos_validate_webhook_url('http://127.0.0.1:18080/webhooks/paymos', true);
        self::assertTrue($validLoop['is_loopback']);

        $validLoopV6 = paymos_validate_webhook_url('http://[::1]:18080/webhooks/paymos', true);
        self::assertTrue($validLoopV6['is_loopback']);

        $tooLongHost = str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.example.com';
        self::assertGreaterThan(253, strlen($tooLongHost));

        $rejected = [
            ['https://paymos.io/docs/webhooks', true],
            ['https://api.paymos.io/v1/invoices', true],
            ['https://checkout.paymos.io/invoice/inv_1', true],
            ['https://paymos.io./docs/webhooks', true],
            ['https://169.254.169.254/latest/meta-data/', true],
            ['https://[::ffff:169.254.169.254]/latest/meta-data/', true],
            ['https://[::ffff:0:169.254.169.254]/latest/meta-data/', true],
            ['https://[::ffff:127.0.0.1]/hook', true],
            ['https://[fe80::1]/hook', true],
            ['https://[fe00::1]/hook', true],
            ['https://[fc00::1]/hook', true],
            ['https://[5f00::1]/hook', true],
            ['https://[64:ff9b::169.254.169.254]/hook', true],
            ['https://[2001:2::1]/hook', true],
            ['https://[2001:10::1]/hook', true],
            ['https://[2001:20::1]/hook', true],
            ['https://[2001:db8::1]/hook', true],
            ['https://[2002:0101:0101::1]/hook', true],
            ['https://[3fff::1]/hook', true],
            ['https://[::1]/hook', false],
            ['http://127.0.0.1:8080/hook', false],
            ['http://localhost:8080/hook', false],
            ['https://10.0.0.1/hook', true],
            ['https://172.16.0.1/hook', true],
            ['https://192.168.1.10/hook', true],
            ['https://192.88.99.1/hook', true],
            ['https://100.64.0.1/hook', true],
            ['https://0.0.0.0/hook', true],
            ['https://0x7f000001/hook', true],
            ['https://2130706433/hook', true],
            ['https://127.1/hook', true],
            ['https://0177.0.0.1/hook', true],
            ['https://08.0.0.1/hook', true],
            ['https://shop.12345/hook', true],
            ['https://' . $tooLongHost . '/hook', true],
            ["https://shop.example.com/hook/\xc3\xa9", true],
            ['http://shop.example.com/webhooks/paymos', true],
            ['https://user:pass@shop.example.com/webhooks/paymos', true],
            ['https://shop.example.com/webhooks/paymos#frag', true],
            ['https://service.local/hook', true],
            ['https://metadata.internal/hook', true],
            ['https://sub.localhost/hook', true],
            ['https://intranet/hook', true],
        ];

        foreach ($rejected as [$url, $allowLoop]) {
            try {
                paymos_validate_webhook_url($url, $allowLoop);
                self::fail('Expected webhook SSRF rejection for: ' . $url);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        // Strict IPv6 allowlist (2000::/3 minus special ranges) + IPv4 192.88.99.0/24
        foreach ([
            '169.254.169.254',
            '192.88.99.1',
            '::ffff:169.254.169.254',
            '::ffff:0:169.254.169.254',
            '0:0:0:0:0:ffff:a9fe:a9fe',
            '5f00::1',
            'fe00::1',
            '2001::1',
            '2001:2::1',
            '2001:10::1',
            '2001:20::1',
            '2001:db8::1',
            '2002:0101:0101::1',
            '3fff::1',
            '3fff:0fff::1',
        ] as $blockedIp) {
            self::assertTrue(paymos_is_blocked_ip($blockedIp), 'Must block IP: ' . $blockedIp);
        }

        self::assertFalse(paymos_is_blocked_ip('93.184.216.34'));
        self::assertFalse(paymos_is_blocked_ip('2606:2800:220:1:248:1893:25c8:1946'));
        self::assertFalse(paymos_is_blocked_ip('3fff:1000::1'));
    }

    // -------------------------------------------------------------------------
    // 4. Strict Key, Secret, Project ID, and Timeout Validation
    // -------------------------------------------------------------------------

    public function testCredentialAndOptionValidation(): void
    {
        $live = paymos_validate_credentials('pk_live_' . 'demo1234', 'sk_live_' . 'demo5678');
        self::assertSame('live', $live['environment']);

        $test = paymos_validate_credentials('pk_test_' . 'demo1234', 'sk_test_' . 'demo5678');
        self::assertSame('test', $test['environment']);

        $invalidPairs = [
            ['rk_live_' . 'demo1234', 'sk_live_' . 'demo5678'],
            ['rk_test_' . 'demo1234', 'sk_test_' . 'demo5678'],
            ['wgt_' . 'demo1234', 'sk_test_' . 'demo5678'],
            ['rs_live_' . 'demo1234', 'sk_live_' . 'demo5678'],
            ['pk_live_' . 'demo1234', 'rs_live_' . 'demo5678'],
            ['pk_test_' . 'demo1234', 'rs_test_' . 'demo5678'],
            ['pk_live_' . 'demo1234', 'sk_test_' . 'demo5678'],
            ['pk_test_' . 'demo1234', 'sk_live_' . 'demo5678'],
            ['pk_test_' . 'bad:colon', 'sk_test_' . 'demo5678'],
            ['pk_test_' . 'bad space', 'sk_test_' . 'demo5678'],
            ['', 'sk_test_' . 'demo5678'],
            ['pk_test_' . 'demo1234', ''],
        ];

        foreach ($invalidPairs as [$k, $s]) {
            try {
                paymos_validate_credentials($k, $s);
                self::fail('Expected invalid credentials rejection.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame('prj_store_01', paymos_validate_project_id('prj_store_01'));
        foreach (['', 'proj_123', 'prj_', 'prj_bad/path', 'prj_bad space'] as $badProject) {
            try {
                paymos_validate_project_id($badProject);
                self::fail('Expected invalid project_id rejection: ' . $badProject);
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame('whsec_' . 'demo', paymos_validate_webhook_secret('whsec_' . 'demo'));
        foreach (['', 'sk_test_' . 'demo', 'rs_test_' . 'demo', 'whsec_bad space'] as $badWhSecret) {
            try {
                paymos_validate_webhook_secret($badWhSecret);
                self::fail('Expected invalid webhook secret rejection.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(10, paymos_validate_timeout(10));
        foreach ([0, -1, 121, '10', true, 10.5] as $badTimeout) {
            try {
                paymos_validate_timeout($badTimeout);
                self::fail('Expected invalid timeout rejection.');
            } catch (ConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // -------------------------------------------------------------------------
    // 5. Hostile O(N) Secret & ANSI Redactor (CRITICAL-1, CRITICAL-2, MEDIUM-1)
    // -------------------------------------------------------------------------

    public function testCritical1NonDestructiveAnsiEscapeRedactionPocsAndZeroFalsePositives(): void
    {
        $realSecret = 'sk_test_' . 'REAL99';

        // All 12 CRITICAL-1 hostile ANSI/C1 smuggling PoCs must redact with zero leaked secret tails
        $pocs = [
            ["\x1b[0sk_test_REAL99", [$realSecret], 'REAL99'],
            ["\x1b[0sk_test_REAL99", [], 'REAL99'],
            ["\x1b[1s\x1b[k_test_REAL99", [], 'REAL99'],
            ["\x1b[s\x1b[k\x1b[K_test_SECRET99", [], 'SECRET99'],
            ["\x1b[s\x1b[k\x1b[H_test_SECRET99", [], 'SECRET99'],
            ["\x1b[B\x1b[e\x1b[Karer REALTOKEN99", [], 'REALTOKEN99'],
            ["v1=012345678\x1b[0123456789a\x1b[Kbcdef", [], '012345678'],
            ["\x1b[sk_test_REAL99", [], 'REAL99'],
            ["pk_\x1b[live_REAL99", [], 'REAL99'],
            ["\x1bsk_test_REAL99", [], 'REAL99'],
            ["\x1b(sk_test_REAL99", [], 'REAL99'],
            ["\xc2\x9b0sk_test_REAL99", [], 'REAL99'],
            ["sk_\x9b31mtest_REAL99", [], 'REAL99'],
        ];

        foreach ($pocs as [$input, $secrets, $forbiddenFragment]) {
            $out = paymos_redact_secrets($input, $secrets);
            self::assertStringNotContainsString("\x1b", $out);
            self::assertStringNotContainsString("\xc2\x9b", $out);
            self::assertStringNotContainsString("\x9b", $out);
            self::assertStringNotContainsString($forbiddenFragment, $out, 'Leaked fragment on input: ' . bin2hex($input));
            self::assertStringContainsString('[REDACTED]', $out, 'Expected redaction on input: ' . bin2hex($input));
        }

        // Strict zero false-positive assertions
        self::assertSame('[REDACTED] done', paymos_redact_secrets("\x1b[31msk_test_SECRET99\x1b[0m done"));
        self::assertSame('Hello World', paymos_redact_secrets("\x1b[31mHello World\x1b[0m"));
        self::assertSame('v1=0123456789abcde', paymos_redact_secrets("v1=0123456789abcde\x1b[0m"));
        self::assertSame('WWW-Authenticate: Basic realm="Paymos"', paymos_redact_secrets('WWW-Authenticate: Basic realm="Paymos"'));
    }

    public function testRound2OptionalCsiShiftOrNfaQuotedAuthJsonV1WindowSeamsAndChallengeParam(): void
    {
        $sigHex = '8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';

        // R2-1: Optional-CSI Shift-Or bitmask NFA PoCs (7-bit ESC and C1 \xc2\x9b)
        $r2NfaPocs = [
            ["HMAC-SH\x1b[A\x1b[B256 mykey:SIG123456", 'SIG123456'],
            ["\x1b[S\x1b[K\x1b[m_test_SECRET99", 'SECRET99'],
            ["\x1b[S\x1b[K\x1b[0m_test_SECRET99", 'SECRET99'],
            ["\x1b[P\x1b[K\x1b[0m_live_SECRET99", 'SECRET99'],
            ["\x1b[W\x1b[H\x1b[msec_REAL99", 'REAL99'],
            ["\x1b[s\x1b[k\x1b[A_test_SECRET99", 'SECRET99'],
            ["\x1b[s\x1b[k\x1b[C_test_SECRET99", 'SECRET99'],
            ["\x1b[s\x1b[k\x1b[D_test_SECRET99", 'SECRET99'],
            ["\x1b[B\x1b[e\x1b[C\x1b[a\x1b[Drer REALTOKEN99", 'REALTOKEN99'],
            ["\x1b[t\x1b[o\x1b[k\x1b[e\x1b[n\x1b[A REALTOKEN99", 'REALTOKEN99'],
            ["HMAC-SH\xc2\x9bA\xc2\x9bB256 mykey:SIG123456", 'SIG123456'],
            ["\xc2\x9bS\xc2\x9bK\xc2\x9b0m_test_SECRET99", 'SECRET99'],
            ["\xc2\x9bt\xc2\x9bo\xc2\x9bk\xc2\x9be\xc2\x9bn\xc2\x9bA REALTOKEN99", 'REALTOKEN99'],
        ];

        foreach ($r2NfaPocs as [$input, $forbidden]) {
            $out = paymos_redact_secrets($input);
            self::assertStringNotContainsString("\x1b", $out);
            self::assertStringNotContainsString("\xc2\x9b", $out);
            self::assertStringNotContainsString($forbidden, $out, 'R2-1 NFA leaked on: ' . bin2hex($input));
            self::assertStringContainsString('[REDACTED]', $out, 'R2-1 NFA missed redaction on: ' . bin2hex($input));
        }

        // R2-2: Quoted auth with \u0022 / \x22 and empty quotes Bearer "" REALTOKEN99
        foreach ([
            ['Bearer "REAL\u0022TOKEN99"', 'TOKEN99'],
            ['Bearer "REAL\x22TOKEN99"', 'TOKEN99'],
            ['Bearer "" REALTOKEN99', 'REALTOKEN99'],
            ["Bearer '' REALTOKEN99", 'REALTOKEN99'],
        ] as [$input, $forbidden]) {
            $out = paymos_redact_secrets($input);
            self::assertStringNotContainsString($forbidden, $out, 'R2-2 leaked on: ' . $input);
            self::assertStringContainsString('[REDACTED]', $out, 'R2-2 missed redaction on: ' . $input);
        }

        // R2-3: JSON-keyed v1 / X-Webhook-Signature and spaced v1 = <hex>
        foreach ([
            ['{"v1":"' . $sigHex . '"}', $sigHex],
            ['{"v1": "' . $sigHex . '"}', $sigHex],
            ['{"X-Webhook-Signature":"custom_sig_val99"}', 'custom_sig_val99'],
            ['v1 = ' . $sigHex, $sigHex],
            ['v1= "   0123456789abcdef"', '0123456789abcdef'],
        ] as [$input, $forbidden]) {
            $out = paymos_redact_secrets($input);
            self::assertStringNotContainsString($forbidden, $out, 'R2-3 leaked on: ' . $input);
            self::assertStringContainsString('[REDACTED]', $out, 'R2-3 missed redaction on: ' . $input);
        }
        self::assertSame('{"v1":"short"}', paymos_redact_secrets('{"v1":"short"}'));
        self::assertSame('v1=0123456789abcde', paymos_redact_secrets('v1=0123456789abcde'));

        // R2-4: Eliminate all 64 KiB window seam leaks
        $seamCases = [
            [str_repeat('A', 63480) . ' Bearer' . str_repeat(' ', 2100) . 'REALTOKEN99', 'REALTOKEN99'],
            [str_repeat('A', 64000) . ' sk_test_' . str_repeat('B', 3000), str_repeat('B', 100)],
            [str_repeat('A', 64000) . ' sk_' . str_repeat("\x1b[K", 800) . 'test_SEAM99', 'SEAM99'],
            [str_repeat(' ', 63480) . 'sk_' . str_repeat('\\', 2100) . 'x74est_SEAM99', 'SEAM99'],
            [str_repeat(' ', 63480) . 'Bearer' . str_repeat(' ', 2100) . '%52EALTOKEN99', 'EALTOKEN99'],
        ];
        foreach ($seamCases as [$input, $forbidden]) {
            $out = paymos_redact_secrets($input);
            self::assertStringNotContainsString($forbidden, $out, 'R2-4 seam leak detected');
            self::assertStringContainsString('[REDACTED]', $out, 'R2-4 seam missed redaction');
        }

        // R2-5: Unquoted Authorization: Basic realm=SECRETTOKEN99 must redact; quoted WWW-Authenticate stays untouched
        $basicUnquoted = paymos_redact_secrets('Authorization: Basic realm=SECRETTOKEN99');
        self::assertStringNotContainsString('SECRETTOKEN99', $basicUnquoted);
        self::assertStringContainsString('[REDACTED]', $basicUnquoted);
        self::assertSame('WWW-Authenticate: Basic realm="Paymos"', paymos_redact_secrets('WWW-Authenticate: Basic realm="Paymos"'));
    }

    public function testCritical2AuthSeparatorsQuotesRepeatedSchemesV1AndSpecialChars(): void
    {
        $sigHex = '8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';

        $cases = [
            ['Bearer=REALTOKEN99', 'REALTOKEN99'],
            ['Bearer+REALTOKEN99', 'REALTOKEN99'],
            ['Bearer:REALTOKEN99', 'REALTOKEN99'],
            ['Token=REALTOKEN99', 'REALTOKEN99'],
            ['Basic=dXNlcjpwYXNz', 'dXNlcjpwYXNz'],
            ['Bearer%3DREALTOKEN99', 'REALTOKEN99'],
            ['Bearer "REALTOKEN99"', 'REALTOKEN99'],
            ['Bearer \"REALTOKEN99\"', 'REALTOKEN99'],
            ['Bearer=\"REALTOKEN99\"', 'REALTOKEN99'],
            ['Bearer:realm=REALTOKEN99', 'REALTOKEN99'],
            ["Be\x1b[31marerBearer REALTOKEN99", 'REALTOKEN99'],
            ['Bearer "Bearer" REALTOKEN99', 'REALTOKEN99'],
            ['Bearer Bearer REALTOKEN99', 'REALTOKEN99'],
            ['HMAC-SHA256=pk_test_abc:SIG12345XYZ', 'SIG12345XYZ'],
            ['HMAC-SHA256 pk_test_abc:SIG$12345XYZ', 'SIG$12345XYZ'],
            ['sk_test_abc$def!99', 'abc$def!99'],
            ['v1==' . $sigHex, $sigHex],
            ['v1="' . $sigHex . '"', $sigHex],
            ['v1:\"' . $sigHex . '\"', $sigHex],
            ['v1:' . $sigHex, $sigHex],
            ['prefix%0ask_test_CTRL99', 'CTRL99'],
            ['prefix\\x0ask_test_CTRL99', 'CTRL99'],
            ['prefix\\u000ask_test_CTRL99', 'CTRL99'],
            ['prefix\\nsk_test_CTRL99', 'CTRL99'],
        ];

        foreach ($cases as [$input, $forbidden]) {
            $out = paymos_redact_secrets($input);
            self::assertStringNotContainsString($forbidden, $out, 'Leaked token on: ' . $input);
            self::assertStringContainsString('[REDACTED]', $out, 'Missing [REDACTED] on: ' . $input);
        }

        // Masked public keys must stay unredacted while secrets return ****
        self::assertSame('key pk_test_****cdef ok', paymos_redact_secrets('key pk_test_****cdef ok'));
        self::assertSame('key (pk_live_****99ab)', paymos_redact_secrets('key (pk_live_****99ab)'));
        self::assertSame('****', paymos_mask_key('supersecret1234'));
        self::assertSame('****', paymos_mask_key('sk_live_' . 'demo1234'));
        self::assertSame('****', paymos_mask_key('sk_test_' . 'demo1234'));
        self::assertSame('****', paymos_mask_key('whsec_' . 'demo1234'));
        self::assertSame('pk_test_****', paymos_mask_key('pk_test_short'));
        self::assertSame('pk_test_****cdef', paymos_mask_key('pk_test_1234567890abcdef'));
    }

    public function testRedactorLinearTimingAndBoundedMemoryOnAdversarialInputs(): void
    {
        // 1) Adversarial repeated ANSI-split Bearer + trailing spaces
        $bearerAdversarial = str_repeat("\x1b[B\x1b[e\x1b[a\x1b[r\x1b[e\x1b[r", 800) . str_repeat(' ', 3200);
        $t0 = microtime(true);
        $outBearer = paymos_redact_secrets($bearerAdversarial);
        $elapsedBearer = microtime(true) - $t0;
        self::assertStringNotContainsString("\x1b", $outBearer);
        self::assertLessThan(0.5, $elapsedBearer, sprintf('Adversarial Bearer took %.4fs', $elapsedBearer));

        // 2) 64,000 backslashes followed by n
        $bsAdversarial = str_repeat('\\', 64000) . 'n';
        $t1 = microtime(true);
        $outBs = paymos_redact_secrets($bsAdversarial);
        $elapsedBs = microtime(true) - $t1;
        self::assertSame(64001, strlen($outBs));
        self::assertLessThan(0.5, $elapsedBs, sprintf('64k backslashes took %.4fs', $elapsedBs));

        // 3) 26 KB and 100 KB mixed hostile inputs
        $unit = "\x1b[31m\x1b[\x1b]0;x\x07Bearer secret_tok v1=0123456789abcdef0123456789abcdef %25 \\\\ ";
        $payload26k = str_repeat($unit, (int) ceil(26624 / strlen($unit)));
        $payload100k = str_repeat($unit, (int) ceil(102400 / strlen($unit)));

        $t2 = microtime(true);
        $out26k = paymos_redact_secrets($payload26k, ['sk_test_' . 'timing']);
        $elapsed26k = microtime(true) - $t2;

        $t3 = microtime(true);
        $out100k = paymos_redact_secrets($payload100k, ['sk_test_' . 'timing']);
        $elapsed100k = microtime(true) - $t3;

        self::assertStringNotContainsString("\x1b", $out26k);
        self::assertStringNotContainsString("\x1b", $out100k);
        self::assertStringNotContainsString('secret_tok', $out100k);
        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $out100k);
        self::assertLessThan(0.5, $elapsed26k, sprintf('26 KB redaction took %.4fs', $elapsed26k));
        self::assertLessThan(1.0, $elapsed100k, sprintf('100 KB redaction took %.4fs', $elapsed100k));

        // 4) MEDIUM-1 memory check: 1 MiB input with trailing %20 must stay well under 12 MiB peak RAM delta
        $hugePayload = str_repeat('A', 1048570) . '%20';
        gc_collect_cycles();
        $memBefore = memory_get_usage(false);
        memory_reset_peak_usage();
        $outHuge = paymos_redact_secrets($hugePayload);
        $peakDelta = memory_get_peak_usage(false) - $memBefore;
        self::assertSame($hugePayload, $outHuge);
        self::assertLessThan(12 * 1024 * 1024, $peakDelta, sprintf('1 MiB redaction peak delta was %.2f MiB', $peakDelta / 1048576));
    }

    // -------------------------------------------------------------------------
    // 6. Live Loopback Integration Tests Executing Real Deployer Tasks
    // -------------------------------------------------------------------------

    public function testCheckApiAndCheckProjectTasksAgainstLiveLoopbackServer(): void
    {
        $apiKey = 'pk_test_' . 'deploycheck99';
        $apiSecret = 'sk_test_' . 'secretcheck88';

        $router = <<<'PHP'
<?php
$logFile = __LOG_FILE__;
$entries = json_decode((string) file_get_contents($logFile), true) ?: [];
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $name = strtolower(str_replace('_', '-', substr($k, 5)));
        $headers[$name] = (string) $v;
    }
}
$entries[] = ['method' => $method, 'uri' => $uri, 'headers' => $headers];
file_put_contents($logFile, json_encode($entries));

$auth = $headers['authorization'] ?? '';
$ts = $headers['x-request-timestamp'] ?? '';
$parsed = parse_url($uri);
$path = (string) ($parsed['path'] ?? '/');
$query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
$expectedSig = base64_encode(hash_hmac('sha256', $ts . "\n" . $method . "\n" . $path . "\n" . $query . "\n", 'sk_test_' . 'secretcheck88', true));
$expectedAuth = 'HMAC-SHA256 ' . 'pk_test_' . 'deploycheck99:' . $expectedSig;

header('Content-Type: application/json');
if (!hash_equals($expectedAuth, $auth)) {
    // Deliberately echo bare Base64 signature without HMAC-SHA256 prefix (tests MEDIUM-3!)
    $bareSig = str_contains($auth, ':') ? substr($auth, (int) strpos($auth, ':') + 1) : '';
    http_response_code(401);
    echo json_encode([
        'type' => 'https://paymos.io/docs/errors/codes#authentication_failed',
        'title' => 'Unauthorized',
        'status' => 401,
        'detail' => "\x1b[31mRejected key " . 'pk_test_' . 'deploycheck99' . ' sig=' . $bareSig . "\x1b[0m",
        'code' => 'authentication_failed',
    ]);
    exit;
}

http_response_code(200);
echo json_encode(['items' => [], 'next_cursor' => null]);
PHP;

        $server = $this->startLoopbackServer($router);

        set('paymos_api_key', $apiKey);
        set('paymos_api_secret', $apiSecret);
        set('paymos_api_url', $server['url']);
        set('paymos_allow_loopback_http', true);
        set('paymos_timeout', 5);

        $this->runTask('paymos:check-api');
        $outApi = $this->fetchOutput();
        self::assertStringContainsString('Paymos API check passed', $outApi);
        self::assertStringContainsString('pk_test_****ck99', $outApi);
        self::assertStringNotContainsString($apiKey, $outApi);
        self::assertStringNotContainsString($apiSecret, $outApi);

        set('paymos_project_id', 'prj_demo_42');
        $this->runTask('paymos:check-project');
        $outProject = $this->fetchOutput();
        self::assertStringContainsString('prj_demo_42', $outProject);
        self::assertStringNotContainsString($apiKey, $outProject);
        self::assertStringNotContainsString($apiSecret, $outProject);

        $entries = json_decode((string) file_get_contents($server['log_file']), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(2, $entries);
        self::assertSame('/v1/invoices?limit=1', $entries[0]['uri']);
        self::assertMatchesRegularExpression('/^paymos-deployer\/\d+\.\d+\.\d+$/', $entries[0]['headers']['user-agent']);
        self::assertSame('/v1/invoices?limit=1&project_id=prj_demo_42', $entries[1]['uri']);

        // Wrong secret triggers 401 RFC 9457 ProblemDetails with bare Base64 signature + ANSI redacted
        set('paymos_api_secret', 'sk_test_' . 'wrongsecret');
        try {
            $this->runTask('paymos:check-api');
            self::fail('Expected 401 Exception from paymos:check-api.');
        } catch (Exception $e) {
            self::assertStringContainsString('HTTP 401', $e->getMessage());
            self::assertStringContainsString('authentication_failed', $e->getMessage());
            self::assertStringContainsString('sig=[REDACTED]', $e->getMessage());
            self::assertStringNotContainsString($apiKey, $e->getMessage());
            self::assertStringNotContainsString($apiSecret, $e->getMessage());
            self::assertStringNotContainsString('wrongsecret', $e->getMessage());
            self::assertStringNotContainsString("\x1b", $e->getMessage());
        }
    }

    public function testHttpTransportBlocksRedirectsOversizedBodyHeaderFloodAndSetsEmptyPostContentLength(): void
    {
        $router = <<<'PHP'
<?php
$logFile = __LOG_FILE__;
$entries = json_decode((string) file_get_contents($logFile), true) ?: [];
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$entries[] = [
    'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    'uri' => $uri,
    'content_length' => $_SERVER['CONTENT_LENGTH'] ?? ($_SERVER['HTTP_CONTENT_LENGTH'] ?? null),
];
file_put_contents($logFile, json_encode($entries));

if (str_contains($uri, 'project_id=prj_oversized')) {
    http_response_code(200);
    header('Content-Type: application/json');
    echo '{"data":"' . str_repeat('A', 1200000) . '"}';
    exit;
}

if (str_contains($uri, 'project_id=prj_hdrflood')) {
    http_response_code(200);
    for ($i = 0; $i < 300; $i++) {
        header('X-Flood-' . $i . ': ' . str_repeat('B', 64), false);
    }
    echo '{"items":[]}';
    exit;
}

if ($uri === '/empty-post') {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['cl' => $_SERVER['CONTENT_LENGTH'] ?? ($_SERVER['HTTP_CONTENT_LENGTH'] ?? null)]);
    exit;
}

http_response_code(302);
header('Location: http://127.0.0.1/redirected');
echo 'redirecting';
PHP;

        $server = $this->startLoopbackServer($router);

        set('paymos_api_key', 'pk_test_' . 'redir1234');
        set('paymos_api_secret', 'sk_test_' . 'redir5678');
        set('paymos_api_url', $server['url']);
        set('paymos_allow_loopback_http', true);
        set('paymos_timeout', 5);

        try {
            $this->runTask('paymos:check-api');
            self::fail('Expected 302 redirect failure.');
        } catch (Exception $e) {
            self::assertStringContainsString('HTTP 302 redirect', $e->getMessage());
        }

        $entries = json_decode((string) file_get_contents($server['log_file']), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(1, $entries, 'Redirect must NEVER be followed.');

        set('paymos_project_id', 'prj_oversized');
        try {
            $this->runTask('paymos:check-project');
            self::fail('Expected > 1 MiB response failure.');
        } catch (Exception $e) {
            self::assertStringContainsString('1 MiB safety limit', $e->getMessage());
        }

        set('paymos_project_id', 'prj_hdrflood');
        try {
            $this->runTask('paymos:check-project');
            self::fail('Expected header flood failure.');
        } catch (Exception $e) {
            self::assertStringContainsString('64 KiB / 256-header safety limit', $e->getMessage());
        }

        // Empty-body POST sets Content-Length: 0 cleanly
        $postResp = paymos_http_request('POST', $server['url'] . '/empty-post', ['Accept: application/json'], '', 5, true);
        self::assertSame(200, $postResp['status']);
        $decodedPost = json_decode($postResp['body'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('0', (string) $decodedPost['cl']);
    }

    public function testVerifyWebhookUnsignedRejectionSignedProbeAndMisconfigurationCatch(): void
    {
        $webhookSecret = 'whsec_' . 'deployprobe42';

        $router = <<<'PHP'
<?php
$logFile = __LOG_FILE__;
$entries = json_decode((string) file_get_contents($logFile), true) ?: [];
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawBody = (string) file_get_contents('php://input');
$sigHeader = (string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
$entries[] = ['uri' => $uri, 'sig' => $sigHeader, 'body' => $rawBody];
file_put_contents($logFile, json_encode($entries));

if ($uri === '/webhook-insecure') {
    http_response_code(200);
    echo '{"ok":true}';
    exit;
}

if ($uri === '/webhook-redirect') {
    http_response_code(307);
    header('Location: http://127.0.0.1/other');
    exit;
}

if ($uri === '/webhook-oversized') {
    http_response_code(401);
    echo str_repeat('X', 1200000);
    exit;
}

// Strict merchant webhook handler checking X-Webhook-Signature
$secret = 'whsec_' . 'deployprobe42';
$ts = null;
$v1 = null;
foreach (explode(',', $sigHeader) as $part) {
    $kv = explode('=', trim($part), 2);
    if (count($kv) === 2 && $kv[0] === 't') {
        $ts = $kv[1];
    } elseif (count($kv) === 2 && $kv[0] === 'v1') {
        $v1 = $kv[1];
    }
}
$expected = $ts !== null ? hash_hmac('sha256', $ts . '.' . $rawBody, $secret) : '';
if ($ts !== null && $v1 !== null && hash_equals($expected, $v1)) {
    http_response_code(200);
    echo '{"received":true}';
    exit;
}

http_response_code(401);
header('Content-Type: application/problem+json');
echo json_encode([
    'type' => 'https://paymos.io/docs/errors/codes#invalid_signature',
    'title' => 'Unauthorized',
    'status' => 401,
    'detail' => 'Invalid webhook signature.',
    'code' => 'invalid_signature',
]);
PHP;

        $server = $this->startLoopbackServer($router);

        set('paymos_allow_loopback_http', true);
        set('paymos_timeout', 5);

        // 1) Unsigned rejection pass + signed probe pass
        set('paymos_webhook_url', $server['url'] . '/webhook-strict');
        set('paymos_webhook_secret', $webhookSecret);
        set('paymos_webhook_verify_unsigned', true);
        set('paymos_webhook_send_signed_probe', true);

        $this->runTask('paymos:verify-webhook');
        $out = $this->fetchOutput();
        self::assertStringContainsString('invalid-signature probe rejected as expected (HTTP 401)', $out);
        self::assertStringContainsString('signed probe succeeded (HTTP 200)', $out);
        self::assertStringNotContainsString($webhookSecret, $out);

        // Verify the synthetic probe payload structure
        $entries = json_decode((string) file_get_contents($server['log_file']), true, 32, JSON_THROW_ON_ERROR);
        self::assertCount(2, $entries);
        $decodedBody = json_decode($entries[0]['body'], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('invoice.created', $decodedBody['event_type']);
        self::assertTrue($decodedBody['data']['is_test']);
        self::assertSame('inv_deploy_probe', $decodedBody['data']['invoice_id']);
        self::assertSame('1.00', $decodedBody['data']['amount']);
        self::assertSame('USD', $decodedBody['data']['currency']);

        // 2) Misconfigured endpoint accepting invalid signature with 200 MUST fail
        set('paymos_webhook_url', $server['url'] . '/webhook-insecure');
        set('paymos_webhook_send_signed_probe', false);
        try {
            $this->runTask('paymos:verify-webhook');
            self::fail('Expected failure when endpoint accepts invalid signature with HTTP 200.');
        } catch (Exception $e) {
            self::assertStringContainsString('accepted an invalid X-Webhook-Signature with HTTP 200', $e->getMessage());
        }

        // 3) Redirect blocked
        set('paymos_webhook_url', $server['url'] . '/webhook-redirect');
        try {
            $this->runTask('paymos:verify-webhook');
            self::fail('Expected redirect rejection.');
        } catch (Exception $e) {
            self::assertStringContainsString('HTTP 307 redirect', $e->getMessage());
        }

        // 4) Oversized > 1 MiB response blocked
        set('paymos_webhook_url', $server['url'] . '/webhook-oversized');
        try {
            $this->runTask('paymos:verify-webhook');
            self::fail('Expected > 1 MiB response failure.');
        } catch (Exception $e) {
            self::assertStringContainsString('1 MiB safety limit', $e->getMessage());
        }
    }
}
