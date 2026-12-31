<?php

namespace Litepie\Install\Helpers;

use Exception;
use Illuminate\Http\Request;
use InvalidArgumentException;

class EnvironmentManager
{
    public const REDACTED_PLACEHOLDER = '********';

    /**
     * Keys that must never be modified via the web installer.
     *
     * @var array<int, string>
     */
    private const DEFAULT_PROTECTED_KEYS = [
        'APP_KEY',
        'INSTALLER_ENABLED',
        'INSTALLER_TOKEN',
        'INSTALLER_CLASSIC_ENABLED',
        'UPDATER_ENABLED',
    ];

    /**
     * Regex matching environment variable names whose values contain secrets.
     */
    private const SENSITIVE_KEY_PATTERN = '/(?:^|_)(?:KEY|SECRET|PASSWORD|PASS|PRIVATE)(?:$|_)|TOKEN/i';

    /**
     * @var string
     */
    private $envPath;

    /**
     * @var string
     */
    private $envExamplePath;

    /**
     * Optional config override for testing or custom initialization.
     *
     * @var array|null
     */
    private $configOverride;

    /**
     * Set the .env and .env.example paths.
     *
     * @param string|null $envPath
     * @param string|null $envExamplePath
     * @param array|null  $configOverride
     */
    public function __construct(?string $envPath = null, ?string $envExamplePath = null, ?array $configOverride = null)
    {
        $this->envPath = $envPath ?? base_path('.env');
        $this->envExamplePath = $envExamplePath ?? base_path('.env.example');
        $this->configOverride = $configOverride;
    }

    /**
     * Get the content of the .env file.
     *
     * @return string
     */
    public function getEnvContent()
    {
        if (!file_exists($this->envPath)) {
            if (file_exists($this->envExamplePath)) {
                copy($this->envExamplePath, $this->envPath);
            } else {
                touch($this->envPath);
            }
        }

        return (string) file_get_contents($this->envPath);
    }

    /**
     * Get the .env content with sensitive values redacted for safe display.
     *
     * @return string
     */
    public function getSanitizedEnvContent(): string
    {
        $content = $this->getEnvContent();
        $lines = preg_split("/\r\n|\n|\r/", $content);

        if ($lines === false) {
            return '';
        }

        $sanitized = [];

        foreach ($lines as $line) {
            if (preg_match('/^(\s*(?:export\s+)?)([A-Z][A-Z0-9_]*)(\s*=\s*)(.*)$/', $line, $matches)) {
                $prefix = $matches[1];
                $key = $matches[2];
                $equals = $matches[3];
                $rawValue = trim($matches[4]);

                if ($this->isSensitiveKey($key) && $rawValue !== '' && strtolower($rawValue) !== 'null' && $rawValue !== '""' && $rawValue !== "''") {
                    $sanitized[] = $prefix.$key.$equals.self::REDACTED_PLACEHOLDER;
                    continue;
                }
            }

            $sanitized[] = $line;
        }

        return implode("\n", $sanitized);
    }

    /**
     * Get the .env file path.
     *
     * @return string
     */
    public function getEnvPath()
    {
        return $this->envPath;
    }

    /**
     * Get the .env.example file path.
     *
     * @return string
     */
    public function getEnvExamplePath()
    {
        return $this->envExamplePath;
    }

