<?php

declare(strict_types=1);

namespace NtMcp\Tests\OAuth;

use NtMcp\OAuth\OAuthHelper;
use PHPUnit\Framework\TestCase;

final class OAuthHelperTest extends TestCase
{
    private array $serverBackup;
    private string $file;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->file = tempnam(sys_get_temp_dir(), 'oauthbody');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        @unlink($this->file);
        http_response_code(200);
    }

    public function test_small_body_is_returned(): void
    {
        file_put_contents($this->file, '{"a":1}');
        unset($_SERVER['CONTENT_LENGTH']);

        $this->assertSame('{"a":1}', OAuthHelper::readBody($this->file));
    }

    public function test_body_of_exactly_the_cap_is_returned(): void
    {
        $exact = str_repeat('x', OAuthHelper::MAX_BODY_BYTES);
        file_put_contents($this->file, $exact);
        unset($_SERVER['CONTENT_LENGTH']);

        $this->assertSame($exact, OAuthHelper::readBody($this->file));
    }

    public function test_content_length_above_cap_returns_null_with_error_json(): void
    {
        file_put_contents($this->file, '{}');
        $_SERVER['CONTENT_LENGTH'] = (string) (OAuthHelper::MAX_BODY_BYTES + 1);

        ob_start();
        $body = OAuthHelper::readBody($this->file);
        $out = (string) ob_get_clean();

        $this->assertNull($body);
        $this->assertSame(413, http_response_code());
        $this->assertSame('invalid_request', json_decode($out, true)['error']);
    }

    public function test_real_body_above_cap_without_content_length_returns_null(): void
    {
        file_put_contents($this->file, str_repeat('x', OAuthHelper::MAX_BODY_BYTES + 1));
        unset($_SERVER['CONTENT_LENGTH']);

        ob_start();
        $body = OAuthHelper::readBody($this->file);
        ob_end_clean();

        $this->assertNull($body);
        $this->assertSame(413, http_response_code());
    }
}
