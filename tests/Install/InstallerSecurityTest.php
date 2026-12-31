<?php

namespace Illuminate\Tests\Install;

use Illuminate\Http\Request;
use Litepie\Install\Helpers\EnvironmentManager;
use Litepie\Install\Middleware\canInstall;
use PHPUnit\Framework\TestCase;

class InstallerSecurityTest extends TestCase
{
    private string $tempDir;
    private string $envPath;
    private string $examplePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'litepie_install_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
        $this->envPath = $this->tempDir.DIRECTORY_SEPARATOR.'.env';
        $this->examplePath = $this->tempDir.DIRECTORY_SEPARATOR.'.env.example';

        file_put_contents($this->envPath, implode("\n", [
            'APP_NAME=Lavalite',
            'APP_ENV=local',
            'APP_KEY=base64:ORIGINAL_SUPER_SECRET_APP_KEY_1234567890=',
            'APP_DEBUG=false',
            'APP_URL=http://localhost',
            'DB_CONNECTION=mysql',
            'DB_HOST=127.0.0.1',
            'DB_PORT=3306',
            'DB_DATABASE=lavalite',
            'DB_USERNAME=root',
            'DB_PASSWORD=super_secret_db_pass',
            'SESSION_DRIVER=file',
            'MAIL_PASSWORD=super_secret_mail_pass',
            'AWS_SECRET_ACCESS_KEY=aws_secret_value',
            'WHATSAPP_APITOKEN=wa_secret_token',
            'INSTALLER_TOKEN=install_secret_token_xyz',
            '',
        ]));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'.*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tempDir);
        parent::tearDown();
    }

    private function makeManager(array $configOverrides = []): EnvironmentManager
    {
        $defaults = [
            'installer.classic_enabled' => false,
            'installer.environment.protected_keys' => [
                'APP_KEY',
                'INSTALLER_ENABLED',
                'INSTALLER_TOKEN',
                'INSTALLER_CLASSIC_ENABLED',
                'UPDATER_ENABLED',
            ],
            'installer.environment.allowed_session_drivers' => [
                'file', 'database', 'redis', 'memcached', 'dynamodb', 'array',
            ],
            'installer.environment.key_values' => [
                'APP_NAME'        => 'app_name',
                'APP_ENV'         => 'environment',
                'APP_DEBUG'       => 'app_debug',
                'APP_URL'         => 'app_url',
                'DB_DATABASE'     => 'database_name',
                'DB_PASSWORD'     => 'database_password',
                'SESSION_DRIVER'  => 'session_driver',
            ],
        ];

        return new EnvironmentManager($this->envPath, $this->examplePath, array_merge($defaults, $configOverrides));
    }

    public function testSanitizedEnvRedactsAllSensitiveValues(): void
    {
        $manager = $this->makeManager();
        $sanitized = $manager->getSanitizedEnvContent();

        $this->assertStringNotContainsString('ORIGINAL_SUPER_SECRET_APP_KEY_1234567890=', $sanitized);
        $this->assertStringNotContainsString('super_secret_db_pass', $sanitized);
        $this->assertStringNotContainsString('super_secret_mail_pass', $sanitized);
        $this->assertStringNotContainsString('aws_secret_value', $sanitized);
        $this->assertStringNotContainsString('wa_secret_token', $sanitized);
        $this->assertStringNotContainsString('install_secret_token_xyz', $sanitized);

        $this->assertStringContainsString('APP_KEY=********', $sanitized);
        $this->assertStringContainsString('DB_PASSWORD=********', $sanitized);
        $this->assertStringContainsString('APP_NAME=Lavalite', $sanitized);
        $this->assertStringContainsString('APP_URL=http://localhost', $sanitized);
    }

    public function testClassicSaveDisabledByDefaultDoesNotModifyEnv(): void
    {
        $original = file_get_contents($this->envPath);
        $manager = $this->makeManager(['installer.classic_enabled' => false]);
        $request = Request::create('/install/environment/saveClassic', 'POST', [
            'envConfig' => "APP_KEY=base64:ATTACKER_KEY\nSESSION_DRIVER=cookie\n",
        ]);

        $manager->saveFileClassic($request);
        $this->assertSame($original, file_get_contents($this->envPath));
    }

    public function testClassicSaveRejectsProtectedKeyAndCookieSessionDriver(): void
    {
        $original = file_get_contents($this->envPath);
        $manager = $this->makeManager(['installer.classic_enabled' => true]);

        // Attempt to overwrite APP_KEY
        $reqAppKey = Request::create('/install/environment/saveClassic', 'POST', [
            'envConfig' => "APP_NAME=Hacked\nAPP_KEY=base64:ATTACKER_KEY_12345\n",
        ]);
        $manager->saveFileClassic($reqAppKey);
        $this->assertSame($original, file_get_contents($this->envPath));

        // Attempt to switch SESSION_DRIVER to cookie
        $reqCookie = Request::create('/install/environment/saveClassic', 'POST', [
            'envConfig' => "SESSION_DRIVER=cookie\n",
        ]);
        $manager->saveFileClassic($reqCookie);
        $this->assertSame($original, file_get_contents($this->envPath));

        // Attempt to inject unknown key
        $reqUnknown = Request::create('/install/environment/saveClassic', 'POST', [
            'envConfig' => "EVIL_KEY=pwned\n",
        ]);
        $manager->saveFileClassic($reqUnknown);
        $this->assertSame($original, file_get_contents($this->envPath));
    }

    public function testClassicSaveAllowsAllowlistedChangesWhilePreservingSecrets(): void
    {
        $manager = $this->makeManager(['installer.classic_enabled' => true]);
        $sanitized = $manager->getSanitizedEnvContent();
        $updatedInput = str_replace('APP_NAME=Lavalite', 'APP_NAME=My Secure App', $sanitized);

        $request = Request::create('/install/environment/saveClassic', 'POST', [
            'envConfig' => $updatedInput,
        ]);
        $manager->saveFileClassic($request);

        $after = file_get_contents($this->envPath);
        $this->assertStringContainsString('APP_NAME="My Secure App"', $after);
        $this->assertStringContainsString('APP_KEY=base64:ORIGINAL_SUPER_SECRET_APP_KEY_1234567890=', $after);
        $this->assertStringContainsString('DB_PASSWORD=super_secret_db_pass', $after);
    }

    public function testWizardSaveBlocksNewlineInjectionAndCookieDriver(): void
    {
        $original = file_get_contents($this->envPath);
        $manager = $this->makeManager();

        // Attempt newline injection into APP_NAME to overwrite APP_KEY
        $reqNewline = Request::create('/install/environment/saveWizard', 'POST', [
            'app_name' => "Safe\nAPP_KEY=base64:INJECTED_KEY",
        ]);
        $manager->saveFileWizard($reqNewline);
        $this->assertSame($original, file_get_contents($this->envPath));

        // Attempt cookie session driver
        $reqCookie = Request::create('/install/environment/saveWizard', 'POST', [
            'session_driver' => 'cookie',
        ]);
        $manager->saveFileWizard($reqCookie);
        $this->assertSame($original, file_get_contents($this->envPath));
    }

    public function testWizardSaveUpdatesValidFieldsSafely(): void
    {
        $manager = $this->makeManager();

        $request = Request::create('/install/environment/saveWizard', 'POST', [
            'app_name'       => 'My $App #1',
            'environment'    => 'production',
            'app_debug'      => 'false',
            'session_driver' => 'database',
        ]);
        $manager->saveFileWizard($request);

        $after = file_get_contents($this->envPath);
        $this->assertStringContainsString('APP_NAME="My $App #1"', $after);
        $this->assertStringContainsString('APP_ENV=production', $after);
        $this->assertStringContainsString('SESSION_DRIVER=database', $after);
        $this->assertStringContainsString('APP_KEY=base64:ORIGINAL_SUPER_SECRET_APP_KEY_1234567890=', $after);
    }
}