    /**
     * Determine whether an environment variable name holds sensitive data.
     *
     * @param string $key
     *
     * @return bool
     */
    public function isSensitiveKey(string $key): bool
    {
        return $this->isProtectedKey($key) || preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    /**
     * Determine whether an environment key is protected from web modification.
     *
     * @param string $key
     *
     * @return bool
     */
    public function isProtectedKey(string $key): bool
    {
        $configured = (array) $this->getConfig('installer.environment.protected_keys', []);
        $protected = array_unique(array_map('strtoupper', array_merge(self::DEFAULT_PROTECTED_KEYS, $configured)));

        return in_array(strtoupper($key), $protected, true);
    }

    /**
     * Determine whether an environment key is allowlisted for web installer updates.
     *
     * @param string $key
     *
     * @return bool
     */
    public function isAllowedKey(string $key): bool
    {
        $upper = strtoupper($key);

        if ($this->isProtectedKey($upper)) {
            return false;
        }

        $keyValues = (array) $this->getConfig('installer.environment.key_values', []);
        $allowed = array_map('strtoupper', array_keys($keyValues));

        return in_array($upper, $allowed, true);
    }

    /**
     * Save allowlisted edited entries to the .env file (Classic editor).
     *
     * Refuses execution unless classic editor is explicitly enabled, rejects
     * protected or disallowed keys, preserves existing secrets, and writes
     * atomically.
     *
     * @param Request $input
     *
     * @return string
     */
    public function saveFileClassic(Request $input)
    {
        $errorMessage = $this->translate('installer_messages.environment.errors');

        if (!filter_var($this->getConfig('installer.classic_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return $errorMessage;
        }

        $rawConfig = $input->get('envConfig');

        if (!is_string($rawConfig) || strpos($rawConfig, "\0") !== false) {
            return $errorMessage;
        }

        try {
            $updates = $this->parseClassicEnvUpdates($rawConfig);
            $envFileData = $this->applyEnvUpdates($this->getEnvContent(), $updates);
            $this->writeEnvAtomically($envFileData);

            return $this->translate('installer_messages.environment.success');
        } catch (Exception $e) {
            return $errorMessage;
        }
    }

    /**
     * Save the form wizard content to the .env file.
     *
     * @param Request $request
     *
     * @return string
     */
    public function saveFileWizard(Request $request)
    {
        $results = $this->translate('install::message.environment.success');

        try {
            $updates = [];
            $keyValues = (array) $this->getConfig('installer.environment.key_values', []);

            foreach ($keyValues as $key => $field) {
                $upperKey = strtoupper((string) $key);

                if ($this->isProtectedKey($upperKey)) {
                    continue;
                }

                $value = $request->input($field);

                if ($upperKey === 'APP_ENV' && $value === 'other') {
                    $value = $request->input('environment_custom');
                }

                if ($value === null) {
                    continue;
                }

                $valueStr = (string) $value;

                if ($valueStr === self::REDACTED_PLACEHOLDER) {
                    continue;
                }

                $this->validateKeyValue($upperKey, $valueStr);
                $updates[$upperKey] = $valueStr;
            }

            $envFileData = $this->applyEnvUpdates($this->getEnvContent(), $updates);
            $this->writeEnvAtomically($envFileData);
        } catch (Exception $e) {
            $results = $this->translate('install::message.environment.errors');
        }

        return $results;
    }

    /**
     * Parse and validate allowlisted key/value updates from Classic textarea input.
     *
     * @param string $rawConfig
     *
     * @return array<string, string>
     */
    protected function parseClassicEnvUpdates(string $rawConfig): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $rawConfig);

        if ($lines === false) {
            throw new InvalidArgumentException('Invalid environment configuration.');
        }

        $currentMap = $this->parseEnvKeyMap($this->getEnvContent());
        $updates = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            if (!preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $matches)) {
                throw new InvalidArgumentException('Malformed environment line.');
            }

            $key = $matches[1];
            $value = $this->unquoteEnvValue(trim($matches[2]));

            if ($value === self::REDACTED_PLACEHOLDER) {
                continue;
            }

            if ($this->isProtectedKey($key)) {
                if (array_key_exists($key, $currentMap) && $currentMap[$key] === $value) {
                    continue;
                }

                throw new InvalidArgumentException("Modification of protected key '{$key}' is not allowed.");
            }

            if (!$this->isAllowedKey($key)) {
                if (array_key_exists($key, $currentMap) && $currentMap[$key] === $value) {
                    continue;
                }

                throw new InvalidArgumentException("Modification of key '{$key}' is not allowed.");
            }

            $this->validateKeyValue($key, $value);
            $updates[$key] = $value;
        }

