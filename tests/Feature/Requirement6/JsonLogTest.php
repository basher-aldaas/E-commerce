<?php

namespace Tests\Feature\Requirement6;

use App\Logging\CorrelationId;
use App\Logging\RedactSecrets;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Requirement 6: log lines are JSON objects that carry the correlation id, and
 * no password or token reaches the file, whatever the log call passed.
 */
class JsonLogTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        Context::flush();

        $this->path = storage_path('logs/testing/phpunit-'.getmypid().'.json');
        File::delete($this->path);
        config(['logging.channels.json.path' => $this->path]);
    }

    protected function tearDown(): void
    {
        File::delete($this->path);
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        return array_map(
            fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", File::get($this->path)))),
        );
    }

    public function test_each_process_gets_its_own_file_in_its_service_folder(): void
    {
        // LOG_JSON_DIR comes from docker-compose (laravel / outbox / workers);
        // phpunit.xml sets "testing" so tests never write into a real instance's file.
        $this->assertSame(
            storage_path('logs/testing/'.(env('APP_INSTANCE', gethostname() ?: 'unknown')).'.json'),
            (require base_path('config/logging.php'))['channels']['json']['path'],
        );
    }

    public function test_each_line_is_one_json_object_with_the_correlation_id(): void
    {
        CorrelationId::within('test-corr-0002', fn () => Log::channel('json')->info('Order placed', ['order_id' => 5]));

        [$line] = $this->lines();
        $this->assertSame('Order placed', $line['message']);
        $this->assertSame('INFO', $line['level_name']);
        $this->assertSame(5, $line['context']['order_id']);
        $this->assertSame('test-corr-0002', $line['extra']['correlation_id']);
    }

    public function test_passwords_tokens_and_secrets_never_reach_the_file(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiI3In0.c2lnbmF0dXJlLXNpZ25hdHVyZQ';

        Log::channel('json')->warning("Login failed with Authorization: Bearer {$jwt} and password=hunter2-secret", [
            'email' => 'lina@example.test',
            'password' => 'hunter2-secret',
            'request' => [
                'headers' => ['authorization' => "Bearer {$jwt}", 'accept' => 'application/json'],
                'body' => ['password_confirmation' => 'hunter2-secret', 'refresh_token' => 'r-123-secret'],
            ],
            'note' => "raw token {$jwt}",
            'dsn' => 'amqp://ecommerce:api_key=k-999-secret@rabbitmq',
        ]);

        $raw = File::get($this->path);
        foreach (['hunter2-secret', $jwt, 'r-123-secret', 'k-999-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }

        [$line] = $this->lines();
        $this->assertSame('lina@example.test', $line['context']['email'], 'Non-secret values stay readable.');
        $this->assertSame('application/json', $line['context']['request']['headers']['accept']);
        $this->assertSame(RedactSecrets::MASK, $line['context']['password']);
        $this->assertSame(RedactSecrets::MASK, $line['context']['request']['body']['refresh_token']);
        $this->assertStringContainsString('Bearer '.RedactSecrets::MASK, $line['message']);
    }
}
