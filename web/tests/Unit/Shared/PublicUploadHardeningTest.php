<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

final class PublicUploadHardeningTest extends TestCase
{
    public function testApacheTreatsUploadsAsNonExecutableData(): void
    {
        $rules = file_get_contents(
            dirname(__DIR__, 3) . '/public/uploads/.htaccess'
        );
        self::assertIsString($rules);

        self::assertStringContainsString('Options -Indexes -ExecCGI', $rules);
        self::assertStringContainsString('|svgz?|', $rules);
        self::assertStringContainsString('php(?:[0-9]+)?', $rules);
        self::assertStringContainsString(
            'X-Content-Type-Options "nosniff"',
            $rules
        );
        self::assertStringContainsString(
            'Cross-Origin-Resource-Policy "same-site"',
            $rules
        );
        self::assertStringNotContainsString(
            'Access-Control-Allow-Origin "*"',
            $rules
        );
    }

    public function testNginxExecutesTheFrontControllerOnly(): void
    {
        $rules = $this->nginx();

        self::assertStringContainsString('location = /index.php {', $rules);
        self::assertSame(
            1,
            substr_count($rules, 'fastcgi_pass'),
            'PHP-FPM is reached from one location only',
        );
        self::assertMatchesRegularExpression('/location ~ \\\.php\$ \{\s+return 404;/', $rules);
    }

    public function testNginxTreatsUploadsAsNonExecutableData(): void
    {
        $rules = $this->nginx();
        $start = strpos($rules, 'location ^~ /uploads/ {');
        self::assertIsInt($start, 'the uploads location ends the search before any regex location');
        $uploads = substr($rules, $start, (int) strpos($rules, '# Cache static assets') - $start);

        self::assertStringContainsString('php[0-9]*|phps|phtml|phar', $uploads);
        self::assertStringContainsString('|html?|xhtml|svgz?|', $uploads);
        self::assertStringContainsString('return 403;', $uploads);
        self::assertStringContainsString('X-Content-Type-Options "nosniff" always', $uploads);
        self::assertStringContainsString('Cross-Origin-Resource-Policy "same-site" always', $uploads);
        self::assertStringNotContainsString('fastcgi_pass', $uploads);
    }

    /** C2-17: HSTS is sent on static files and uploads too, only behind HTTPS. */
    public function testNginxSendsHstsOnEveryAnswerServedOverHttpsOnly(): void
    {
        $main = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/nginx-main.conf');
        $rules = $this->nginx();

        self::assertStringContainsString('map $http_x_forwarded_proto $forwarded_scheme', $main);
        self::assertStringContainsString('"~*(^|,)\s*https\s*$" "https";', $main, 'the rightmost token decides');
        self::assertStringContainsString('map "$https:$forwarded_scheme" $hsts_value', $main);
        self::assertStringContainsString('default "";', $main, 'no value, no header, outside HTTPS');
        self::assertStringContainsString('"max-age=31536000; includeSubDomains"', $main);
        self::assertStringNotContainsString('preload', $main);
        self::assertSame(
            4,
            substr_count($rules, 'add_header Strict-Transport-Security $hsts_value always;'),
            'server block, /uploads/ location, /assets/ location (#330) and static assets location',
        );
    }

    private function nginx(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
    }
}