        return $updates;
    }

    /**
     * Validate key-specific security constraints.
     *
     * @param string $key
     * @param string $value
     *
     * @return void
     */
    protected function validateKeyValue(string $key, string $value): void
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException("Invalid control character in value for '{$key}'.");
        }

        if ($key === 'SESSION_DRIVER') {
            $allowedDrivers = (array) $this->getConfig(
                'installer.environment.allowed_session_drivers',
                ['file', 'database', 'redis', 'memcached', 'dynamodb', 'array']
            );

            if (!in_array(strtolower($value), $allowedDrivers, true)) {
                throw new InvalidArgumentException("Session driver '{$value}' is not permitted via the installer.");
            }
        }
    }

    /**
     * Apply validated updates onto an existing .env document without touching
     * protected or unspecified entries.
     *
     * @param string                $envContent
     * @param array<string, string> $updates
     *
     * @return string
     */
    protected function applyEnvUpdates(string $envContent, array $updates): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $envContent);

        if ($lines === false) {
            $lines = [];
        }

        $applied = [];
        $output = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=/', $line, $matches)) {
                $key = $matches[1];

                if (array_key_exists($key, $updates)) {
                    $output[] = $key.'='.$this->formatEnvValue($updates[$key]);
                    $applied[$key] = true;
                    continue;
                }
            }

            $output[] = $line;
        }

        foreach ($updates as $key => $value) {
            if (!isset($applied[$key])) {
                $output[] = $key.'='.$this->formatEnvValue($value);
            }
        }

        $result = implode("\n", $output);

        if ($result !== '' && substr($result, -1) !== "\n") {
            $result .= "\n";
        }

        return $result;
    }

    /**
     * Format a single .env value safely.
     *
     * @param string $value
     *
     * @return string
     */
    protected function formatEnvValue(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw new InvalidArgumentException('Environment values cannot contain newlines or NUL bytes.');
        }

        if ($value === '') {
            return '';
        }

        if (preg_match('/[\s#"\'=$]/', $value) === 1) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

            return '"'.$escaped.'"';
        }

        return $value;
    }

    /**
     * Parse existing .env content into a key => unquoted value map.
     *
     * @param string $envContent
     *
     * @return array<string, string>
     */
    protected function parseEnvKeyMap(string $envContent): array
    {
        $map = [];
        $lines = preg_split("/\r\n|\n|\r/", $envContent);

        if ($lines === false) {
            return $map;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);

            if ($line === '' || strpos($line, '#') === 0) {
                continue;
            }

            if (preg_match('/^(?:export\s+)?([A-Z][A-Z0-9_]*)=(.*)$/', $line, $matches)) {
                $map[$matches[1]] = $this->unquoteEnvValue(trim($matches[2]));
            }
        }

        return $map;
    }

    /**
     * Strip matching outer quotes from a single .env value.
     *
     * @param string $value
     *
     * @return string
     */
    protected function unquoteEnvValue(string $value): string
    {
        $len = strlen($value);

        if ($len >= 2) {
            if ($value[0] === '"' && $value[$len - 1] === '"') {
                return str_replace(['\\"', '\\\\'], ['"', '\\'], substr($value, 1, -1));
            }

            if ($value[0] === "'" && $value[$len - 1] === "'") {
                return substr($value, 1, -1);
            }
        }

        return $value;
    }

    /**
     * Write .env content atomically with restrictive permissions.
     *
     * @param string $content
     *
     * @return void
     */
    protected function writeEnvAtomically(string $content): void
    {
        $dir = dirname($this->envPath);
        $tmpPath = tempnam($dir, '.env.tmp.');

        if ($tmpPath === false) {
            throw new Exception('Unable to create temporary environment file.');
        }

        try {
            @chmod($tmpPath, 0600);
            $written = file_put_contents($tmpPath, $content, LOCK_EX);

            if ($written === false || $written !== strlen($content)) {
                throw new Exception('Failed to write temporary environment file.');
            }

            if (!@rename($tmpPath, $this->envPath)) {
                if (DIRECTORY_SEPARATOR === '\\' && file_exists($this->envPath)) {
                    if (!@copy($tmpPath, $this->envPath)) {
                        throw new Exception('Failed to replace environment file.');
                    }
                    @unlink($tmpPath);
                } else {
                    throw new Exception('Failed to atomically replace environment file.');
                }
            }
        } catch (Exception $e) {
            if (file_exists($tmpPath)) {
                @unlink($tmpPath);
            }

            throw $e;
        }
    }

    /**
     * Read configuration value with optional override for standalone usage.
     *
     * @param string $key
     * @param mixed  $default
     *
     * @return mixed
     */
    protected function getConfig(string $key, $default = null)
    {
        if (is_array($this->configOverride) && array_key_exists($key, $this->configOverride)) {
            return $this->configOverride[$key];
        }

        if (function_exists('config')) {
            return config($key, $default);
        }

        return $default;
    }

    /**
     * Translate a message key safely.
     *
     * @param string $key
     *
     * @return string
     */
    protected function translate(string $key): string
    {
        if (function_exists('trans')) {
            return (string) trans($key);
        }

        return $key;
    }
}
