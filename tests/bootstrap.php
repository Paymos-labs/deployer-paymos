<?php

declare(strict_types=1);

namespace {
    $autoloaders = [
        __DIR__ . '/../vendor/autoload.php',
        __DIR__ . '/../../vendor/autoload.php',
        __DIR__ . '/../../../autoload.php',
    ];

    foreach ($autoloaders as $autoloader) {
        if (is_file($autoloader)) {
            require_once $autoloader;
            break;
        }
    }
}

namespace Deployer\Exception {
    if (!class_exists(Exception::class)) {
        class Exception extends \Exception {}
    }

    if (!class_exists(ConfigurationException::class)) {
        class ConfigurationException extends Exception {}
    }
}

namespace Deployer {
    if (!class_exists(Deployer::class)) {
        /**
         * Minimal standalone test runtime shim used only when running tests outside deployphp/deployer.
         * When running inside deployphp/deployer, the real Deployer\Deployer runtime is used directly.
         */
        final class PaymosStandaloneRuntime
        {
            /** @var array<string, mixed> */
            public static array $config = [];

            /** @var array<string, array{desc: string, body: callable, once: bool}> */
            public static array $tasks = [];

            /** @var list<string> */
            public static array $output = [];

            public static string $pendingDesc = '';

            public static function reset(): void
            {
                self::$config = [];
                self::$tasks = [];
                self::$output = [];
                self::$pendingDesc = '';
            }
        }

        final class PaymosStandaloneTaskHandle
        {
            public function __construct(private readonly string $name) {}

            public function once(): self
            {
                if (isset(PaymosStandaloneRuntime::$tasks[$this->name])) {
                    PaymosStandaloneRuntime::$tasks[$this->name]['once'] = true;
                }
                return $this;
            }

            public function hidden(): self
            {
                return $this;
            }
        }

        if (!function_exists('Deployer\set')) {
            function set(string $name, mixed $value): void
            {
                PaymosStandaloneRuntime::$config[$name] = $value;
            }
        }

        if (!function_exists('Deployer\get')) {
            function get(string $name, mixed $default = null): mixed
            {
                if (!array_key_exists($name, PaymosStandaloneRuntime::$config)) {
                    return $default;
                }
                $value = PaymosStandaloneRuntime::$config[$name];
                if ($value instanceof \Closure) {
                    return $value();
                }
                return $value;
            }
        }

        if (!function_exists('Deployer\desc')) {
            function desc(?string $title = null): ?string
            {
                if ($title !== null) {
                    PaymosStandaloneRuntime::$pendingDesc = $title;
                }
                return PaymosStandaloneRuntime::$pendingDesc;
            }
        }

        if (!function_exists('Deployer\task')) {
            function task(string $name, callable|array|null $body = null): PaymosStandaloneTaskHandle
            {
                if (is_callable($body)) {
                    PaymosStandaloneRuntime::$tasks[$name] = [
                        'desc' => PaymosStandaloneRuntime::$pendingDesc,
                        'body' => $body,
                        'once' => false,
                    ];
                    PaymosStandaloneRuntime::$pendingDesc = '';
                }
                return new PaymosStandaloneTaskHandle($name);
            }
        }

        if (!function_exists('Deployer\writeln')) {
            function writeln(string $message, int $options = 0): void
            {
                PaymosStandaloneRuntime::$output[] = $message;
            }
        }
    }
}
