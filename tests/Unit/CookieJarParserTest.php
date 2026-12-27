<?php

namespace Tests\Unit;

use App\Services\CookieFileException;
use App\Services\CookieJarParser;
use Tests\TestCase;

class CookieJarParserTest extends TestCase
{
    protected CookieJarParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new CookieJarParser;
    }

    public function test_parses_netscape_instagram_cookies_and_reads_session_expiry(): void
    {
        $exp = time() + 86400 * 10;
        $raw = "# Netscape HTTP Cookie File\n.instagram.com\tTRUE\t/\tTRUE\t{$exp}\tsessionid\tSECRETVALUE\n";
        $out = $this->parser->normalize($raw, 'instagram');
        $this->assertSame(1, $out['cookie_count']);
        $this->assertNotNull($out['expires_at']);
        $this->assertSame($exp, $out['expires_at']->timestamp);
        $this->assertStringContainsString("sessionid\tSECRETVALUE", $out['netscape']);
    }

    public function test_parses_json_cookie_export_for_youtube(): void
    {
        $exp = time() + 3600;
        $raw = json_encode([
            ['domain' => '.youtube.com', 'name' => 'LOGIN_INFO', 'value' => 'YTSECRET', 'path' => '/', 'secure' => true, 'httpOnly' => true, 'expirationDate' => $exp],
            ['domain' => '.google.com', 'name' => 'SID', 'value' => 'GOOGLESECRET', 'path' => '/', 'secure' => true, 'expirationDate' => $exp + 10],
        ]);
        $out = $this->parser->normalize($raw, 'youtube');
        $this->assertSame(2, $out['cookie_count']);
        $this->assertSame($exp, $out['expires_at']->timestamp);
        $this->assertStringContainsString('#HttpOnly_.youtube.com', $out['netscape']);
    }

    public function test_rejects_html_empty_and_wrong_platform(): void
    {
        $this->expectException(CookieFileException::class);
        $this->parser->normalize('<html><body>login</body></html>', 'instagram');
    }

    public function test_rejects_cookies_for_the_other_platform(): void
    {
        $raw = ".youtube.com\tTRUE\t/\tTRUE\t1999999999\tSID\tabc\n";
        $this->expectException(CookieFileException::class);
        $this->expectExceptionMessage('instagram.com');
        $this->parser->normalize($raw, 'instagram');
    }

    public function test_rejects_unrecognised_text(): void
    {
        $this->expectException(CookieFileException::class);
        $this->parser->normalize('sessionid=abc; Path=/', 'instagram');
    }
}
